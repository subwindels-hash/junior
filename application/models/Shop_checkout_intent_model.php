<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Append-only checkout evidence. A payment may be found by its unique key. */
class Shop_checkout_intent_model extends MY_Model {
    protected $table = 'shop_checkout_intents';

    public function by_payment_key($key) {
        return $this->db->where('payment_idempotency_key', $key)->get($this->table)->row();
    }

    public function admin_find($public_id) {
        return $this->db->where('public_id', $public_id)->get($this->table)->row();
    }

    private function admin_filters(array $filters) {
        $this->db->from($this->table)
            ->join('users', 'users.id = shop_checkout_intents.user_id', 'left')
            ->join('payment_transactions pt', 'pt.idempotency_key = shop_checkout_intents.payment_idempotency_key AND pt.user_id = shop_checkout_intents.user_id', 'left')
            ->join('shop_checkout_executions sce', 'sce.intent_id = shop_checkout_intents.id', 'left')
            ->join('marketplace_orders so', 'so.id = sce.order_id AND so.buyer_id = shop_checkout_intents.user_id', 'left');
        if (!empty($filters['status'])) $this->db->where('pt.status', $filters['status']);
        if (!empty($filters['search'])) {
            $term = trim((string)$filters['search']);
            $this->db->group_start()->like('shop_checkout_intents.public_id', $term)
                ->or_like('users.username', $term)->or_like('users.email', $term)
                ->or_like('pt.public_id', $term)->or_like('pt.provider_tx_id', $term)->group_end();
        }
    }

    public function admin_search(array $filters, $limit = 25, $offset = 0) {
        $this->admin_filters($filters);
        return $this->db->select('shop_checkout_intents.id, shop_checkout_intents.public_id, shop_checkout_intents.user_id, shop_checkout_intents.total_base, shop_checkout_intents.base_currency, shop_checkout_intents.payment_method_code, shop_checkout_intents.created_at, users.username AS buyer_username, pt.public_id AS payment_public_id, pt.status AS payment_status, sce.status AS execution_status, sce.reason_code AS execution_reason, so.public_id AS linked_order_public_id, so.po_number AS linked_order_po', false)
            ->order_by('shop_checkout_intents.created_at', 'DESC')->order_by('shop_checkout_intents.id', 'DESC')
            ->limit((int)$limit, (int)$offset)->get()->result();
    }

    public function admin_count(array $filters) {
        $this->admin_filters($filters);
        return (int)$this->db->count_all_results();
    }

    public function create(array $row) {
        if (!$this->db->insert($this->table, $row)) return false;
        return (int)$this->db->insert_id();
    }
}
