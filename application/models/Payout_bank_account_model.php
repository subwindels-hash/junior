<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** A customer's verified Naira payout account. The full number stays encrypted. */
class Payout_bank_account_model extends MY_Model {
    protected $table = 'payout_bank_accounts';
    /** Safe projection for views: no encrypted number, no fingerprint. */
    const PUBLIC_FIELDS = 'id, public_id, user_id, provider_id, bank_code, bank_name, account_last4,
        verified_name, provider_bank_account_id, status, created_at, updated_at';

    public function find($id) {
        return $this->db->select(self::PUBLIC_FIELDS)->where('id', (int)$id)->get($this->table)->row();
    }
    /** @return array<int, object> keyed by id */
    public function find_many(array $ids) {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) return array();
        $out = array();
        foreach ($this->db->select(self::PUBLIC_FIELDS)->where_in('id', $ids)->get($this->table)->result() as $row) {
            $out[(int)$row->id] = $row;
        }
        return $out;
    }
    /**
     * The encrypted account number, for paying a referral payout by hand.
     * Service-only: never pass the result to a view without decrypting it on
     * a staff screen that needs the full number.
     */
    public function encrypted_number($id) {
        $row = $this->db->select('account_number_encrypted')->where('id', (int)$id)->get($this->table)->row();
        return $row ? (string)$row->account_number_encrypted : null;
    }
    public function active_for_user($user_id) {
        return $this->db->select(self::PUBLIC_FIELDS)->where('user_id', (int)$user_id)->where('status', 'VERIFIED')
            ->order_by('created_at', 'DESC')->order_by('id', 'DESC')->limit(1)->get($this->table)->row();
    }
    public function create(array $fields) {
        if (!$this->db->insert($this->table, $fields)) return null;
        return $this->find($this->db->insert_id());
    }
    /** One active account per customer: retire every other one. */
    public function retire_others($user_id, $keep_id) {
        return $this->db->where('user_id', (int)$user_id)->where('id !=', (int)$keep_id)->where('status', 'VERIFIED')
            ->update($this->table, array('status' => 'RETIRED', 'updated_at' => gmdate('Y-m-d H:i:s')));
    }
    /** Another customer already holds this real account (by keyed fingerprint). */
    public function fingerprint_used_by_other($fingerprint, $user_id) {
        return $this->db->where('account_fingerprint', (string)$fingerprint)->where('user_id !=', (int)$user_id)
            ->where('status', 'VERIFIED')->count_all_results($this->table) > 0;
    }
    public function recent_count($user_id, $since) {
        return (int)$this->db->where('user_id', (int)$user_id)->where('created_at >=', $since)->count_all_results($this->table);
    }
}
