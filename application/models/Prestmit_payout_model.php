<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Money-moving Prestmit payouts (CUSTOMER sale proceeds and TREASURY transfers). */
class Prestmit_payout_model extends MY_Model {
    protected $table = 'prestmit_payouts';
    /** States in which money may already have left, or is about to. */
    const IN_FLIGHT = array('SENDING', 'PROCESSING');
    /** States that still owe a customer money (reserved against treasury transfers; HELD included). */
    const OWED = array('DUE', 'SENDING', 'PROCESSING', 'RETURNED', 'HELD');

    public function find($id) { return $this->db->where('id', (int)$id)->get($this->table)->row(); }
    public function by_public_id($public_id, $kind = null) {
        if (!is_string($public_id) || $public_id === '') return null;
        $this->db->where('public_id', $public_id);
        if ($kind !== null) $this->db->where('kind', $kind);
        return $this->db->get($this->table)->row();
    }
    public function for_sale($sale_id) { return $this->db->where('giftcard_sale_id', (int)$sale_id)->get($this->table)->row(); }
    /** @return array<int, object> keyed by giftcard_sale_id */
    public function for_sales(array $sale_ids) {
        $ids = array_values(array_filter(array_map('intval', $sale_ids)));
        if (!$ids || !$this->db->table_exists($this->table)) return array();
        $out = array();
        foreach ($this->db->where_in('giftcard_sale_id', $ids)->get($this->table)->result() as $row) {
            $out[(int)$row->giftcard_sale_id] = $row;
        }
        return $out;
    }
    public function create(array $fields) {
        if (!$this->db->insert($this->table, $fields)) return null;
        return $this->find($this->db->insert_id());
    }
    /** Compare-and-set: exactly one caller wins a state transition. */
    public function change($id, $from, array $fields, array $extra_where = array()) {
        $fields['updated_at'] = gmdate('Y-m-d H:i:s');
        $this->db->where('id', (int)$id)->where_in('status', (array)$from);
        foreach ($extra_where as $column => $value) $this->db->where($column, $value);
        $ok = $this->db->update($this->table, $fields);
        return $ok && $this->db->affected_rows() === 1;
    }
    public function lock_for_update($id) {
        return $this->db->query('SELECT * FROM prestmit_payouts WHERE id=? FOR UPDATE', array((int)$id))->row();
    }
    public function touch_checked($id) {
        return $this->db->where('id', (int)$id)->where_in('status', self::IN_FLIGHT)
            ->update($this->table, array('last_checked_at' => gmdate('Y-m-d H:i:s')));
    }
    public function listing($kind, $page = 1, $provider_id = null, $per_page = 25) {
        $this->db->where('kind', $kind);
        if ($provider_id !== null) $this->db->where('provider_id', (int)$provider_id);
        return $this->db->order_by('created_at', 'DESC')->order_by('id', 'DESC')
            ->limit($per_page, (max(1, (int)$page) - 1) * $per_page)->get($this->table)->result();
    }
    public function count_listing($kind, $provider_id = null) {
        $this->db->where('kind', $kind);
        if ($provider_id !== null) $this->db->where('provider_id', (int)$provider_id);
        return (int)$this->db->count_all_results($this->table);
    }
    public function open($limit = 25) {
        return $this->db->select('id, last_checked_at')->where_in('status', self::IN_FLIGHT)
            ->order_by('last_checked_at', 'ASC')->order_by('id', 'ASC')
            ->limit(max(1, min(100, (int)$limit)))->get($this->table)->result();
    }
    /** Customer money still owed from this provider's partner wallet. */
    public function owed_total($provider_id) {
        $total = '0';
        $rows = $this->db->select('amount')->where('provider_id', (int)$provider_id)->where('kind', 'CUSTOMER')
            ->where_in('status', self::OWED)->get($this->table)->result();
        foreach ($rows as $row) $total = bcadd($total, (string)$row->amount, 8);
        return bcadd($total, '0', 8);
    }
    public function recent_count($kind, $actor_id, $since) {
        return (int)$this->db->where('kind', $kind)->where('created_by_id', (int)$actor_id)
            ->where('created_at >=', $since)->count_all_results($this->table);
    }
}
