<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Records a manual label only: never changes money, entitlement or shipment state. */
class ShopOrderStatusOverrideService {
    const STATUSES = array('PROCESSING', 'ON_HOLD', 'COMPLETED', 'FAILED', 'CANCELED');
    private $ci;
    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model('Audit_log_model');
    }

    public function change($actor_id, $order_public_id, $status, $reason, $confirmed, $expected_current, $request_id = null) {
        if (!is_string($status) || !in_array($status, self::STATUSES, true)
            || !is_string($reason) || trim($reason) === '' || mb_strlen(trim($reason)) > 500
            || $confirmed !== '1' || !is_string($expected_current)
            || !in_array($expected_current, array_merge(array('UNSET'), self::STATUSES), true)) {
            return array('ok' => false, 'error' => 'Choose a status, enter a reason and confirm the change.');
        }
        $reason = trim($reason);
        try {
            if (!$this->ci->db->trans_begin()) throw new ShopOrderOverrideException('Could not start the update.');
            $actor = $this->ci->db->query('SELECT * FROM users WHERE id = ? FOR UPDATE', array((int)$actor_id))->row();
            if (!$actor || $actor->role !== 'SUPER_ADMIN' || $actor->status !== 'ACTIVE') {
                throw new ShopOrderOverrideException('Only an active Super Admin may change this status.');
            }
            $order = $this->ci->db->query('SELECT * FROM marketplace_orders WHERE public_id = ? FOR UPDATE', array((string)$order_public_id))->row();
            if (!$order) throw new ShopOrderOverrideException('Order not found.');
            $old = !empty($order->manual_status) ? (string)$order->manual_status : 'UNSET';
            if ($old !== $expected_current) throw new ShopOrderOverrideException('The status changed while you were reviewing it. Reload and confirm again.');
            if ($old === $status) throw new ShopOrderOverrideException('This status is already set.');
            $now = gmdate('Y-m-d H:i:s');
            if (!$this->ci->db->where('id', (int)$order->id)->update('marketplace_orders', array('manual_status' => $status))
                || !$this->ci->db->insert('shop_order_status_overrides', array('order_id' => (int)$order->id,
                    'actor_id' => (int)$actor->id, 'from_status' => $old, 'to_status' => $status,
                    'reason' => $reason, 'created_at' => $now))
                || !$this->ci->Audit_log_model->record((int)$actor->id, 'shop.order.manual_status', 'marketplace_order',
                    (string)$order->public_id, array('manual_status' => $old),
                    array('manual_status' => $status, 'reason' => $reason), null, null,
                    $request_id === null ? null : mb_substr((string)$request_id, 0, 128))
                || !$this->ci->db->trans_status() || !$this->ci->db->trans_commit()) {
                throw new ShopOrderOverrideException('The status and its history could not be saved.');
            }
            return array('ok' => true);
        } catch (Throwable $e) {
            try { $this->ci->db->trans_rollback(); } catch (Throwable $ignored) {}
            log_message('error', 'Shop order status override was not applied.');
            return array('ok' => false, 'error' => $e instanceof ShopOrderOverrideException ? $e->getMessage() : 'Status update is unavailable.');
        }
    }
}
class ShopOrderOverrideException extends RuntimeException {}
