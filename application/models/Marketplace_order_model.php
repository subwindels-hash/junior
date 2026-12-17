<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Marketplace orders bind a buyer to a platform-owned listing. There is no
 * seller side: the counterpart to every order is the platform itself, so the
 * model carries no seller id, fee split or payout reference.
 */
class Marketplace_order_model extends MY_Model {
    protected $table = 'marketplace_orders';

    public function create(array $data) {
        $this->db->insert($this->table, $data);
        $id = (int)$this->db->insert_id();
        // Every order gets its human-facing purchase order number at birth:
        // PO-YYYY-NNNNNN, derived from the id this insert just took, so no
        // sequence table and no lock. One extra UPDATE inside whatever
        // transaction opened the order — a receipt without a number is not a
        // receipt.
        if ($id && empty($data['po_number'])) {
            $this->db->where('id', $id)->update($this->table, array(
                'po_number' => self::po_format(
                    $id, isset($data['created_at']) ? $data['created_at'] : gmdate('Y-m-d H:i:s')
                ),
            ));
        }
        return $id;
    }

    /** PO-YYYY-NNNNNN from the order's own id and creation year. */
    public static function po_format($id, $created_at) {
        $year = gmdate('Y', strtotime($created_at.' UTC'));
        return sprintf('PO-%s-%06d', $year, (int) $id);
    }

    /**
     * Report the linked wallet purchase, not the order's workflow state.
     * A paid label requires a settled/open service transaction and a linked
     * wallet debit (or an explicitly zero-value transaction). Missing or
     * contradictory evidence remains UNKNOWN for staff investigation.
     */
    public static function payment_status($order) {
        if (!$order) return 'UNKNOWN';
        $gross = isset($order->gross_amount) ? (string)$order->gross_amount : '0';
        $refunded = isset($order->refunded_amount) ? (string)$order->refunded_amount : '0';
        if (bccomp($refunded, '0', 8) > 0) {
            return bccomp($refunded, $gross, 8) >= 0 ? 'REFUNDED' : 'PARTIALLY_REFUNDED';
        }
        $status = strtoupper((string)($order->payment_status ?? ''));
        if ($status === 'REFUNDED') return 'REFUNDED';
        if (in_array($status, array('FAILED', 'CANCELLED'), true)) return 'FAILED';
        if ($status === 'PENDING') return 'PENDING';
        if (in_array($status, array('SUCCESSFUL', 'PROCESSING'), true)
            && ((int)($order->payment_wallet_transaction_id ?? 0) > 0
                || (isset($order->payment_amount) && bccomp((string)$order->payment_amount, '0', 8) === 0))) {
            return 'PAID';
        }
        return 'UNKNOWN';
    }

    /**
     * Fulfilment status, the third axis: what the GOODS are doing, which is
     * neither the payment nor the escrow state. Shipments speak for physical
     * orders, digital deliveries for downloads, and the encrypted-delivery
     * flow falls back to the order's own progress.
     */
    public static function fulfilment_status($order, $shipment, $deliveries = array()) {
        if ($shipment) return strtoupper((string) $shipment->status);
        $any = false; $live = false;
        foreach ((array) $deliveries as $delivery) {
            $any = true;
            if (empty($delivery->revoked)) { $live = true; break; }
        }
        if ($any) return $live ? 'FULFILLED' : 'REVOKED';
        // A completed order is not evidence that a file was granted or a
        // physical shipment was delivered. Require the corresponding record.
        if (in_array(strtoupper((string)($order->product_type ?? '')), array('DIGITAL', 'PHYSICAL'), true)) return 'UNFULFILLED';
        $status = strtoupper((string) $order->status);
        if ($status === 'COMPLETED') return 'FULFILLED';
        if (in_array($status, array('DELIVERED', 'DISPUTED'), true)) return 'DELIVERED';
        return 'UNFULFILLED';
    }

    /** The status the last hold was taken from — how release-hold gets home. */
    public function last_hold_from($order_id) {
        $row = $this->db->where('order_id', (int) $order_id)
            ->where('to_status', 'ON_HOLD')
            ->order_by('id', 'DESC')->limit(1)
            ->get('marketplace_order_events')->row();
        return $row ? $row->from_status : null;
    }

    public function find_id($id) {
        return $this->db->where('id', (int)$id)->get($this->table)->row();
    }

    public function find_public($public_id) {
        return $this->db->where('public_id', $public_id)->get($this->table)->row();
    }

    public function find_by_transaction($transaction_id) {
        return $this->db->where('service_transaction_id', (int)$transaction_id)
            ->get($this->table)->row();
    }

    public function detail_public($public_id) {
        return $this->db
            ->select('marketplace_orders.*, marketplace_listings.title AS listing_title, marketplace_listings.public_id AS listing_public_id, marketplace_listings.product_type AS product_type, users.username AS buyer_username, users.email AS buyer_email, stx.status AS payment_status, stx.wallet_transaction_id AS payment_wallet_transaction_id, stx.amount AS payment_amount, stx.public_id AS payment_transaction_public_id, stx.provider_reference AS service_provider_reference', false)
            ->from($this->table)
            ->join('marketplace_listings', 'marketplace_listings.id = marketplace_orders.listing_id', 'left')
            ->join('users', 'users.id = marketplace_orders.buyer_id', 'left')
            ->join('service_transactions stx', 'stx.id = marketplace_orders.service_transaction_id', 'left')
            ->where('marketplace_orders.public_id', $public_id)->get()->row();
    }

    /** Buyers only ever see orders they bought, optionally one status of them. */
    public function for_user($user_id, $limit = 25, $offset = 0, $status = null) {
        $query = $this->db
            ->select($this->list_projection().', marketplace_listings.title AS listing_title, stx.status AS payment_status, stx.wallet_transaction_id AS payment_wallet_transaction_id, stx.amount AS payment_amount', false)
            ->from($this->table)
            ->join('marketplace_listings', 'marketplace_listings.id = marketplace_orders.listing_id', 'left')
            ->join('service_transactions stx', 'stx.id = marketplace_orders.service_transaction_id', 'left')
            ->where('marketplace_orders.buyer_id', (int)$user_id);
        if ($status !== null && $status !== '') {
            $query->where('marketplace_orders.status', strtoupper((string) $status));
        }
        return $query
            ->order_by('marketplace_orders.created_at', 'DESC')
            ->order_by('marketplace_orders.id', 'DESC')
            ->limit($limit, $offset)->get()->result();
    }

    public function update_fields($id, array $fields) {
        $fields['updated_at'] = $this->now_utc();
        return $this->db->where('id', (int)$id)->update($this->table, $fields);
    }

    public function transition($id, $from, $to, array $fields = array()) {
        $fields['status'] = $to;
        $fields['updated_at'] = $this->now_utc();
        $this->db->where('id', (int)$id)->where('status', $from)
            ->update($this->table, $fields);
        return $this->db->affected_rows() === 1;
    }

    public function record_event($order_id, $actor_id, $event_type, $from, $to, $note = null) {
        $this->db->insert('marketplace_order_events', array(
            'order_id' => (int)$order_id,
            'actor_id' => $actor_id ? (int)$actor_id : null,
            'event_type' => substr(strtoupper($event_type), 0, 32),
            'from_status' => $from,
            'to_status' => $to,
            'note' => $note === null ? null : substr($note, 0, 500),
            'created_at' => $this->now_utc(),
        ));
        return (int)$this->db->insert_id();
    }

    public function events($order_id) {
        return $this->db->where('order_id', (int)$order_id)
            ->order_by('created_at', 'ASC')->get('marketplace_order_events')->result();
    }

    /** Administrative classifications are append-only and separate from escrow events. */
    public function manual_status_history($order_id) {
        return $this->db->where('order_id', (int)$order_id)->order_by('id', 'ASC')
            ->get('shop_order_status_overrides')->result();
    }

    public function due_for_release($limit = 50) {
        return $this->db->select($this->list_projection(), false)
            ->where('status', 'DELIVERED')
            ->where('release_due_at IS NOT NULL', null, false)
            ->where('release_due_at <=', gmdate('Y-m-d H:i:s'))
            ->order_by('release_due_at', 'ASC')->limit((int)$limit)
            ->get($this->table)->result();
    }

    public function admin_search(array $filters = array(), $limit = 25, $offset = 0) {
        $this->admin_filters($filters);
        return $this->db
            ->select($this->list_projection().', marketplace_listings.title AS listing_title, marketplace_listings.product_type, users.username AS buyer_username, users.email AS buyer_email, stx.status AS payment_status, stx.wallet_transaction_id AS payment_wallet_transaction_id, stx.amount AS payment_amount', false)
            ->order_by('marketplace_orders.created_at', 'DESC')
            ->order_by('marketplace_orders.id', 'DESC')
            ->limit($limit, $offset)->get()->result();
    }

    public function admin_count(array $filters = array()) {
        $this->admin_filters($filters);
        return (int)$this->db->count_all_results();
    }

    /**
     * List/worker projection deliberately excludes delivery_encrypted. Queue
     * pages and cron release do not need fulfilment ciphertext in memory.
     */
    private function list_projection() {
        $columns = array(
            'id', 'public_id', 'po_number', 'service_transaction_id', 'listing_id',
            'buyer_id', 'quantity', 'unit_price', 'gross_amount', 'shipping_cost', 'currency',
            'status', 'manual_status', 'delivered_at',
            'release_due_at', 'released_at',
            'refunded_amount', 'refunded_quantity',
            'dispute_reason', 'disputed_at', 'resolved_at', 'resolved_by',
            'created_at', 'updated_at',
        );
        return implode(', ', array_map(function ($column) {
            return 'marketplace_orders.'.$column;
        }, $columns));
    }

    /**
     * Shared by the queue's list and its count, so the two can never disagree
     * about which rows a filter means. The joins live here for the same
     * reason: the search reaches across orders, listings, buyers and the
     * escrow transaction, and the count has to reach across exactly the same
     * set or the pager lies.
     */
    private function admin_filters(array $filters) {
        $this->db->from($this->table);
        $this->db->join('marketplace_listings', 'marketplace_listings.id = marketplace_orders.listing_id', 'left');
        $this->db->join('users', 'users.id = marketplace_orders.buyer_id', 'left');
        $this->db->join('service_transactions stx', 'stx.id = marketplace_orders.service_transaction_id', 'left');
        if (!empty($filters['status'])) {
            $this->db->where('marketplace_orders.status', strtoupper($filters['status']));
        }
        if (in_array(($filters['manual_status'] ?? ''), array('PROCESSING', 'ON_HOLD', 'COMPLETED', 'FAILED', 'CANCELED'), true)) {
            $this->db->where('marketplace_orders.manual_status', $filters['manual_status']);
        }
        if (!empty($filters['payment'])) {
            $this->payment_filter(strtoupper($filters['payment']));
        }
        if (in_array(($filters['product_type'] ?? ''), array('DIGITAL', 'PHYSICAL'), true)) {
            $this->db->where('marketplace_listings.product_type', $filters['product_type']);
        }
        if (!empty($filters['date_from'])) $this->db->where('marketplace_orders.created_at >=', $filters['date_from'].' 00:00:00');
        if (!empty($filters['date_to'])) $this->db->where('marketplace_orders.created_at <', gmdate('Y-m-d', strtotime($filters['date_to'].' UTC +1 day')).' 00:00:00');
        if (!empty($filters['search'])) {
            $term = trim($filters['search']);
            $this->db->group_start()
                ->like('marketplace_orders.public_id', $term)
                ->or_like('marketplace_orders.po_number', $term)
                ->or_like('users.username', $term)
                ->or_like('users.email', $term)
                ->or_like('marketplace_listings.title', $term)
                ->or_like('stx.provider_reference', $term)
                ->or_like('marketplace_orders.service_transaction_id', $term)
                ->group_end();
        }
    }

    /** Keep queue filters aligned with payment_status(), including missing evidence. */
    private function payment_filter($payment) {
        $positive_refund = array('REFUNDED', 'PARTIALLY_REFUNDED');
        if (!in_array($payment, $positive_refund, true)) {
            $this->db->group_start()->where('marketplace_orders.refunded_amount', null)
                ->or_where('marketplace_orders.refunded_amount <=', '0')->group_end();
        }
        switch ($payment) {
            case 'PENDING':
                $this->db->where('stx.status', 'PENDING');
                break;
            case 'PAID':
                $this->db->where_in('stx.status', array('SUCCESSFUL', 'PROCESSING'));
                $this->db->group_start()->where('stx.wallet_transaction_id >', 0)
                    ->or_where('stx.amount', '0')->group_end();
                break;
            case 'FAILED':
                $this->db->where_in('stx.status', array('FAILED', 'CANCELLED'));
                break;
            case 'REFUNDED':
                $this->db->group_start()
                    ->where('marketplace_orders.refunded_amount >', '0')
                    ->where('marketplace_orders.refunded_amount >= marketplace_orders.gross_amount', null, false)
                    ->or_group_start()->group_start()->where('marketplace_orders.refunded_amount', null)
                        ->or_where('marketplace_orders.refunded_amount <=', '0')->group_end()
                        ->where('stx.status', 'REFUNDED')->group_end()->group_end();
                break;
            case 'PARTIALLY_REFUNDED':
                $this->db->where('marketplace_orders.refunded_amount >', '0');
                $this->db->where('marketplace_orders.refunded_amount < marketplace_orders.gross_amount', null, false);
                break;
            case 'UNKNOWN':
                $this->db->group_start()->where('stx.id', null)
                    ->or_where_not_in('stx.status', array('PENDING', 'SUCCESSFUL', 'PROCESSING', 'FAILED', 'CANCELLED', 'REFUNDED'))
                    ->or_group_start()->where_in('stx.status', array('SUCCESSFUL', 'PROCESSING'))
                        ->group_start()->where('stx.wallet_transaction_id', null)->or_where('stx.wallet_transaction_id <=', 0)->group_end()
                        ->where('stx.amount !=', '0')->group_end()
                    ->group_end();
                break;
        }
    }
}
