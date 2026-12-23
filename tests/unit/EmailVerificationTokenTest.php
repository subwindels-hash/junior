<?php
use PHPUnit\Framework\TestCase;

/**
 * The verification credential itself.
 *
 * Covers the security requirements that are easy to claim and hard to prove:
 * tokens are stored hashed, are single-use, expire independently of the
 * account-deletion deadline, a resend invalidates the previous link, and
 * success clears the reaper's deadline so a verified account can never be
 * deleted for being unverified.
 *
 * Driven against the real AuthService and the shipped schema (FakeDb is built
 * from the migration DDL, so migration 053's columns are the ones under test).
 */
class EmailVerificationTokenTest extends TestCase
{
    /** @var FakeDb */
    private $db;
    /** @var VerificationHarness */
    private $ci;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(dirname(__DIR__));
        if (!defined('BASEPATH')) define('BASEPATH', $root.'/system/');
        if (!defined('APPPATH')) define('APPPATH', $root.'/application/');
        if (!class_exists('CI_Model')) eval('class CI_Model { public $db; }');
        if (!function_exists('get_instance')) {
            eval('function &get_instance() { return $GLOBALS["__fake_ci"]; }');
        }
        if (!function_exists('log_message')) eval('function log_message($l, $m) {}');
        require_once dirname(__DIR__).'/_support/IntegrationHarness.php';
        require_once $root.'/application/core/MY_Model.php';
        require_once $root.'/application/core/Env.php';
        require_once $root.'/application/libraries/SignedToken.php';
        require_once $root.'/application/libraries/Totp.php';
        require_once $root.'/application/libraries/EncryptionService.php';
        require_once $root.'/application/libraries/AuthService.php';
        // EncryptionService refuses to construct without a key. A fixed test
        // key is fine here: nothing is decrypted outside this process.
        putenv('ENCRYPTION_KEY=testkey0000000000000000000000000000');
    }

    protected function setUp(): void
    {
        if (class_exists('Setting_model')) Setting_model::flush_cache();
        $this->ci = new VerificationHarness();
        $this->db = $this->ci->db;
        $GLOBALS['__fake_ci'] = $this->ci;
        $this->ci->model('Setting_model');
        // Loaded eagerly: the fixture reads users back through it, and in the
        // real app AuthService's constructor is what registers it.
        $this->ci->model('User_model');
        $this->ci->Setting_model->set('unverified_account_purge_days', 5, 'security');
        $this->ci->Setting_model->set('email_verification_required', true, 'security');
        Setting_model::flush_cache();
    }

    protected function tearDown(): void
    {
        if (class_exists('Setting_model')) Setting_model::flush_cache();
        unset($GLOBALS['__fake_ci']);
    }

    /* ------------------------------ fixtures ----------------------------- */

    private function user($verified = false)
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->insert('users', array(
            'public_id'         => 'u'.substr(md5((string)mt_rand()), 0, 20),
            'username'          => 'tok'.mt_rand(1000, 999999),
            'email'             => 'tok'.mt_rand(1000, 999999).'@example.test',
            'password_hash'     => '$2y$10$abcdefghijklmnopqrstuv',
            'status'            => 'ACTIVE',
            'role'              => 'CUSTOMER',
            'timezone'          => 'UTC',
            'locale'            => 'en',
            'email_verified_at' => $verified ? $now : null,
            'mfa_enabled'       => 0,
            'created_at'        => $now,
            'updated_at'        => $now,
            'account_deletion_scheduled_at' => $verified ? null : gmdate('Y-m-d H:i:s', time() + 5 * 86400),
        ));
        $id = (int)$this->db->insert_id();
        return $this->ci->User_model->find_by_id($id);
    }

    private function service()
    {
        return new AuthService();
    }

    /** Read the users row straight from the double (MY_Model::find_by_id caches nothing). */
    private function row($id)
    {
        return $this->db->where('id', $id)->get('users')->row();
    }

    /* ------------------------------- tests ------------------------------- */

    /** 4: only the HASH is ever stored. */
    public function testOnlyTheHashOfTheTokenIsStored()
    {
        $user = $this->user();
        $token = $this->service()->issue_verification_token($user);

        $row = $this->row($user->id);
        $this->assertSame(hash('sha256', $token), $row->verification_token_hash);
        $this->assertNotSame($token, $row->verification_token_hash, 'the raw token must not be at rest');

        // Nowhere in the row does the plaintext appear.
        $this->assertStringNotContainsString($token, json_encode($row));
    }

    /** 4: single use — a token that worked cannot be replayed. */
    public function testATokenCannotBeUsedTwice()
    {
        $user = $this->user();
        $token = $this->service()->issue_verification_token($user);

        $first = $this->service()->verify_email($token);
        $this->assertTrue($first['ok']);

        $second = $this->service()->verify_email($token);
        $this->assertFalse($second['ok'], 'a used link must not verify again');
        $this->assertSame('INVALID_OR_EXPIRED_TOKEN', $second['error']);
    }

    /** 4: expiry is independent of the five-day deletion deadline. */
    public function testAnExpiredTokenIsRejectedEvenForAFreshAccount()
    {
        $user = $this->user();
        $token = $this->service()->issue_verification_token($user);

        // Age just the token, leaving the account deadline far in the future.
        $this->db->where('id', $user->id)->update('users', array(
            'verification_token_expires_at' => gmdate('Y-m-d H:i:s', time() - 60),
        ));

        $res = $this->service()->verify_email($token);
        $this->assertFalse($res['ok']);
        $this->assertSame('INVALID_OR_EXPIRED_TOKEN', $res['error']);

        $row = $this->row($user->id);
        $this->assertNull($row->email_verified_at, 'an expired token must not verify');
    }

    /** 4: asking for a new link invalidates the one already sent. */
    public function testResendingInvalidatesThePreviousLink()
    {
        $user = $this->user();
        $old = $this->service()->issue_verification_token($user);
        $new = $this->service()->issue_verification_token($user);

        $this->assertNotSame($old, $new);

        $stale = $this->service()->verify_email($old);
        $this->assertFalse($stale['ok'], 'the superseded link must stop working');

        $fresh = $this->service()->verify_email($new);
        $this->assertTrue($fresh['ok'], 'the newest link is the one that works');
    }

    /** 6: successful verification clears the token AND the reaper deadline. */
    public function testVerifyingClearsTheDeadlineSoTheReaperCannotTouchIt()
    {
        $user = $this->user();
        $this->assertNotNull($this->row($user->id)->account_deletion_scheduled_at);

        $token = $this->service()->issue_verification_token($user);
        $this->assertTrue($this->service()->verify_email($token)['ok']);

        $row = $this->row($user->id);
        $this->assertNotNull($row->email_verified_at);
        $this->assertNull($row->verification_token_hash, 'the token is invalidated on use');
        $this->assertNull($row->verification_token_expires_at);
        $this->assertNull($row->account_deletion_scheduled_at,
            'a verified account must not remain a deletion candidate');
    }

    /** Malformed input is refused without touching the database. */
    public function testGarbageTokensAreRejected()
    {
        $svc = $this->service();
        foreach (array('', '   ', 'not-a-token', str_repeat('z', 64), str_repeat('a', 63)) as $bad) {
            $res = $svc->verify_email($bad);
            $this->assertFalse($res['ok'], 'accepted malformed token: '.var_export($bad, true));
            $this->assertSame('INVALID_OR_EXPIRED_TOKEN', $res['error']);
        }
    }

    /** No token → no verification, and no information about who exists. */
    public function testAnUnknownTokenIsIndistinguishableFromAnExpiredOne()
    {
        $unknown = $this->service()->verify_email(str_repeat('a', 64));
        $this->assertFalse($unknown['ok']);
        $this->assertSame('INVALID_OR_EXPIRED_TOKEN', $unknown['error']);

        $user = $this->user();
        $token = $this->service()->issue_verification_token($user);
        $this->db->where('id', $user->id)->update('users', array(
            'verification_token_expires_at' => gmdate('Y-m-d H:i:s', time() - 60),
        ));
        $expired = $this->service()->verify_email($token);

        $this->assertSame($unknown['error'], $expired['error'],
            'the two failures must not be distinguishable to a prober');
    }

    /**
     * 3: the window is 120 hours from REGISTRATION. A resend must not extend
     * it, or an unverified account could be kept alive indefinitely just by
     * requesting links.
     */
    public function testAskingForANewLinkDoesNotExtendTheDeletionDeadline()
    {
        $user = $this->user();
        $created = gmdate('Y-m-d H:i:s', time() - 4 * 86400);
        $due = gmdate('Y-m-d H:i:s', strtotime($created.' UTC') + 5 * 86400);
        $this->db->where('id', $user->id)->update('users', array(
            'created_at'                    => $created,
            'account_deletion_scheduled_at' => $due,
        ));

        $this->service()->issue_verification_token($this->row($user->id));

        $this->assertSame($due, $this->row($user->id)->account_deletion_scheduled_at,
            'a resend must not move the deadline off created_at + grace');
    }

    /** 9.11: the sweep is idempotent — a retry reports success, not an error. */
    public function testVerifyIsIdempotentForAnAlreadyVerifiedUser()
    {
        $user = $this->user();
        $token = $this->service()->issue_verification_token($user);
        $this->assertTrue($this->service()->verify_email($token)['ok']);

        // A brand-new token for the same, already-verified user: it must not
        // un-verify them and must not error.
        $again = $this->service()->issue_verification_token($this->row($user->id));
        $res = $this->service()->verify_email($again);
        $this->assertTrue($res['ok'], 'a replayed session must not fail');
        $this->assertNotNull($this->row($user->id)->email_verified_at);
    }
}

/**
 * A CI instance for AuthService: harness DB + real models.
 */
class VerificationHarness
{
    public $db;
    public $load;
    public $config;
    public $session;
    public $input;
    public $inner;
    public $signedtoken;
    public $encryptionservice;
    public $totp;

    public function __construct()
    {
        $this->inner = new IntegrationHarness();
        $this->db = $this->inner->db;
        $this->load = $this->inner->load;
        $this->config = $this->inner->config;
        $this->session = new VerificationSession();
        $this->input = new VerificationInput();
        $this->signedtoken = new SignedToken();
        $this->encryptionservice = new VerificationEncryption();
        $this->totp = new VerificationTotp();
    }

    public function __get($name)
    {
        // IntegrationHarness registers models under their real class name
        // (`User_model`), so try the exact name BEFORE the lowercased one.
        if (isset($this->inner->{$name})) return $this->inner->{$name};
        $lower = strtolower($name);
        return $this->inner->{$lower} ?? null;
    }

    public function __isset($name)
    {
        return isset($this->inner->{$name}) || isset($this->inner->{strtolower($name)});
    }

    public function model($name)
    {
        $this->inner->model($name);
        return $this;
    }

    public function library($name, $params = null, $object = null)
    {
        return $this;
    }
}

class VerificationSession
{
    public $data = array();
    public function userdata($key) { return $this->data[$key] ?? null; }
    public function set_userdata($key, $value = null)
    {
        if (is_array($key)) { $this->data = array_merge($this->data, $key); return; }
        $this->data[$key] = $value;
    }
    public function unset_userdata($key) { unset($this->data[$key]); }
    public function sess_destroy() { $this->data = array(); }
}

class VerificationInput
{
    public function ip_address() { return '203.0.113.9'; }
    public function user_agent() { return 'PHPUnit'; }
}

class VerificationEncryption
{
    public function encrypt($v) { return 'enc:'.$v; }
    public function decrypt($v) { return preg_replace('/^enc:/', '', $v); }
}

class VerificationTotp
{
    public function verify($secret, $code) { return false; }
}
