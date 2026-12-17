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

    /** Read-only evidence, always bound to the checkout's owner and payment key.
     * An execution claim is not itself proof of payment or delivery. */
    public function reconciliation_evidence($intent) {
        $payment = $this->db->where('user_id', (int)$intent->user_id)
            ->where('idempotency_key', (string)$intent->payment_idempotency_key)
            ->get('payment_transactions')->row();
        $execution = $this->db->where('intent_id', (int)$intent->id)
            ->get('shop_checkout_executions')->row();
        $mismatch = $execution && (!$payment || (int)$execution->payment_transaction_id !== (int)$payment->id);
        $order = null;
        if ($execution && !$mismatch && !empty($execution->order_id)) {
            $order = $this->db->where('id', (int)$execution->order_id)
                ->where('buyer_id', (int)$intent->user_id)->get('marketplace_orders')->row();
            if (!$order) $mismatch = true;
        }
        return array('payment' => $payment, 'execution' => $execution,
            'order' => $order, 'mismatch' => (bool)$mismatch);
    }

    private function admin_filters(array $filters) {
        $this->db->from($this->table)
            ->join('users', 'users.id = shop_checkout_intents.user_id', 'left')
            ->join('payment_transactions pt', 'pt.idempotency_key = shop_checkout_intents.payment_idempotency_key AND pt.user_id = shop_checkout_intents.user_id', 'left')
            ->join('shop_checkout_executions sce', 'sce.intent_id = shop_checkout_intents.id', 'left')
            ->join('marketplace_orders so', 'so.id = sce.order_id AND so.buyer_id = shop_checkout_intents.user_id AND sce.payment_transaction_id = pt.id', 'left');
        if (!empty($filters['status'])) $this->db->where('pt.status', $filters['status']);
        $execution = $filters['execution'] ?? '';
        if ($execution === 'NOT_ATTEMPTED') $this->db->where('sce.id', null);
        elseif (in_array($execution, array('PROCESSING', 'REVIEW', 'NOT_SUPPORTED', 'COMPLETED'), true)) $this->db->where('sce.status', $execution);
        if (!empty($filters['search'])) {
            $term = trim((string)$filters['search']);
            $this->db->group_start()->like('shop_checkout_intents.public_id', $term)
                ->or_like('users.username', $term)->or_like('users.email', $term)
                ->or_like('pt.public_id', $term)->or_like('pt.internal_reference', $term)
                ->or_like('pt.provider_tx_id', $term)->or_like('so.po_number', $term)->group_end();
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
