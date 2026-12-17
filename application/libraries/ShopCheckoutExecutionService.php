<?php
defined('BASEPATH') OR exit('No direct script access allowed');
require_once __DIR__.'/ShopPurchaseExpectation.php';

/**
 * Conservative once-only recovery for an eligible paid checkout.
 * Only one undiscounted digital line in a base-currency wallet is eligible.
 * A crashed or uncertain attempt is NEVER retried automatically: its durable
 * PROCESSING row must be reconciled by staff. Unsupported carts retain the
 * existing same-session path and do not use this worker.
 */
class ShopCheckoutExecutionService {
    private $ci;
    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model(array('Shop_checkout_intent_model', 'Marketplace_order_model', 'Service_transaction_model'));
        $this->ci->load->library(array('EncryptionService', 'MarketplaceService'));
    }

    /** Caller passes a local payment id, never a browser-supplied status. */
    public function complete($payment_id) {
        $tx = $this->ci->db->where('id', (int)$payment_id)->get('payment_transactions')->row();
        if (!$tx || $tx->status !== 'SUCCESS' || empty($tx->verified_at)
            || strpos((string)$tx->idempotency_key, 'payment:deposit:shopchk-') !== 0) {
            return array('status' => 'NOT_APPLICABLE');
        }
        $intent = $this->ci->Shop_checkout_intent_model->by_payment_key($tx->idempotency_key);
        if (!$intent) return array('status' => 'NOT_APPLICABLE');
        // A short transaction serializes all contenders on the intent. It is
        // committed before any purchase/HTTP/ledger work begins.
        try {
            if (!$this->ci->db->trans_begin()) throw new RuntimeException('claim transaction failed');
            $locked = $this->ci->db->query('SELECT * FROM shop_checkout_intents WHERE id = ? FOR UPDATE', array((int)$intent->id))->row();
            if (!$locked) throw new RuntimeException('intent missing');
            $execution = $this->ci->db->where('intent_id', (int)$locked->id)->get('shop_checkout_executions')->row();
            if ($execution) {
                if (!$this->ci->db->trans_commit()) throw new RuntimeException('claim commit failed');
                return array('status' => (string)$execution->status, 'order_id' => $execution->order_id ?? null, 'reason' => $execution->reason_code ?? null);
            }
            $now = gmdate('Y-m-d H:i:s');
            if (!$this->ci->db->insert('shop_checkout_executions', array('intent_id' => (int)$locked->id,
                'payment_transaction_id' => (int)$tx->id, 'status' => 'PROCESSING', 'order_id' => null,
                'reason_code' => null, 'created_at' => $now, 'updated_at' => $now))) throw new RuntimeException('claim insert failed');
            $execution_id = (int)$this->ci->db->insert_id();
            if (!$execution_id || !$this->ci->db->trans_status() || !$this->ci->db->trans_commit()) throw new RuntimeException('claim commit failed');
        } catch (Throwable $e) {
            try { $this->ci->db->trans_rollback(); } catch (Throwable $ignored) {}
            log_message('error', 'Shop checkout execution claim failed; no purchase was started.');
            return array('status' => 'REVIEW');
        }

        try {
            $plain = $this->ci->encryptionservice->open($locked->snapshot_encrypted);
            $snapshot = is_string($plain) && $this->ci->encryptionservice->checkout_snapshot_matches($plain, (string)$locked->snapshot_hash)
                ? json_decode($plain, true) : null;
            if (!is_array($snapshot) || (int)($snapshot['user_id'] ?? 0) !== (int)$locked->user_id
                || (int)$tx->user_id !== (int)$locked->user_id || ($snapshot['version'] ?? null) !== 1) {
                return $this->finish($execution_id, 'REVIEW', 'SNAPSHOT_INVALID');
            }
            $lines = $snapshot['lines'] ?? null;
            if (!is_array($lines) || count($lines) !== 1 || !is_array($lines[0])
                || strtoupper((string)($lines[0]['type'] ?? '')) !== 'DIGITAL'
                || !empty($lines[0]['requires_shipping']) || !empty($snapshot['coupon_id'])
                || bccomp((string)($snapshot['discount'] ?? '0'), '0', 8) !== 0
                || bccomp((string)($snapshot['shipping_cost'] ?? '0'), '0', 8) !== 0) {
                return $this->finish($execution_id, 'NOT_SUPPORTED', 'CART_REQUIRES_SESSION');
            }
            $line = $lines[0];
            $token = $snapshot['checkout_token'] ?? '';
            $key = 'payment:deposit:shopchk-'.substr(hash('sha256', (int)$locked->user_id.':'.$token), 0, 48);
            $base = strtoupper((string)$locked->base_currency);
            $total = (string)$locked->total_base;
            if (!is_string($token) || !preg_match('/^[A-Za-z0-9._-]{16,128}$/D', $token)
                || !hash_equals((string)$tx->idempotency_key, $key)
                || strtoupper((string)($snapshot['currency'] ?? '')) !== $base || $base !== marvy_base_currency()
                || bccomp((string)($snapshot['total'] ?? '0'), $total, 8) !== 0
                || bccomp((string)($line['line_total'] ?? '0'), $total, 8) !== 0
                || bccomp((string)($snapshot['subtotal'] ?? '0'), $total, 8) !== 0
                || (int)($line['quantity'] ?? 0) < 1 || (int)$line['quantity'] > 100
                || bccomp(bcmul((string)($line['unit_price'] ?? '0'), (string)$line['quantity'], 8), $total, 8) !== 0
                || bccomp($total, '0', 8) <= 0 || !$this->verified_credit_covers($tx, $locked, $total, $base)) {
                return $this->finish($execution_id, 'REVIEW', 'PAYMENT_OR_QUOTE_MISMATCH');
            }
            $buyer = $this->ci->db->where('id', (int)$locked->user_id)->get('users')->row();
            if (!$buyer || $buyer->status !== 'ACTIVE') return $this->finish($execution_id, 'REVIEW', 'BUYER_UNAVAILABLE');
            $idem = 'shop:'.(int)$buyer->id.':'.substr(hash('sha256', $token), 0, 48).':'.(int)$line['listing_id'];
            // An order may already exist from the old same-session return flow.
            // Never create or debit again merely because its execution row was absent.
            $prior = $this->ci->Service_transaction_model->find_by_idempotency_key($idem);
            if ($prior) {
                $order = $this->ci->Marketplace_order_model->find_by_transaction($prior->id);
                if (!$order || (int)$order->buyer_id !== (int)$buyer->id || (int)$order->listing_id !== (int)$line['listing_id']
                    || (int)$order->quantity !== (int)$line['quantity'] || (int)$prior->user_id !== (int)$buyer->id
                    || strtoupper((string)$order->currency) !== $base || bccomp((string)$order->gross_amount, $total, 8) !== 0
                    || (int)$prior->service_id !== (int)$line['listing_id'] || (string)$prior->service_domain !== 'MARKETPLACE'
                    || bccomp((string)($order->refunded_amount ?? '0'), '0', 8) > 0
                    || !in_array((string)$order->status, array('PAID', 'DELIVERED', 'COMPLETED', 'ON_HOLD'), true)
                    || !in_array((string)$prior->status, array('PROCESSING', 'SUCCESSFUL'), true)
                    || bccomp((string)$prior->amount, $total, 8) !== 0
                    || !$this->purchase_debit_valid($prior, (int)$buyer->id, $total, $base)) {
                    return $this->finish($execution_id, 'REVIEW', 'EXISTING_ORDER_UNCERTAIN');
                }
                return $this->finish($execution_id, 'COMPLETED', $this->delivery_reason($order), $order->id);
            }
            // Lock the wallet through the entire local purchase. If *any*
            // later movement occurred after this deposit, do not silently
            // spend a balance the buyer may have deliberately used elsewhere.
            // The existing ledger's nested transaction shares this DB lock.
            if (!$this->ci->db->trans_begin()) throw new RuntimeException('wallet lock transaction failed');
            try {
                $wallet = $this->ci->db->where('user_id', (int)$buyer->id)->get('wallets')->row();
                $wallet = $wallet ? $this->ci->db->query('SELECT * FROM wallets WHERE id = ? FOR UPDATE', array((int)$wallet->id))->row() : null;
                $credit = $this->ci->db->where('id', (int)$tx->wallet_transaction_id)->get('wallet_transactions')->row();
                $latest = $wallet ? $this->ci->db->where('wallet_id', (int)$wallet->id)->order_by('id', 'DESC')->limit(1)->get('wallet_transactions')->row() : null;
                if (!$wallet || !$credit || !$latest || (int)$latest->id !== (int)$credit->id
                    || bccomp((string)$wallet->balance, (string)$credit->balance_after, 8) !== 0
                    || !$this->verified_credit_covers($tx, $locked, $total, $base)) {
                    throw new RuntimeException('wallet changed since payment');
                }
                $expected = new ShopPurchaseExpectation((int)$line['listing_id'], (int)$line['quantity'],
                    (string)$line['unit_price'], $total, $base);
                $result = $this->ci->marketplaceservice->purchase($buyer, array(
                    'listing' => (string)$line['listing_public_id'], 'quantity' => (int)$line['quantity'],
                    'idempotency_key' => $idem, 'purchase_expectation' => $expected, 'source' => 'WEB'));
                $order = $result['order'] ?? null;
                $purchase = $result['transaction'] ?? null;
                if (empty($result['ok']) || !$order || !$purchase
                    || (int)$order->buyer_id !== (int)$buyer->id || (int)$order->listing_id !== (int)$line['listing_id']
                    || bccomp((string)$order->gross_amount, $total, 8) !== 0
                    || !in_array((string)$order->status, array('PAID', 'DELIVERED', 'COMPLETED'), true)
                    || !$this->purchase_debit_valid($purchase, (int)$buyer->id, $total, $base)
                    || !$this->ci->db->trans_status() || !$this->ci->db->trans_commit()) {
                    throw new RuntimeException('purchase could not be committed');
                }
            } catch (Throwable $e) {
                try { $this->ci->db->trans_rollback(); } catch (Throwable $ignored) {}
                return $this->finish($execution_id, 'REVIEW', 'PURCHASE_NOT_CONFIRMED');
            }
            return $this->finish($execution_id, 'COMPLETED', $this->delivery_reason($order), $order->id);
        } catch (Throwable $e) {
            // The purchase outcome might be unknown. Do not retry or compensate
            // here: inspect the service transaction and ledger first.
            log_message('error', 'Shop checkout execution requires reconciliation.');
            return $this->finish($execution_id, 'REVIEW', 'EXECUTION_UNCERTAIN');
        }
    }

    private function verified_credit_covers($tx, $intent, $total, $base) {
        $wallet = $this->ci->db->where('user_id', (int)$intent->user_id)->get('wallets')->row();
        $credit = !empty($tx->wallet_transaction_id)
            ? $this->ci->db->where('id', (int)$tx->wallet_transaction_id)->get('wallet_transactions')->row() : null;
        if (!$wallet || !$credit || strtoupper((string)$wallet->currency) !== $base
            || (int)$credit->wallet_id !== (int)$wallet->id || $credit->type !== 'DEPOSIT' || $credit->direction !== 'CREDIT'
            || $credit->reference_type !== 'PaymentTransaction' || (string)$credit->reference_id !== (string)$tx->public_id
            || (string)$credit->idempotency_key !== 'payment:credit:'.$tx->idempotency_key
            || strtoupper((string)$credit->currency) !== $base || bccomp((string)$credit->amount, $total, 8) < 0) return false;
        $entries = $this->ci->db->where('wallet_transaction_id', (int)$credit->id)->get('ledger_entries')->result();
        $debits = '0'; $credits = '0'; $wallet_credit = '0';
        foreach ($entries as $entry) {
            if (strtoupper((string)$entry->currency) !== $base) return false;
            if ($entry->direction === 'DEBIT') $debits = bcadd($debits, (string)$entry->amount, 8);
            elseif ($entry->direction === 'CREDIT') {
                $credits = bcadd($credits, (string)$entry->amount, 8);
                if ($entry->account === 'wallet:'.$wallet->id) $wallet_credit = bcadd($wallet_credit, (string)$entry->amount, 8);
            } else return false;
        }
        return bccomp($debits, (string)$credit->amount, 8) === 0
            && bccomp($credits, (string)$credit->amount, 8) === 0
            && bccomp($wallet_credit, (string)$credit->amount, 8) === 0;
    }

    /** Order creation and actual digital entitlement are separate outcomes. */
    private function delivery_reason($order) {
        $deliveries = $this->ci->db->where('marketplace_order_id', (int)$order->id)
            ->where('user_id', (int)$order->buyer_id)->get('digital_deliveries')->result();
        foreach ($deliveries as $delivery) if (empty($delivery->revoked)) return null;
        return 'DELIVERY_MISSING';
    }

    private function purchase_debit_valid($tx, $user_id, $total, $base) {
        if (empty($tx->wallet_transaction_id)) return false;
        $debit = $this->ci->db->where('id', (int)$tx->wallet_transaction_id)->get('wallet_transactions')->row();
        $wallet = $debit ? $this->ci->db->where('id', (int)$debit->wallet_id)->get('wallets')->row() : null;
        if (!$debit || !$wallet || (int)$wallet->user_id !== $user_id || $debit->type !== 'ORDER_CHARGE'
            || $debit->direction !== 'DEBIT' || $debit->reference_type !== 'ServiceTransaction'
            || (string)$debit->reference_id !== (string)$tx->id || strtoupper((string)$debit->currency) !== $base
            || bccomp((string)$debit->amount, $total, 8) !== 0) return false;
        $entries = $this->ci->db->where('wallet_transaction_id', (int)$debit->id)->get('ledger_entries')->result();
        $dr = '0'; $cr = '0'; $wallet_dr = '0';
        foreach ($entries as $entry) {
            if (strtoupper((string)$entry->currency) !== $base) return false;
            if ($entry->direction === 'DEBIT') {
                $dr = bcadd($dr, (string)$entry->amount, 8);
                if ($entry->account === 'wallet:'.$wallet->id) $wallet_dr = bcadd($wallet_dr, (string)$entry->amount, 8);
            } elseif ($entry->direction === 'CREDIT') $cr = bcadd($cr, (string)$entry->amount, 8);
            else return false;
        }
        return bccomp($dr, $total, 8) === 0 && bccomp($cr, $total, 8) === 0 && bccomp($wallet_dr, $total, 8) === 0;
    }

    private function finish($id, $status, $reason = null, $order_id = null) {
        $updated = $this->ci->db->where('id', (int)$id)->where('status', 'PROCESSING')
            ->update('shop_checkout_executions', array('status' => $status, 'reason_code' => $reason,
                'order_id' => $order_id ? (int)$order_id : null, 'updated_at' => gmdate('Y-m-d H:i:s')));
        if (!$updated || $this->ci->db->affected_rows() !== 1) return array('status' => 'PROCESSING');
        return array('status' => $status, 'order_id' => $order_id, 'reason' => $reason);
    }
}
