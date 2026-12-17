<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Canonical administrator-review record for a customer's payout destination.
 * Provider resolution is not administrator approval. This service fails closed
 * when the migration, key, ciphertext, review or account is unavailable.
 */
class BankVerificationService {
    private $ci;

    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->library('EncryptionService');
    }

    /** HMAC a length-safe, domain-separated representation of reviewed details. */
    public function fingerprint($source, $account_id, $bank, $number, $holder, $bank_name, $provider_id = '', $provider_account_id = '') {
        $payload = json_encode(array('payout-bank-review-v1', (string)$source,
            (string)$account_id, (string)$bank, (string)$number, (string)$holder,
            (string)$bank_name, (string)$provider_id, (string)$provider_account_id), JSON_UNESCAPED_UNICODE);
        if ($payload === false) return null;
        return hash_hmac('sha256', $payload, EncryptionService::resolve_key());
    }

    /**
     * Return the verified destination for service use only (contains NUBAN).
     * Never render or log this result. $provider_account_id, when supplied,
     * pins the result to the exact provider-account row captured by a payout.
     */
    public function verified_destination($user_id, $provider_account_id = null) {
        try {
            if ((int)$user_id <= 0 || !$this->ci->db->table_exists('payout_bank_verifications')) return null;
            $review = $this->ci->db->where('user_id', (int)$user_id)->get('payout_bank_verifications')->row();
            if (!$review || $review->status !== 'VERIFIED' || empty($review->reviewed_fingerprint)
                || empty($review->reviewed_by_id) || (int)$review->reviewed_by_id === (int)$user_id
                || empty($review->reviewed_at)) return null;
            if ($provider_account_id !== null && ($review->account_source !== 'PROVIDER'
                || (int)$review->bank_account_id !== (int)$provider_account_id || (int)$provider_account_id <= 0)) return null;
            $snapshot = $this->snapshot((int)$user_id, $review->account_source, (int)$review->bank_account_id);
            if (!$snapshot || !hash_equals((string)$review->reviewed_fingerprint, $snapshot['fingerprint'])) return null;
            return array('source' => $review->account_source, 'account_id' => $snapshot['account_id'],
                'bank_name' => $snapshot['bank_name'], 'number' => $snapshot['number'],
                'account_name' => $snapshot['account_name']);
        } catch (Throwable $e) {
            log_message('error', 'Bank verification lookup failed; payout blocked.');
            return null;
        }
    }
    /**
     * Returns a destination and its exact, most recent administrator review
     * event. Call inside a transaction holding the owner row lock when using
     * the result to create or claim a payout. Never expose the full result to
     * a view or log. An older event cannot survive a revoke or re-verification.
     */
    public function verified_binding($user_id, $provider_account_id = null) {
        try {
            $destination = $this->verified_destination($user_id, $provider_account_id);
            if (!$destination || !$this->ci->db->table_exists('payout_bank_verification_history')) return null;
            $current = $this->ci->db->where('user_id', (int)$user_id)->get('payout_bank_verifications')->row();
            $event = $this->ci->db->where('user_id', (int)$user_id)->order_by('id', 'DESC')->limit(1)
                ->get('payout_bank_verification_history')->row();
            if (!$current || !$event || (int)$event->id <= 0 || $event->action !== 'VERIFY'
                || $event->new_status !== 'VERIFIED' || $event->account_source !== $current->account_source
                || (int)$event->bank_account_id !== (int)$current->bank_account_id
                || (int)$event->actor_id !== (int)$current->reviewed_by_id
                || empty($event->reviewed_fingerprint) || empty($current->reviewed_fingerprint)
                || !hash_equals((string)$current->reviewed_fingerprint, (string)$event->reviewed_fingerprint)) return null;
            $destination['review_history_id'] = (int)$event->id;
            return $destination;
        } catch (Throwable $e) {
            log_message('error', 'Payout review binding unavailable; payout blocked.');
            return null;
        }
    }

    /** Internal only: contains a full account number. */
    private function snapshot($user_id, $source, $account_id) {
        if ($source === 'PROVIDER' && $account_id > 0) {
            $row = $this->ci->db->where('id', $account_id)->where('user_id', $user_id)
                ->get('payout_bank_accounts')->row();
            if (!$row || $row->status !== 'VERIFIED' || empty($row->provider_bank_account_id)) return null;
            $bank = (string)$row->bank_code;
            $name = (string)$row->verified_name;
            $number = $this->ci->encryptionservice->open($row->account_number_encrypted);
            $bank_name = (string)$row->bank_name;
            $provider_id = (string)$row->provider_id;
            $provider_account = (string)$row->provider_bank_account_id;
        } elseif ($source === 'TYPED' && !$account_id) {
            $row = $this->ci->db->where('id', $user_id)->get('users')->row();
            if (!$row || empty($row->payout_account_encrypted)) return null;
            $bank = (string)$row->payout_bank_name;
            $bank_name = $bank;
            $name = (string)$row->payout_account_name;
            $number = $this->ci->encryptionservice->open($row->payout_account_encrypted);
            $provider_id = $provider_account = '';
        } else return null;
        if (!is_string($number) || !preg_match('/^[0-9]{10}$/D', $number)
            || trim($bank) === '' || trim($bank_name) === '' || trim($name) === '') return null;
        $fingerprint = $this->fingerprint($source, $account_id, $bank, $number, $name,
            $bank_name, $provider_id, $provider_account);
        if (!$fingerprint) return null;
        return array('account_id' => $account_id, 'bank_name' => $bank_name,
            'account_name' => $name, 'number' => $number, 'fingerprint' => $fingerprint);
    }

    /** A permitted reviewer sees a masked, snapshot-bound preview, never the NUBAN. */
    public function review_preview($user_id, $source, $account_id = 0) {
        try {
            $actor = $this->review_actor($user_id);
            if (!$actor) return null;
            $snapshot = $this->snapshot((int)$user_id, (string)$source, (int)$account_id);
            if (!$snapshot) return null;
            $snapshot['last4'] = substr($snapshot['number'], -4);
            unset($snapshot['number']);
            $snapshot['source'] = (string)$source;
            if (!$this->ci->db->table_exists('payout_bank_verification_history')) return null;
            $latest = $this->ci->db->select('id')->where('user_id', (int)$user_id)->order_by('id', 'DESC')->limit(1)->get('payout_bank_verification_history')->row();
            $snapshot['history_id'] = $latest ? (int)$latest->id : 0;
            return $snapshot;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Reveal the current reviewed candidate to an authorized reviewer only.
     * The audit must succeed before returning the number; never log the number.
     */
    public function reveal_for_review($user_id, $source, $account_id, $fingerprint, $history_id, $request_id = null) {
        try {
            $actor = $this->review_actor($user_id);
            if (!$actor || ($actor->role ?? '') !== 'SUPER_ADMIN' || !is_string($fingerprint) || !preg_match('/^[0-9a-f]{64}$/D', $fingerprint)
                || !preg_match('/^[0-9]+$/D', (string)$history_id)) return null;
            $preview = $this->review_preview($user_id, $source, $account_id);
            $snapshot = $this->snapshot((int)$user_id, (string)$source, (int)$account_id);
            if (!$preview || !$snapshot || (int)$preview['history_id'] !== (int)$history_id
                || !hash_equals($fingerprint, $preview['fingerprint'])
                || !hash_equals($fingerprint, $snapshot['fingerprint'])) return null;
            $this->ci->load->model('Audit_log_model');
            if (!$this->ci->Audit_log_model->record((int)$actor->id, 'payout.bank_account.revealed', 'users',
                (string)(int)$user_id, null, array('source' => (string)$source, 'account_id' => (int)$account_id ?: null),
                null, null, $request_id === null ? null : mb_substr((string)$request_id, 0, 128))) return null;
            return array('source' => (string)$source, 'account_id' => (int)$account_id,
                'bank_name' => $snapshot['bank_name'], 'account_name' => $snapshot['account_name'],
                'number' => $snapshot['number'], 'fingerprint' => $fingerprint, 'history_id' => (int)$history_id);
        } catch (Throwable $e) {
            log_message('error', 'Bank account reveal unavailable.');
            return null;
        }
    }

    /** Authorize the actual signed-in reviewer, not a caller-provided role or id. */
    private function review_actor($owner_id) {
        $this->ci->load->library('AuthService');
        $auth = $this->ci->authservice;
        $actor = $auth->user();
        if (!$actor || (int)$actor->id <= 0 || (int)$actor->id === (int)$owner_id
            || ($actor->status ?? '') !== 'ACTIVE' || !$auth->can('users.verify_bank')) return null;
        return $actor;
    }

    /** Notify all active super admins after a successful account-save commit. */
    public function notify_super_admins_after_save($user_id) {
        try {
            $customer = $this->ci->db->select('public_id, username')->where('id', (int)$user_id)->get('users')->row();
            if (!$customer) return;
            $admins = $this->ci->db->select('id')->where('role', 'SUPER_ADMIN')->where('status', 'ACTIVE')->get('users')->result();
            $this->ci->load->library('NotificationService');
            foreach ($admins as $admin) {
                try {
                    if (!$this->ci->notificationservice->notify_bank_review_needed($admin->id, $customer->public_id, $customer->username)) {
                        log_message('error', 'Bank review alert could not be delivered to an administrator.');
                    }
                } catch (Throwable $e) {
                    log_message('error', 'Bank review alert could not be delivered to an administrator.');
                }
            }
        } catch (Throwable $e) {
            // The account save was already committed; never repeat it or call a payout provider.
            log_message('error', 'Bank review administrator notification failed.');
        }
    }

    /**
     * Called by account-save paths while holding the owner row lock, inside
     * their transaction. A new save invalidates any previous approval, even
     * when the customer later re-enters the original details.
     */
    public function reset_after_save($user_id, $source, $account_id = 0) {
        $has_current = $this->ci->db->table_exists('payout_bank_verifications');
        $has_history = $this->ci->db->table_exists('payout_bank_verification_history');
        if (!$has_current && !$has_history) return true; // installation predates migration 055
        if (!$has_current || !$has_history) return false;
        $user_id = (int)$user_id;
        $account_id = (int)$account_id;
        if ($user_id <= 0 || !in_array($source, array('TYPED', 'PROVIDER'), true)
            || ($source === 'TYPED' && $account_id !== 0) || ($source === 'PROVIDER' && $account_id <= 0)) return false;
        $old = $this->ci->db->where('user_id', $user_id)->get('payout_bank_verifications')->row();
        $status = $source === 'PROVIDER' ? 'REQUIRES_REVIEW' : 'PENDING';
        $now = gmdate('Y-m-d H:i:s');
        $fields = array('account_source' => $source, 'bank_account_id' => $account_id ?: null,
            'status' => $status, 'reviewed_fingerprint' => null, 'reviewed_by_id' => null,
            'reviewed_at' => null, 'reason' => null, 'updated_at' => $now);
        if ($old) {
            if (!$this->ci->db->where('user_id', $user_id)->update('payout_bank_verifications', $fields)) return false;
        } else {
            $fields['user_id'] = $user_id;
            $fields['created_at'] = $now;
            if (!$this->ci->db->insert('payout_bank_verifications', $fields)) return false;
        }
        return (bool)$this->ci->db->insert('payout_bank_verification_history', array(
            'user_id' => $user_id, 'account_source' => $source, 'bank_account_id' => $account_id ?: null,
            'action' => 'ACCOUNT_SAVED', 'previous_status' => $old ? $old->status : null,
            'new_status' => $status, 'actor_id' => $user_id, 'created_at' => $now));
    }

    /**
     * Review exactly the snapshot presented to the reviewer. The caller must
     * obtain its fingerprint from review_preview, not from user-submitted bank
     * details. The user row serializes review with future bank-detail saves.
     * Customer save paths take the same lock and invalidate the record.
     */
    public function review($user_id, $source, $account_id, $expected_fingerprint, $action, $reason = '', $request_id = null, $expected_history_id = null) {
        $user_id = (int)$user_id;
        $source = (string)$source;
        $account_id = (int)$account_id;
        $action = strtoupper((string)$action);
        $reason = trim((string)$reason);
        if (!in_array($action, array('VERIFY', 'REJECT', 'REQUEST_CORRECTION', 'REVOKE'), true)) {
            return array('ok' => false, 'error' => 'Select a valid bank review action and try again.');
        }
        if ($action !== 'VERIFY' && $reason === '') {
            return array('ok' => false, 'error' => 'Enter a reason to reject, request correction, or revoke verification.');
        }
        if (mb_strlen($reason) > 500) return array('ok' => false, 'error' => 'The review reason must be 500 characters or fewer.');
        if (!is_string($expected_fingerprint) || !preg_match('/^[0-9a-f]{64}$/D', $expected_fingerprint)) {
            return array('ok' => false, 'error' => 'The account review is invalid. Refresh the page and try again.');
        }
        try {
            $actor = $this->review_actor($user_id);
            if (!$actor || !$this->ci->db->table_exists('payout_bank_verifications')
                || !$this->ci->db->table_exists('payout_bank_verification_history')) {
                return array('ok' => false, 'error' => 'Review is not authorized or unavailable.');
            }
            if (!$this->ci->db->trans_begin()) throw new RuntimeException('Transaction unavailable');
            $owner = $this->ci->db->query('SELECT * FROM users WHERE id = ? FOR UPDATE', array($user_id))->row();
            if ($expected_history_id !== null) {
                if (!preg_match('/^[0-9]+$/D', (string)$expected_history_id)) throw new RuntimeException('Invalid review revision');
                $latest = $this->ci->db->select('id')->where('user_id', $user_id)->order_by('id', 'DESC')->limit(1)->get('payout_bank_verification_history')->row();
                if ((int)$expected_history_id !== ($latest ? (int)$latest->id : 0)) throw new RuntimeException('Review revision changed');
            }
            // Provider account retirement or edits must not race the review.
            // Typed account edits already lock the owning users row on update.
            if ($owner && $source === 'PROVIDER' && $account_id > 0) {
                $this->ci->db->query('SELECT * FROM payout_bank_accounts WHERE id = ? FOR UPDATE', array($account_id))->row();
            }
            $snapshot = $owner ? $this->snapshot($user_id, $source, $account_id) : null;
            if (!$snapshot || !hash_equals($snapshot['fingerprint'], $expected_fingerprint)) {
                throw new RuntimeException('The reviewed details changed. Refresh and review them again.');
            }
            $old = $this->ci->db->where('user_id', $user_id)->get('payout_bank_verifications')->row();
            if ($action === 'REVOKE' && (!$old || $old->status !== 'VERIFIED'
                || $old->account_source !== $source || (int)$old->bank_account_id !== $account_id)) {
                throw new RuntimeException('There is no matching verified account to revoke.');
            }
            $prior = $old ? (string)$old->status : null;
            $status = $action === 'VERIFY' ? 'VERIFIED' : ($action === 'REJECT' ? 'REJECTED'
                : ($action === 'REVOKE' ? 'REVOKED' : (($old && $old->status !== 'VERIFIED') ? $old->status : 'REQUIRES_REVIEW')));
            $now = gmdate('Y-m-d H:i:s');
            $fields = array('account_source' => $source, 'bank_account_id' => $account_id ?: null,
                'status' => $status, 'reviewed_by_id' => (int)$actor->id, 'reviewed_at' => $now,
                'reviewed_fingerprint' => $action === 'VERIFY' ? $snapshot['fingerprint'] : null,
                'reason' => $reason !== '' ? $reason : null, 'updated_at' => $now);
            if ($old) {
                if (!$this->ci->db->where('user_id', $user_id)->update('payout_bank_verifications', $fields)) throw new RuntimeException('Review could not be saved.');
            } else {
                $fields['user_id'] = $user_id;
                $fields['created_at'] = $now;
                if (!$this->ci->db->insert('payout_bank_verifications', $fields)) throw new RuntimeException('Review could not be saved.');
            }
            $request_id = $request_id === null ? null : mb_substr((string)$request_id, 0, 128);
            if (!$this->ci->db->insert('payout_bank_verification_history', array(
                'user_id' => $user_id, 'account_source' => $source, 'bank_account_id' => $account_id ?: null,
                'action' => $action, 'previous_status' => $prior, 'new_status' => $status,
                'actor_id' => (int)$actor->id, 'reason' => $reason !== '' ? $reason : null,
                'reviewed_fingerprint' => $snapshot['fingerprint'], 'request_id' => $request_id, 'created_at' => $now))) {
                throw new RuntimeException('Review history could not be saved.');
            }
            $this->ci->load->model('Audit_log_model');
            if (!$this->ci->Audit_log_model->record((int)$actor->id, 'payout.bank_account.review_'.strtolower($action),
                'users', (string)$user_id, array('status' => $prior), array('status' => $status,
                'source' => $source, 'account_id' => $account_id ?: null, 'reason' => $reason), null, null, $request_id)) {
                throw new RuntimeException('Review audit could not be saved.');
            }
            if (!$this->ci->db->trans_status() || !$this->ci->db->trans_commit()) throw new RuntimeException('Review could not be committed.');
        } catch (Throwable $e) {
            try { $this->ci->db->trans_rollback(); } catch (Throwable $ignored) {}
            return array('ok' => false, 'error' => 'Review failed or the details changed. Refresh and try again.');
        }
        try {
            $this->ci->load->library('NotificationService');
            $events = array('VERIFY' => 'bank_account.verified', 'REJECT' => 'bank_account.rejected',
                'REQUEST_CORRECTION' => 'bank_account.review_required', 'REVOKE' => 'bank_account.revoked');
            $message = 'Your payout account review status is '.str_replace('_', ' ', strtolower($status)).'.'
                .($reason !== '' ? ' '.$reason : '');
            $this->ci->notificationservice->notify($user_id, $events[$action], $message);
        } catch (Throwable $ignored) {
            log_message('error', 'Bank review notification failed.');
        }
        return array('ok' => true, 'status' => $status);
    }

}
