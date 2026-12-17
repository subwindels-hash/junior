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
            return $snapshot;
        } catch (Throwable $e) {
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

    /**
     * Review exactly the snapshot presented to the reviewer. The caller must
     * obtain its fingerprint from review_preview, not from user-submitted bank
     * details. The user row serializes review with future bank-detail saves.
     * This is not wired to a controller or payout path until those saves also
     * take this lock and invalidate the canonical record atomically.
     */
    public function review($user_id, $source, $account_id, $expected_fingerprint, $action, $reason = '', $request_id = null) {
        $user_id = (int)$user_id;
        $source = (string)$source;
        $account_id = (int)$account_id;
        $action = strtoupper((string)$action);
        $reason = trim((string)$reason);
        if (!in_array($action, array('VERIFY', 'REJECT', 'REQUEST_CORRECTION', 'REVOKE'), true)
            || ($action !== 'VERIFY' && $reason === '') || mb_strlen($reason) > 500
            || !is_string($expected_fingerprint) || !preg_match('/^[0-9a-f]{64}$/D', $expected_fingerprint)) {
            return array('ok' => false, 'error' => 'Invalid review or missing reason.');
        }
        try {
            $actor = $this->review_actor($user_id);
            if (!$actor || !$this->ci->db->table_exists('payout_bank_verifications')
                || !$this->ci->db->table_exists('payout_bank_verification_history')) {
                return array('ok' => false, 'error' => 'Review is not authorized or unavailable.');
            }
            if (!$this->ci->db->trans_begin()) throw new RuntimeException('Transaction unavailable');
            $owner = $this->ci->db->query('SELECT * FROM users WHERE id = ? FOR UPDATE', array($user_id))->row();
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
