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
     * Payment status, kept strictly separate from the order status: the money
     * side is answered by the escrow transaction plus what has already gone
     * back, never by the fulfilment state of the goods. Order status PENDING
     * means the charge has not landed — UNPAID — whatever the transaction row
     * claims mid-flight.
     */
    public static function payment_status($order) {
        if (!$order) return 'UNPAID';
        $gross    = isset($order->gross_amount) ? (string) $order->gross_amount : '0';
        $refunded = (isset($order->refunded_amount) && $order->refunded_amount !== null)
            ? (string) $order->refunded_amount : '0';
        if (bccomp($refunded, '0', 8) > 0) {
            return bccomp($refunded, $gross, 8) >= 0 ? 'REFUNDED' : 'PARTIALLY_REFUNDED';
        }
        // Order status PENDING means the charge never landed — UNPAID —
        // whatever the transaction row claims mid-flight.
        if (strtoupper((string) $order->status) === 'PENDING') return 'UNPAID';
        $stx = strtoupper((string) (isset($order->payment_status) ? $order->payment_status : ''));
        if (in_array($stx, array('FAILED', 'CANCELLED'), true)) return 'FAILED';
        if ($stx === 'REFUNDED') return 'REFUNDED';
        if (property_exists($order, 'payment_status') && $stx === '') return 'UNKNOWN';
        if ($stx === 'PENDING') return 'PENDING';
        // SUCCESSFUL settles the escrow; PROCESSING is a wallet purchase
        // sitting IN escrow — the money is already secured, which is exactly
        // what "PAID" means to the buyer. Both, and a missing legacy row,
        // read PAID once the order itself is past PENDING.
        return 'PAID';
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
            ->select('marketplace_orders.*, marketplace_listings.title AS listing_title, marketplace_listings.public_id AS listing_public_id, marketplace_listings.product_type AS product_type, users.username AS buyer_username, users.email AS buyer_email, stx.status AS payment_status, stx.public_id AS payment_transaction_public_id, stx.provider_reference AS service_provider_reference', false)
            ->from($this->table)
            ->join('marketplace_listings', 'marketplace_listings.id = marketplace_orders.listing_id', 'left')
            ->join('users', 'users.id = marketplace_orders.buyer_id', 'left')
            ->join('service_transactions stx', 'stx.id = marketplace_orders.service_transaction_id', 'left')
            ->where('marketplace_orders.public_id', $public_id)->get()->row();
    }

    /** Buyers only ever see orders they bought, optionally one status of them. */
    public function for_user($user_id, $limit = 25, $offset = 0, $status = null) {
        $query = $this->db
            ->select($this->list_projection().', marketplace_listings.title AS listing_title, stx.status AS payment_status', false)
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
            ->select($this->list_projection().', marketplace_listings.title AS listing_title, marketplace_listings.product_type, users.username AS buyer_username, users.email AS buyer_email, stx.status AS payment_status', false)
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
            'status', 'delivered_at',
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

    /** The payment axis of the queue filter — see payment_status(). */
    private function payment_filter($payment) {
        switch ($payment) {
            case 'UNPAID':
                $this->db->where('marketplace_orders.status', 'PENDING');
                break;
            case 'PENDING':
                // A charge still in flight: the transaction is open and the
                // order has not been marked paid yet.
                $this->db->where('marketplace_orders.status', 'PENDING');
                $this->db->where_in('stx.status', array('PENDING', 'PROCESSING'));
                break;
            case 'PAID':
                // Money secured and not returned: the order is past PENDING,
                // the transaction is open or settled (PROCESSING is escrow,
                // SUCCESSFUL is settled), and nothing has gone back.
                $this->db->where('marketplace_orders.status !=', 'PENDING');
                $this->db->group_start()
                    ->where('stx.status', 'SUCCESSFUL')
                    ->or_where('stx.status', 'PROCESSING')
                    ->group_end();
                $this->db->group_start()
                    ->where('marketplace_orders.refunded_amount', null)
                    ->or_where('marketplace_orders.refunded_amount <=', '0')
                    ->group_end();
                break;
            case 'FAILED':
                $this->db->where_in('stx.status', array('FAILED', 'CANCELLED'));
                break;
            case 'REFUNDED':
                $this->db->where('marketplace_orders.refunded_amount >= marketplace_orders.gross_amount', null, false);
                break;
            case 'PARTIALLY_REFUNDED':
                $this->db->where('marketplace_orders.refunded_amount >', '0');
                $this->db->where('marketplace_orders.refunded_amount < marketplace_orders.gross_amount', null, false);
                break;
        }
    }
}
