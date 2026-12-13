<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * AuthService — the single authority for authentication and authorization.
 *
 * Wires together the identity schema (users / roles / permissions /
 * role_permissions / login_attempts / mfa_methods / audit_logs), the signed
 * token primitive (SignedToken) and TOTP MFA (Totp). The Auth controller and
 * the MY_Controller base classes are thin callers into this service.
 *
 * Security properties:
 *  - passwords hashed with password_hash() (Argon2id when available, bcrypt)
 *  - login is constant-time-ish: always runs password_verify against a dummy
 *    hash for unknown accounts so response timing does not leak user existence
 *  - MFA secret stored encrypted at rest; recovery codes hashed
 *  - every login/out and password/email change is audit-logged
 *  - permissions are loaded per-request and cached; SUPER_ADMIN bypasses
 */
class AuthService {

    const SESSION_USER_KEY   = 'user_id';
    const SESSION_MFA_KEY    = 'mfa_pending';
    const RESET_TTL          = 3600;   // 60 minutes
    const VERIFY_TTL         = 86400;  // 24 hours
    const DUMMY_BCRYPT       = '$2y$10$usesomesillystringforeTb5uOzFf8sJ3bQ5Yp2uq8iQxqKkHq';

    private $ci;

    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model(array('User_model', 'Permission_model', 'Role_model'));
        $this->ci->load->library(array('session', 'SignedToken', 'Totp', 'EncryptionService'));
        // Model classes live under application/models; load the rest lazily.
    }

    /* -------------------------------------------------------------- */
    /* Registration                                                   */
    /* -------------------------------------------------------------- */

    /** Named MySQL lock that serialises first-administrator bootstrap. */
    const BOOTSTRAP_LOCK = 'marvy_bootstrap_admin';

    /**
     * Bootstrap is open exactly when the panel holds no staff account at all.
     *
     * This used to also consult a durable `first_admin_bootstrap_completed`
     * marker, which nothing could clear again. A panel whose first (or only)
     * administrator was later deleted — or a database that arrived with the
     * marker already set but whose users were never imported — then had zero
     * staff accounts *and* a permanently closed setup form: no way in except
     * phpMyAdmin, even though the operator still held VP_SETUP_TOKEN.
     *
     * The token is what authorises this path (a >=32 character secret that
     * only someone with .env access can read), so the staff count alone
     * decides. The marker row is still written below, as a record of when the
     * claim last happened, but it no longer gates anything.
     */
    public function bootstrap_admin_open() {
        $staff = (int)$this->ci->db->where_in('role', array('SUPER_ADMIN', 'ADMIN', 'STAFF'))
            ->count_all_results('users');
        return $staff === 0;
    }

    /** Public registration always creates a customer, regardless of input. */
    public function register(array $data) {
        return $this->register_account($data, false);
    }

    /** The secret is configured by the operator, never supplied by the client as a role. */
    public function register_first_admin(array $data, $secret) {
        $expected = (string)Env::get('SETUP_TOKEN', '');
        if (strlen($expected) < 32 || !is_string($secret) || !hash_equals($expected, $secret)) {
            return array('ok' => false, 'error' => 'BOOTSTRAP_DENIED');
        }
        return $this->register_account($data, true);
    }

    private function register_account(array $data, $bootstrap) {
        $email = strtolower(trim($data['email']));
        $username = trim($data['username']);

        // Only the protected bootstrap takes this lock. Recheck after acquiring it.
        $locked = false;
        if ($bootstrap) {
            // A first-admin claim must never proceed without serialization.
            // CI can return FALSE (or throw) when the database lacks GET_LOCK.
            $prev_debug = $this->ci->db->db_debug ?? false;
            $this->ci->db->db_debug = false;
            try {
                $lock_query = $this->ci->db->query('SELECT GET_LOCK(?, 10) AS got', array(self::BOOTSTRAP_LOCK));
            } catch (Throwable $e) {
                $lock_query = false;
            } finally {
                $this->ci->db->db_debug = $prev_debug;
            }
            $lock = $lock_query ? $lock_query->row() : null;
            if (!$lock || $lock->got === null) {
                log_message('error', 'AuthService: first-admin setup unavailable: database lock could not be acquired.');
                return array('ok' => false, 'error' => 'BOOTSTRAP_LOCK_UNAVAILABLE');
            }
            if ((int)$lock->got !== 1) {
                return array('ok' => false, 'error' => 'REGISTRATION_BUSY');
            }
            $locked = true;
        }

        try {
            if ($bootstrap && !$this->bootstrap_admin_open()) {
                return array('ok' => false, 'error' => 'BOOTSTRAP_CLOSED');
            }
            if ($this->ci->User_model->find_by_email($email)) {
                return array('ok' => false, 'error' => 'EMAIL_TAKEN');
            }
            if ($this->ci->User_model->find_by_username($username)) {
                return array('ok' => false, 'error' => 'USERNAME_TAKEN');
            }
            $referred_by = null;
            $ref = null;
            if (!empty($data['referred_by_code'])) {
                $ref = $this->ci->User_model->find_by_referral_code(trim($data['referred_by_code']));
                if ($ref && $ref->status === 'ACTIVE') {
                    $referred_by = $ref->id;
                }
            }

            $require_verify = $this->setting('email_verification_required', false) && !$bootstrap;
            $now = gmdate('Y-m-d H:i:s');

            // New customers land in the operator's default price group, exactly
            // like the setup-wizard's first admin account. Without this every
            // registration threw (undefined $price_group_id) before this fix.
            $default_group = $this->ci->db->where('is_default', 1)->limit(1)->get('price_groups')->row();
            $price_group_id = $default_group ? $default_group->id : null;

            $this->ci->db->trans_start();
            $this->ci->db->insert('users', array(
                'public_id'         => marvy_public_id(),
                'username'          => $username,
                'email'             => $email,
                'password_hash'     => $this->hash_password($data['password']),
                'first_name'        => $data['first_name'] ?? null,
                'last_name'         => $data['last_name'] ?? null,
                'status'            => 'ACTIVE',
                'role'              => 'CUSTOMER',
                'price_group_id'    => $price_group_id,
                'referral_code'     => $this->generate_referral_code(),
                'user_code'         => marvy_allocate_user_code($this->ci->db),
                'referred_by_id'    => $referred_by,
                'timezone'          => $data['timezone'] ?? 'UTC',
                'locale'            => $data['locale'] ?? 'en',
                'email_verified_at' => $require_verify ? null : $now,
                // When the reaper may remove this row. NULL the moment the
                // address is confirmed, so a verified account can never be a
                // candidate no matter how old it is.
                'account_deletion_scheduled_at' => $require_verify
                    ? gmdate('Y-m-d H:i:s', time() + ($this->grace_days() * 86400))
                    : null,
                'mfa_enabled'       => 0,
                'created_at'        => $now,
            ));
            $user_id = $this->ci->db->insert_id();

            // The insert above is always CUSTOMER and never reads a role from
            // $data. The bootstrap promotion is server-side only: it happens
            // here, inside this transaction, and only while the lock is held
            // and the re-check above found no staff account.
            if ($bootstrap) {
                $this->ci->db->where('id', $user_id)->update('users', array('role' => 'SUPER_ADMIN'));
                // replace(), not insert(): the marker can legitimately be
                // written twice when a panel whose administrator was deleted
                // bootstraps again, and a duplicate primary key inside this
                // transaction would fail the whole registration.
                $this->ci->db->replace('settings', array(
                    'setting_key' => 'first_admin_bootstrap_completed',
                    'setting_value' => json_encode(array('value' => gmdate('c'))),
                    'category' => 'security', 'is_public' => 0,
                ));
            }

            // Every customer has a wallet in the panel's base currency (§24).
            $this->ci->db->insert('wallets', array(
                'public_id'  => marvy_public_id(),
                'user_id'    => $user_id,
                'balance'    => '0.00000000',
                'currency'   => marvy_base_currency(),
                'created_at' => gmdate('Y-m-d H:i:s'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ));
            $this->ci->db->trans_complete();

            if ($this->ci->db->trans_status() === false) {
                return array('ok' => false, 'error' => 'REGISTRATION_FAILED');
            }
        } finally {
            if ($locked) {
                $this->ci->db->query('SELECT RELEASE_LOCK(?)', array(self::BOOTSTRAP_LOCK));
            }
        }

        $user = $this->ci->User_model->find_by_id($user_id);

        // Referral attribution is first-touch and permanent (Session 14). It is
        // deliberately outside the registration transaction: a failure here must
        // never cost the customer their account.
        if ($referred_by && $ref) {
            $this->attribute_referral($ref, $user);
        }

        $this->audit($user_id, 'auth.register', 'users', $user->public_id,
            null, array('email' => $email), $data['ip'] ?? null);

        if ($bootstrap) {
            // Separate evidence row: this account claimed the whole panel, which
            // is not the same event as an ordinary sign-up.
            $this->audit($user_id, 'auth.bootstrap_admin', 'users', $user->public_id,
                null, array('role' => 'SUPER_ADMIN'), $data['ip'] ?? null);
        }

        // Every new account leaves registration with a transaction PIN
        // already working, instead of the customer discovering the PIN screen
        // only when their first wallet action is refused. Never fatal: a
        // broken PIN path must not cost anyone their account.
        $this->issue_signup_pin($user);

        return array('ok' => true, 'user' => $user, 'bootstrap' => (bool)$bootstrap);
    }

    /**
     * Give a brand-new account its starting PIN (operator-switchable via
     * `pin_issue_at_signup`, on by default). Deliberately outside the
     * registration transaction for the same reason as referral attribution.
     */
    private function issue_signup_pin($user) {
        try {
            if (!$this->setting('pin_issue_at_signup', true)) return;
            $this->ci->load->library('PinService');
            if (!isset($this->ci->pinservice)
                || !method_exists($this->ci->pinservice, 'issue')) {
                return;
            }
            $res = $this->ci->pinservice->issue($user, 'signup');
            if (empty($res['ok'])) {
                log_message('info', 'signup PIN not issued: '.($res['code'] ?? 'UNKNOWN'));
            }
        } catch (Exception $e) {
            log_message('error', 'signup PIN issue failed: '.$e->getMessage());
        }
    }

    /** Link a new signup to its referrer via AffiliateService (never fatal). */
    private function attribute_referral($referrer, $referred) {
        try {
            $this->ci->load->library('AffiliateService');
            if (!isset($this->ci->affiliateservice)
                || !method_exists($this->ci->affiliateservice, 'attribute')) {
                return;
            }
            $res = $this->ci->affiliateservice->attribute($referrer, $referred);
            if (empty($res['ok'])) {
                log_message('info', 'referral not attributed: '.($res['code'] ?? 'UNKNOWN'));
            }
        } catch (Exception $e) {
            log_message('error', 'referral attribution failed: '.$e->getMessage());
        }
    }

    /* -------------------------------------------------------------- */
    /* Login / logout                                                 */
    /* -------------------------------------------------------------- */

    /**
     * Attempt a password login.
     *
     * @return array{ok:bool, mfa_required?:bool, user?:object, error?:string}
     *         ok=true,mfa_required=false  -> session established
     *         ok=true,mfa_required=true   -> pending state, awaiting TOTP
     *         ok=false                    -> error code
     */
    public function attempt_login($identifier, $password, $ip = null, $user_agent = null) {
        $identifier = trim((string)$identifier);
        $user = $this->ci->User_model->find_by_identifier($identifier);

        // Always burn comparable time on the hash check, even with no user.
        $hash = $user ? $user->password_hash : self::DUMMY_BCRYPT;
        $password_ok = password_verify($password, $hash);

        if (!$user || !$password_ok) {
            $this->ci->load->library('RateLimiter');
            $this->ci->ratelimiter->record($identifier, $ip, false, 'INVALID_CREDENTIALS', $user_agent);
            return array('ok' => false, 'error' => 'INVALID_CREDENTIALS');
        }

        if ($user->status !== 'ACTIVE') {
            $this->ci->load->library('RateLimiter');
            $this->ci->ratelimiter->record($identifier, $ip, false, 'ACCOUNT_'.$user->status, $user_agent);
            return array('ok' => false, 'error' => 'ACCOUNT_'.$user->status);
        }

        // Rehash to a stronger algorithm if needed (transparent upgrade).
        if (password_needs_rehash($user->password_hash, PASSWORD_DEFAULT)) {
            $this->ci->db->where('id', $user->id)->update('users', array(
                'password_hash' => $this->hash_password($password),
            ));
        }

        // MFA step — do not establish an authenticated session yet.
        if ((int)$user->mfa_enabled === 1) {
            $this->ci->session->set_userdata(array(
                self::SESSION_MFA_KEY => array(
                    'user_id'    => (int)$user->id,
                    'expires_at' => time() + 300, // 5 minutes to complete MFA
                ),
            ));
            return array('ok' => true, 'mfa_required' => true, 'user' => $user);
        }

        $this->complete_login($user, $ip, $user_agent);
        return array('ok' => true, 'mfa_required' => false, 'user' => $user);
    }

    /**
     * Complete the second MFA factor after a successful password login.
     *
     * @param string $code  6-digit TOTP or a recovery code
     * @return array{ok:bool,error?:string,used_recovery?:bool}
     */
    /**
     * Stable identifier for the half-authenticated user awaiting MFA, for
     * rate-limit bucketing. Returns '' when there is no pending challenge —
     * the caller then throttles on IP alone.
     */
    public function pending_mfa_identifier() {
        $pending = $this->ci->session->userdata(self::SESSION_MFA_KEY);
        if (!$pending || !is_array($pending) || empty($pending['user_id'])) return '';
        return 'user:'.(int)$pending['user_id'];
    }

    public function verify_mfa($code, $ip = null, $user_agent = null) {
        $pending = $this->ci->session->userdata(self::SESSION_MFA_KEY);
        if (!$pending || !is_array($pending) || (int)($pending['expires_at'] ?? 0) < time()) {
            return array('ok' => false, 'error' => 'MFA_SESSION_EXPIRED');
        }
        $user = $this->ci->User_model->find_by_id((int)$pending['user_id']);
        if (!$user || (int)$user->mfa_enabled !== 1) {
            return array('ok' => false, 'error' => 'MFA_NOT_ENABLED');
        }

        $method = $this->ci->db->where('user_id', $user->id)
            ->where('type', 'TOTP')->where('verified', 1)->get('mfa_methods')->row();
        if (!$method) {
            return array('ok' => false, 'error' => 'MFA_NOT_CONFIGURED');
        }
        // Authenticated decryption only: a corrupted/tampered secret must
        // fail closed, never silently degrade into being used as a TOTP seed.
        $secret = $this->ci->encryptionservice->open($method->secret);
        if ($secret === null) {
            return array('ok' => false, 'error' => 'MFA_SECRET_UNREADABLE');
        }

        if (Totp::verify($secret, $code)) {
            $this->complete_login($user, $ip, $user_agent);
            $this->ci->session->unset_userdata(self::SESSION_MFA_KEY);
            return array('ok' => true);
        }

        // Fall back to a single-use recovery code.
        $remaining = Totp::consume_recovery_code($method->recovery_codes, $code);
        if (is_array($remaining)) {
            $this->ci->db->where('id', $method->id)->update('mfa_methods', array(
                'recovery_codes' => json_encode($remaining),
            ));
            $this->complete_login($user, $ip, $user_agent);
            $this->ci->session->unset_userdata(self::SESSION_MFA_KEY);
            $this->audit($user->id, 'auth.mfa.recovery_used', 'users', $user->public_id, null, null, $ip);
            return array('ok' => true, 'used_recovery' => true);
        }

        $this->ci->load->library('RateLimiter');
        $this->ci->ratelimiter->record($user->email, $ip, false, 'MFA_FAILED', $user_agent);
        return array('ok' => false, 'error' => 'MFA_INVALID_CODE');
    }

    private function complete_login($user, $ip, $user_agent) {
        // Defend against session fixation (§61).
        $this->ci->session->sess_regenerate(true);
        $this->ci->session->set_userdata(array(
            self::SESSION_USER_KEY => (int)$user->id,
            'role'                 => $user->role,
            'login_at'             => time(),
        ));
        $this->ci->User_model->touch_login($user->id, $ip);
        $this->ci->load->library('RateLimiter');
        $this->ci->ratelimiter->record($user->email, $ip, true, null, $user_agent);
        $this->audit($user->id, 'auth.login', 'users', $user->public_id, null, null, $ip, $user_agent);
    }

    /**
     * Revoke every stored session and refresh token for a user.
     *
     * Called when an account stops being allowed to act — the unverified
     * sweep, a staff-issued verification requirement, a forced logout — so a
     * browser that was already signed in cannot keep using a session that
     * outlived its right to exist. The current PHP session is destroyed too
     * when it belongs to this user.
     */
    public function revoke_sessions($user_id) {
        $user_id = (int)$user_id;
        if ($user_id < 1) return 0;
        $revoked = 0;
        try {
            $this->ci->db->where('user_id', $user_id)->delete('user_sessions');
            $revoked = (int)$this->ci->db->affected_rows();
        } catch (Throwable $e) {
            log_message('error', 'revoke_sessions(user_sessions): '.$e->getMessage());
        }
        try {
            $this->ci->db->where('user_id', $user_id)->delete('refresh_tokens');
        } catch (Throwable $e) {
            log_message('error', 'revoke_sessions(refresh_tokens): '.$e->getMessage());
        }
        if ((int)$this->ci->session->userdata(self::SESSION_USER_KEY) === $user_id) {
            $this->ci->session->sess_destroy();
        }
        return $revoked;
    }

    public function logout() {
        $uid = $this->ci->session->userdata(self::SESSION_USER_KEY);
        if ($uid) {
            $this->audit($uid, 'auth.logout', 'users', null);
        }
        $this->ci->session->sess_destroy();
    }

    /** Current authenticated user, or null. */
    /**
     * The signed-in user, read from the database on every request.
     *
     * Deliberately NOT memoised in a static. This used to cache the row for the
     * life of the PHP process, which in a long-lived worker (PHP-FPM, or the
     * dev server's pooled runtime) meant a user whose e-mail was verified — or
     * whose account was suspended, or deleted by the unverified-account sweep —
     * kept the previous answer until the process recycled. Verification state
     * is a security decision and CI3 already provides a per-request static for
     * the database connection, so the cost is one indexed primary-key read.
     */
    public function user() {
        $uid = $this->ci->session->userdata(self::SESSION_USER_KEY);
        if (!$uid) {
            return null;
        }
        if (!marvy_load_database()) {
            return null;
        }
        try {
            return $this->ci->User_model->find_by_id($uid);
        } catch (Throwable $e) {
            return null;
        }
    }

    public function check() {
        $u = $this->user();
        return $u !== null && $u->status === 'ACTIVE';
    }

    public function id() {
        return (int) $this->ci->session->userdata(self::SESSION_USER_KEY);
    }

    /* -------------------------------------------------------------- */
    /* Role-based access control                                      */
    /* -------------------------------------------------------------- */

    /**
     * Does the current user (or an explicitly passed role) hold a permission?
     * SUPER_ADMIN always passes. Permission keys are cached for the request.
     */
    public function can($perm_key, $role = null) {
        if ($role === null) {
            $user = $this->user();
            if (!$user) {
                return false;
            }
            $role = $user->role;
        }
        if ($role === 'SUPER_ADMIN') {
            return true;
        }
        return $this->ci->Permission_model->role_has($role, $perm_key);
    }

    /** All permission keys for the current user (cached). */
    public function permissions() {
        $user = $this->user();
        if (!$user) {
            return array();
        }
        if ($user->role === 'SUPER_ADMIN') {
            return array('*');
        }
        return $this->ci->Permission_model->keys_for_role($user->role);
    }

    public function has_role($roles) {
        $user = $this->user();
        if (!$user) {
            return false;
        }
        $roles = (array)$roles;
        return in_array($user->role, $roles, true);
    }

    /** Unread notification count for the current user (cached per request). */
    public function unread_count() {
        static $count = null;
        if ($count !== null) return $count;
        $user = $this->user();
        if (!$user) return $count = 0;
        try {
            if (!isset($this->ci->Notification_model)) {
                $this->ci->load->model('Notification_model');
            }
            return $count = (int)$this->ci->Notification_model->count_for_user($user->id, true);
        } catch (Exception $e) {
            return $count = 0;
        }
    }

    /* -------------------------------------------------------------- */
    /* Email verification                                            */
    /* -------------------------------------------------------------- */

    /**
     * Mint a single-use verification token and store its hash.
     *
     * The token handed back is a 256-bit random value; only its SHA-256 is
     * persisted. That makes the credential revocable and single-use:
     *
     *   - issuing a new one OVERWRITES the hash, so a resend invalidates every
     *     link previously sent to that address (a forwarded old e-mail stops
     *     working the moment the customer asks for another);
     *   - verifying CLEARS the hash, so a link cannot be replayed — not by the
     *     recipient, and not by anyone who later reads the database;
     *   - the raw token exists only in the e-mail, never at rest.
     *
     * Expiry is independent of the account-deletion deadline (VERIFY_TTL is a
     * day, the grace period is five): an expired link is re-requestable, an
     * aged-out account is not.
     *
     * @return string the raw token to put in the link
     */
    public function issue_verification_token($user) {
        $raw = bin2hex(random_bytes(32));
        $now = gmdate('Y-m-d H:i:s');
        $expires = gmdate('Y-m-d H:i:s', time() + self::VERIFY_TTL);

        $this->ci->db->where('id', (int)$user->id)->update('users', array(
            'verification_token_hash'       => hash('sha256', $raw),
            'verification_token_expires_at' => $expires,
            // Deliberately NOT extended. The five-day window is measured from
            // registration, so a resend mid-window must not push the deletion
            // back — that would let anyone keep an account alive forever by
            // requesting links. Backfilling here only repairs rows that never
            // got a deadline (pre-053 imports); the value is derived from
            // created_at, so for a normal account this rewrites the same date.
            'account_deletion_scheduled_at' => $this->deletion_deadline($user),
        ));

        return $raw;
    }

    /**
     * Consume a verification token.
     *
     * Answers the same shape whether the token was wrong, expired, already
     * used, or simply belongs to somebody else — the caller shows one message,
     * so a prober cannot tell "this link existed" from "it never did".
     *
     * @return array{ok:bool,error?:string,user?:object,already_verified?:bool}
     */
    public function verify_email($token) {
        $token = trim((string)$token);
        if ($token === '' || !preg_match('/^[a-f0-9]{64}$/i', $token)) {
            return array('ok' => false, 'error' => 'INVALID_OR_EXPIRED_TOKEN');
        }
        $hash = hash('sha256', $token);

        $user = $this->ci->db->where('verification_token_hash', $hash)
            ->limit(1)->get('users')->row();
        if (!$user) {
            return array('ok' => false, 'error' => 'INVALID_OR_EXPIRED_TOKEN');
        }

        $now = gmdate('Y-m-d H:i:s');
        if (!empty($user->verification_token_expires_at)
            && $user->verification_token_expires_at < $now) {
            // Expired: leave the row alone (the customer can ask for another)
            // but refuse the token, and say so without confirming the account.
            $this->audit($user->id, 'auth.email.verification_expired', 'users', $user->public_id);
            return array('ok' => false, 'error' => 'INVALID_OR_EXPIRED_TOKEN');
        }

        // Single use. The compare-and-set on the hash means two simultaneous
        // clicks cannot both succeed, and a token is dead the instant it works.
        $this->ci->db->where('id', (int)$user->id)
            ->where('verification_token_hash', $hash)
            ->where('email_verified_at', null)
            ->update('users', array(
                'email_verified_at'             => $now,
                'verification_token_hash'       => null,
                'verification_token_expires_at' => null,
                // Verified accounts are never candidates for the reaper.
                'account_deletion_scheduled_at' => null,
                'updated_at'                    => $now,
            ));

        $fresh = $this->ci->User_model->find_by_id($user->id);
        if (!$fresh || empty($fresh->email_verified_at)) {
            // Either it was already verified by a racing request (fine, the
            // caller may proceed) or the row vanished.
            if ($fresh && !empty($fresh->email_verified_at)) {
                return array('ok' => true, 'user' => $fresh, 'already_verified' => true);
            }
            return array('ok' => false, 'error' => 'INVALID_OR_EXPIRED_TOKEN');
        }

        $this->audit($user->id, 'auth.email.verified', 'users', $user->public_id);
        return array('ok' => true, 'user' => $fresh);
    }

    /**
     * When the reaper may remove this account, as a UTC timestamp.
     *
     * Read from the same setting the sweep uses, so the date an operator sees
     * on the customer record and the date the worker acts on cannot disagree.
     */
    /** The operator's grace period in days, falling back to 5. */
    public function grace_days() {
        $days = (int)$this->setting('unverified_account_purge_days', 5);
        return $days > 0 ? $days : 5;
    }

    public function deletion_deadline($user) {
        $days = $this->grace_days();
        $base = !empty($user->created_at) ? strtotime($user->created_at.' UTC') : time();
        return gmdate('Y-m-d H:i:s', ($base ?: time()) + ($days * 86400));
    }

    /* -------------------------------------------------------------- */
    /* Password reset                                                 */
    /* -------------------------------------------------------------- */

    /**
     * Begin a password reset. Always returns silently (no user enumeration).
     * Returns the signed token only when a user exists — the caller decides
     * whether to log/email it.
     *
     * @return array{ok:bool, token?:string, user?:object}
     */
    public function begin_password_reset($identifier, $ip = null) {
        $user = $this->ci->User_model->find_by_identifier(trim((string)$identifier));
        if (!$user) {
            // Burn comparable time so the response is indistinguishable.
            $this->ci->signedtoken->issue('nonexistent', 'reset-password', self::RESET_TTL,
                substr(self::DUMMY_BCRYPT, 7, 12));
            return array('ok' => true);
        }
        $token = $this->ci->signedtoken->issue(
            $user->public_id,
            'reset-password',
            self::RESET_TTL,
            $this->password_fingerprint($user)
        );
        $this->audit($user->id, 'auth.password.reset_requested', 'users', $user->public_id, null, null, $ip);
        return array('ok' => true, 'token' => $token, 'user' => $user);
    }

    /**
     * Consume a reset token and set a new password. The token is bound to the
     * user's current password fingerprint, so a second use (or any other
     * outstanding reset) is invalidated as soon as the password changes.
     */
    public function reset_password($token, $new_password, $ip = null) {
        // Read the subject WITHOUT verifying: the signature is bound to the
        // user's password fingerprint, which cannot be known until the user
        // row has been found. Verifying with an empty fingerprint first (the
        // previous behaviour) could never match a token issued with one, so
        // EVERY reset link failed as INVALID_OR_EXPIRED_TOKEN and password
        // reset was unusable for every account. peek() is explicitly
        // untrusted — the authorising check is the verify() below.
        $payload = $this->ci->signedtoken->peek($token, 'reset-password');
        if (!$payload) {
            return array('ok' => false, 'error' => 'INVALID_OR_EXPIRED_TOKEN');
        }
        $user = $this->ci->User_model->find_by_public_id($payload['sub']);
        if (!$user) {
            return array('ok' => false, 'error' => 'USER_NOT_FOUND');
        }
        // The real check: the signature mixes in the current password
        // fingerprint, so a token stops verifying as soon as the password
        // changes — which makes it single-use and invalidates any other
        // outstanding reset for the same account.
        $check = $this->ci->signedtoken->verify($token, 'reset-password',
            $this->password_fingerprint($user));
        if (!$check) {
            return array('ok' => false, 'error' => 'TOKEN_ALREADY_USED');
        }

        $this->ci->db->where('id', $user->id)->update('users', array(
            'password_hash' => $this->hash_password($new_password),
            'updated_at'    => gmdate('Y-m-d H:i:s'),
        ));
        // Revoke all refresh tokens for the user (forced re-login elsewhere).
        $this->ci->db->where('user_id', $user->id)
            ->where('revoked_at IS NULL')
            ->update('refresh_tokens', array('revoked_at' => gmdate('Y-m-d H:i:s')));

        $this->audit($user->id, 'auth.password.reset', 'users', $user->public_id, null, null, $ip);
        return array('ok' => true, 'user' => $this->ci->User_model->find_by_id($user->id));
    }

    /**
     * Let an authenticated user change their password (requires the current one).
     */
    public function change_password($user, $current_password, $new_password) {
        if (!password_verify($current_password, $user->password_hash)) {
            return array('ok' => false, 'error' => 'INVALID_CURRENT_PASSWORD');
        }
        $this->ci->db->where('id', $user->id)->update('users', array(
            'password_hash' => $this->hash_password($new_password),
            'updated_at'    => gmdate('Y-m-d H:i:s'),
        ));
        $this->ci->session->sess_regenerate(true);
        $this->audit($user->id, 'auth.password.changed', 'users', $user->public_id);
        return array('ok' => true);
    }

    /**
     * Administrator-set password change — no current password required,
     * because the acting staff member is the authority (the admin controller
     * gates this path on users.edit, makes it POST-only, audits it against
     * the staff member and notifies the customer; see
     * admin/Users::set_password).
     *
     * Side effects deliberately mirror reset_password(): the hash rotates and
     * every outstanding refresh token dies, so any session or device holding
     * the old credential is signed out at its next refresh. Reset tokens are
     * fingerprint-bound to the hash, which also retires every reset link
     * issued before the change.
     */
    public function force_set_password($user, $new_password) {
        if (!is_string($new_password) || strlen($new_password) < 8) {
            return array('ok' => false, 'error' => 'The new password must be at least 8 characters.');
        }
        $this->ci->db->where('id', $user->id)->update('users', array(
            'password_hash' => $this->hash_password($new_password),
            'updated_at'    => gmdate('Y-m-d H:i:s'),
        ));
        $this->ci->db->where('user_id', $user->id)
            ->where('revoked_at IS NULL')
            ->update('refresh_tokens', array('revoked_at' => gmdate('Y-m-d H:i:s')));
        return array('ok' => true);
    }

    /* -------------------------------------------------------------- */
    /* MFA enrolment                                                  */
    /* -------------------------------------------------------------- */

    /**
     * Begin TOTP enrolment: generates a secret, stores it unverified/encrypted
     * and returns the provisioning URI (for a QR code) and the raw secret.
     */
    public function setup_mfa($user) {
        $secret = Totp::generate_secret();
        $recovery = Totp::generate_recovery_codes();

        $existing = $this->ci->db->where('user_id', $user->id)->where('type', 'TOTP')
            ->get('mfa_methods')->row();
        $data = array(
            'secret'         => $this->ci->encryptionservice->encrypt($secret),
            'recovery_codes' => json_encode($recovery['hashed']),
            'verified'       => 0,
        );
        if ($existing) {
            // Only allow overwriting an unverified enrolment; a verified one must
            // be disabled first to avoid locking the user out.
            if ((int)$existing->verified === 1) {
                return array('ok' => false, 'error' => 'MFA_ALREADY_ENABLED');
            }
            $this->ci->db->where('id', $existing->id)->update('mfa_methods', $data);
        } else {
            $data['user_id'] = $user->id;
            $data['type']    = 'TOTP';
            $this->ci->db->insert('mfa_methods', $data);
        }

        return array(
            'ok'           => true,
            'secret'        => $secret,
            'otpauth_uri'   => Totp::provisioning_uri($secret, $user->email),
            'recovery_codes'=> $recovery['plain'],
        );
    }

    /**
     * Confirm TOTP enrolment with a code and enable MFA on the user.
     */
    public function confirm_mfa($user, $code) {
        $method = $this->ci->db->where('user_id', $user->id)->where('type', 'TOTP')
            ->get('mfa_methods')->row();
        if (!$method) {
            return array('ok' => false, 'error' => 'MFA_NOT_STARTED');
        }
        // Authenticated decryption only (see verify_mfa): corrupt enrolment
        // secrets must fail closed instead of becoming the TOTP seed.
        $secret = $this->ci->encryptionservice->open($method->secret);
        if ($secret === null) {
            return array('ok' => false, 'error' => 'MFA_SECRET_UNREADABLE');
        }
        if (!Totp::verify($secret, $code)) {
            return array('ok' => false, 'error' => 'MFA_INVALID_CODE');
        }
        $this->ci->db->where('id', $method->id)->update('mfa_methods', array('verified' => 1));
        $this->ci->db->where('id', $user->id)->update('users', array('mfa_enabled' => 1));
        $this->audit($user->id, 'auth.mfa.enabled', 'users', $user->public_id);
        return array('ok' => true);
    }

    public function disable_mfa($user, $code = null) {
        $method = $this->ci->db->where('user_id', $user->id)->where('type', 'TOTP')
            ->get('mfa_methods')->row();
        if (!$method) {
            return array('ok' => false, 'error' => 'MFA_NOT_ENABLED');
        }
        if ($code !== null) {
            // Authenticated decryption only (see verify_mfa).
            $secret = $this->ci->encryptionservice->open($method->secret);
            if ($secret === null) {
                return array('ok' => false, 'error' => 'MFA_SECRET_UNREADABLE');
            }
            if (!Totp::verify($secret, $code) && !is_array(Totp::consume_recovery_code($method->recovery_codes, $code))) {
                return array('ok' => false, 'error' => 'MFA_INVALID_CODE');
            }
        }
        $this->ci->db->where('id', $method->id)->delete('mfa_methods');
        $this->ci->db->where('id', $user->id)->update('users', array('mfa_enabled' => 0, 'mfa_secret' => null));
        $this->audit($user->id, 'auth.mfa.disabled', 'users', $user->public_id);
        return array('ok' => true);
    }

    /**
     * Administrator-initiated MFA removal — no code required.
     *
     * This is the door for the customer who lost the device holding their
     * authenticator: disable_mfa() asks for a code, and that is exactly what
     * they cannot produce. The security boundary moves to the caller —
     * the admin controller gates it on `users.edit`, makes it POST-only,
     * audits it against the acting staff member and notifies the customer —
     * so this method deliberately only does the account mutation.
     */
    public function force_disable_mfa($user) {
        if (!$user) {
            return array('ok' => false, 'error' => 'UNKNOWN_USER');
        }
        $method = $this->ci->db->where('user_id', $user->id)->where('type', 'TOTP')
            ->get('mfa_methods')->row();
        if ($method) {
            $this->ci->db->where('id', $method->id)->delete('mfa_methods');
        }
        $this->ci->db->where('id', $user->id)->update('users', array(
            'mfa_enabled'  => 0,
            'mfa_secret'   => null,
            'updated_at'   => gmdate('Y-m-d H:i:s'),
        ));
        return array('ok' => true);
    }

    /* -------------------------------------------------------------- */
    /* API keys                                                       */
    /* -------------------------------------------------------------- */

    /**
     * Mint a new reseller API key for a user. Returns the raw key once (it is
     * stored only as sha256).
     */
    public function create_api_key($user_id, $name = null, array $opts = array()) {
        $raw = 'wind_' . bin2hex(random_bytes(24));
        $public_id = marvy_public_id();
        $this->ci->db->insert('api_keys', array(
            'public_id'              => $public_id,
            'user_id'                => $user_id,
            'name'                   => $name ?: 'API key',
            'key_hash'               => hash('sha256', $raw),
            'prefix'                 => substr($raw, 0, 12),
            'ip_whitelist'           => isset($opts['ip_whitelist']) ? json_encode($opts['ip_whitelist']) : null,
            'scopes'                 => isset($opts['scopes']) ? json_encode($opts['scopes']) : null,
            'rate_limit_per_minute'  => $opts['rate_limit_per_minute'] ?? 60,
            'expires_at'             => $opts['expires_at'] ?? null,
            'created_at'             => gmdate('Y-m-d H:i:s'),
        ));
        $this->audit($user_id, 'api_key.created', 'api_keys', $public_id);
        return array('public_id' => $public_id, 'raw' => $raw);
    }

    /* -------------------------------------------------------------- */
    /* Helpers                                                        */
    /* -------------------------------------------------------------- */

    public function hash_password($plain) {
        // Argon2id when the build supports it, else bcrypt. The constant is
        // only dereferenced after defined() confirms it exists — some PHP
        // builds ship without libargon2.
        if (defined('PASSWORD_ARGON2ID')) {
            return password_hash((string)$plain, PASSWORD_ARGON2ID,
                array('memory_cost' => 65536, 'time_cost' => 4, 'threads' => 2));
        }
        return password_hash((string)$plain, PASSWORD_BCRYPT, array('cost' => 12));
    }

    private function password_fingerprint($user) {
        // A non-secret fragment of the hash that changes whenever the password
        // changes — used to bind reset tokens so they single-use.
        return substr($user->password_hash, 7, 12);
    }

    private function generate_referral_code() {
        do {
            $code = strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));
            $exists = $this->ci->db->where('referral_code', $code)->count_all_results('users');
        } while ($exists > 0);
        return $code;
    }

    private function setting($key, $default = null) {
        try {
            if (!isset($this->ci->Setting_model)) {
                $this->ci->load->model('Setting_model');
            }
            return $this->ci->Setting_model->get($key, $default);
        } catch (Exception $e) {
            return $default;
        }
    }

    private function audit($actor_id, $action, $resource, $resource_id = null,
                           $before = null, $after = null, $ip = null, $user_agent = null) {
        try {
            $this->ci->load->model('Audit_log_model');
            $this->ci->Audit_log_model->record(
                $actor_id, $action, $resource, $resource_id,
                $before, $after,
                $ip ?: $this->ci->input->ip_address(),
                $user_agent ?: $this->ci->input->user_agent(),
                // request_id is protected on MY_Controller: property_exists()
                // reports TRUE for it, but reading it from here raises an
                // Error. Use the public accessor instead.
                method_exists($this->ci, 'request_id') ? $this->ci->request_id() : null
            );
        } catch (Throwable $e) {
            // Audit must never break the request; log and continue. Throwable,
            // not Exception: an Error here would otherwise escape and 500 a
            // request whose real work (e.g. the login) already succeeded.
            log_message('error', 'audit failed: ' . $e->getMessage());
        }
    }
}
