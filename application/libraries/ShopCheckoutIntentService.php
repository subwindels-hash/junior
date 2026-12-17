<?php
defined('BASEPATH') OR exit('No direct script access allowed');
require_once __DIR__.'/ShippingAddressValidation.php';

/** Records immutable, encrypted gateway checkout evidence before initiating payment.
 * Recording an intent does not place an order or authorize a wallet debit. */
class ShopCheckoutIntentService {
    private $ci;
    public function __construct() {
        $this->ci =& get_instance();
        $this->ci->load->model(array('Shop_checkout_intent_model', 'Shipping_address_model'));
        $this->ci->load->library('EncryptionService');
    }

    public function reserve($user, array $view, array $input, $method_code) {
        $token = $input['idempotency_key'] ?? null;
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9._-]{16,128}$/D', $token)) {
            return array('ok' => false, 'error' => 'This checkout has expired. Reload checkout before starting a payment.');
        }
        $uid = (int)$user->id;
        if ($uid <= 0 || !isset($view['cart']->user_id) || (int)$view['cart']->user_id !== $uid) {
            return array('ok' => false, 'error' => 'This cart does not belong to your account. No payment was started.');
        }
        // PaymentService strips punctuation except ._- and scopes the key.
        // Include the customer in the digest to prevent cross-account collisions.
        $deposit_key = 'shopchk-'.substr(hash('sha256', $uid.':'.$token), 0, 48);
        $payment_key = PaymentService::IDEM_SCOPE.':'.$deposit_key;
        $lines = array();
        foreach ($view['lines'] as $line) {
            $item = $line['item'];
            $lines[] = array('listing_id' => (int)$item->listing_id,
                'listing_public_id' => (string)$item->listing_public_id,
                'title' => (string)$item->title, 'quantity' => (int)$item->quantity,
                'type' => (string)$item->product_type, 'unit_price' => (string)$line['unit_price'],
                'line_total' => (string)$line['line_total'], 'requires_shipping' => !empty($line['requires_shipping']));
        }
        usort($lines, function ($a, $b) { return strcmp($a['listing_public_id'], $b['listing_public_id']); });
        // Only the checkout fields are stored: never persist CSRF tokens or an
        // arbitrary POST body. Address data is encrypted together with the quote.
        $checkout = array();
        foreach (array('shipping_method', 'shipping_address_id', 'full_name', 'phone', 'line1', 'line2',
                       'city', 'state', 'postal_code', 'country_code', 'save_address') as $key) {
            if (isset($input[$key]) && is_scalar($input[$key])) $checkout[$key] = (string)$input[$key];
        }
        $address = null;
        $instructions = '';
        if (!empty($view['has_physical'])) {
            $instructions = ShippingAddressValidation::instructions($input['delivery_instructions'] ?? null);
            if ($instructions === false) return array('ok' => false, 'error' => 'Delivery instructions must be text of at most 1000 characters. No payment was started.');
            if ($instructions !== '') $checkout['delivery_instructions'] = $instructions;
            $selected = $checkout['shipping_address_id'] ?? '';
            if ($selected !== '') {
                $saved = $this->ci->Shipping_address_model->find_public_for_user($selected, $uid);
                if (!$saved) return array('ok' => false, 'error' => 'Choose one of your saved shipping addresses. No payment was started.');
                $address = array();
                foreach (array('full_name', 'phone', 'line1', 'line2', 'city', 'state', 'postal_code', 'country_code') as $key) {
                    $address[$key] = (string)($saved->$key ?? '');
                }
            } else {
                $address = array();
                foreach (array('full_name', 'phone', 'line1', 'line2', 'city', 'state', 'postal_code', 'country_code') as $key) {
                    $address[$key] = trim((string)($checkout[$key] ?? ''));
                }
            }
            if (!ShippingAddressValidation::valid($address)) {
                return array('ok' => false, 'error' => 'A complete shipping address and valid phone number are required. No payment was started.');
            }
            $address['country_code'] = strtoupper($address['country_code']);
        }
        $snapshot = array('version' => 1, 'user_id' => $uid, 'cart_id' => (int)$view['cart']->id,
            'lines' => $lines, 'subtotal' => (string)$view['subtotal'], 'discount' => (string)$view['discount'],
            'total' => (string)$view['total'], 'currency' => (string)$view['currency'],
            'shipping_cost' => (string)($view['shipping_cost'] ?? '0'),
            'shipping_method_id' => isset($view['shipping_method']) ? (int)$view['shipping_method']->id : null,
            'coupon_id' => isset($view['coupon']) ? (int)$view['coupon']->id : null,
            'payment_method' => (string)$method_code, 'checkout_token' => $token,
            'shipping_address' => $address, 'checkout' => $checkout);
        $json = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) return array('ok' => false, 'error' => 'The checkout details could not be saved. No payment was started.');
        $hash = $this->ci->encryptionservice->checkout_snapshot_digest($json);
        $address_fingerprint = $address ? ShopCheckoutService::shipping_address_fingerprint($address, $instructions) : null;
        $model = $this->ci->Shop_checkout_intent_model;
        $existing = $model->by_payment_key($payment_key);
        if ($existing) return $this->existing_result($existing, $uid, $json, $deposit_key, $address_fingerprint);
        try {
            $cipher = $this->ci->encryptionservice->encrypt($json);
            if (!is_string($cipher) || $cipher === '' || $this->ci->encryptionservice->open($cipher) !== $json) {
                throw new RuntimeException('Could not encrypt intent');
            }
            $id = $model->create(array('public_id' => marvy_public_id(), 'user_id' => $uid,
                'payment_idempotency_key' => $payment_key,
                'quote_fingerprint' => ShopCheckoutService::quote_fingerprint($view),
                'snapshot_hash' => $hash, 'snapshot_encrypted' => $cipher,
                'total_base' => (string)$view['total'], 'base_currency' => (string)$view['currency'],
                'payment_method_code' => (string)$method_code, 'created_at' => gmdate('Y-m-d H:i:s')));
            if (!$id) throw new RuntimeException('Could not insert intent');
            return array('ok' => true, 'deposit_key' => $deposit_key, 'intent_id' => $id,
                'address_fingerprint' => $address_fingerprint);
        } catch (Throwable $e) {
            // A concurrent identical reserve may have won the unique key.
            try { $existing = $model->by_payment_key($payment_key); } catch (Throwable $ignored) { $existing = null; }
            if ($existing) return $this->existing_result($existing, $uid, $json, $deposit_key, $address_fingerprint);
            log_message('error', 'Shop checkout intent could not be saved before payment.');
            return array('ok' => false, 'error' => 'The checkout details could not be saved. No new payment was started.');
        }
    }

    private function existing_result($existing, $uid, $json, $deposit_key, $address_fingerprint) {
        // Compare the authenticated plaintext too: the digest by itself must not
        // authorize a retry if ciphertext is corrupt or no longer decryptable.
        $plain = $this->ci->encryptionservice->open($existing->snapshot_encrypted);
        if ((int)$existing->user_id !== $uid || !is_string($plain) || !hash_equals($plain, $json)
            || !$this->ci->encryptionservice->checkout_snapshot_matches($plain, (string)$existing->snapshot_hash)) {
            return array('ok' => false, 'error' => 'This checkout token belongs to a different cart. Review checkout before proceeding; do not repeat an existing payment.');
        }
        return array('ok' => true, 'deposit_key' => $deposit_key, 'intent_id' => (int)$existing->id, 'duplicate' => true,
            'address_fingerprint' => $address_fingerprint);
    }
}
