<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Checkout — /checkout. Charges through the platform's existing payment
 * architecture: ShopCheckoutService turns the cart into one or more
 * marketplace orders, each charged by MarketplaceService::purchase() ->
 * TransactionEngine, exactly the same wallet-charge path every other
 * purchase in this panel already uses.
 *
 * When the customer chooses a gateway method (card/bank/ATM) instead of
 * wallet, the order total is collected as a normal deposit (same
 * PaymentService flow as Add Funds). Card gateways and Fundsvera are offered
 * here whenever their credentials are configured, even if the operator never
 * switched the Add-funds tile on, so a buyer with no wallet balance can still
 * pay. Once
 * that deposit is confirmed the wallet is credited and the pending checkout
 * is completed automatically on the deposit return page
 * (Wallet::deposits / maybe_complete_shop_checkout).
 */
class Checkout extends MY_Controller {

    /** Saved addresses shown in the checkout picker (bounded list). */
    const ADDRESS_PER_PAGE = 50;

    public function __construct() {
        parent::__construct();
        if (!marvy_feature_enabled('marketplace', true)) show_404();
        $this->load->library(array('CartService', 'ShopCheckoutService', 'PaymentService'));
        $this->load->model(array('Wallet_model', 'Shipping_address_model', 'Shipping_method_model', 'Marketplace_listing_model'));
    }

    /** GET /checkout */
    public function index() {
        $user = $this->current_user();

        // Buy-now intent: /checkout?listing=<public_id>&quantity=1
        $listing_param = trim((string)$this->input->get('listing', true));
        if ($listing_param !== '') {
            $qty = (int)$this->input->get('quantity', true);
            if ($qty < 1) $qty = 1;
            $this->session->set_userdata('guest_checkout_intent', array(
                'listing' => $listing_param,
                'quantity' => min(100, $qty),
            ));
            // Keep the URL clean.
            return redirect('checkout');
        }

        if (!$user) {
            if ($this->cartservice->guest_items()) {
                $this->session->set_userdata('redirect_after_login', '/checkout');
                $this->session->set_flashdata('success', 'Sign in or create an account to check out your cart.');
                return redirect('login');
            }
            return $this->guest_checkout();
        }

        if ($this->cartservice->guest_items()) {
            $merged = $this->cartservice->merge_guest($user->id);
            if (empty($merged['ok'])) {
                $this->session->set_flashdata('error', $merged['error']);
                return redirect('guest-cart');
            }
        }
        // Logged in: materialize any guest buy-now intent into the cart.
        $intent = $this->session->userdata('guest_checkout_intent');
        if (is_array($intent) && !empty($intent['listing'])) {
            $this->session->unset_userdata('guest_checkout_intent');
            $add = $this->cartservice->add($user->id, (string)$intent['listing'], (int)($intent['quantity'] ?? 1));
            if (empty($add['ok'])) {
                $this->session->set_flashdata('error', $add['error'] ?? 'That item could not be added to checkout.');
                return redirect('shop');
            }
        }

        $requested_method = $this->input->get('shipping_method', true);
        $quote_input = $requested_method !== null && $requested_method !== ''
            ? array('shipping_method' => $requested_method) : array();
        $check = $this->shopcheckoutservice->quote($user->id, $quote_input, true);
        if (empty($check['ok'])) {
            $this->session->set_flashdata('error', $check['error']);
            return redirect('cart');
        }

        $methods = $this->checkout_methods();

        $pay_currency = marvy_pay_currency();
        $fx_rate = marvy_display_rate($pay_currency);

        $this->render('Checkout', 'public/shop/checkout', array_merge($check['view'], array(
            'wallet' => $this->Wallet_model->for_user($user->id),
            'current_user' => $user,
            'addresses' => $this->Shipping_address_model->for_user($user->id, self::ADDRESS_PER_PAGE),
            'selected_address' => (string)$this->session->flashdata('checkout_selected_address'),
            'delivery_instructions' => (string)$this->session->flashdata('checkout_delivery_instructions'),
            'shipping_methods' => $this->Shipping_method_model->active_for_currency(marvy_base_currency()),
            'displayed_quote_fingerprint' => ShopCheckoutService::quote_fingerprint($check['view']),
            'checkout_token' => bin2hex(random_bytes(16)),
            'payment_methods' => $methods,
            'pay_currency' => $pay_currency,
            'fx_rate' => $fx_rate,
            'pixel_event' => $this->pixel_initiate_checkout($check['view']),
        )));
    }

    /** Guest checkout: show order summary + login/signup forms. */
    private function guest_checkout() {
        $intent = $this->session->userdata('guest_checkout_intent');
        $listing = null;
        $quantity = 1;
        if (is_array($intent) && !empty($intent['listing'])) {
            $listing = $this->Marketplace_listing_model->find_public((string)$intent['listing'], true);
            $quantity = max(1, min(100, (int)($intent['quantity'] ?? 1)));
        }

        if (!$listing) {
            $this->session->unset_userdata('guest_checkout_intent');
            $this->session->set_flashdata('error', 'Choose a product to check out.');
            return redirect('shop');
        }

        $unit_price = $this->effective_listing_price($listing);
        $total = bcmul($unit_price, (string)$quantity, 8);

        // So login/register return the user to checkout.
        $this->session->set_userdata('redirect_after_login', '/checkout');

        $this->render('Checkout', 'public/shop/checkout_guest', array(
            'listing' => $listing,
            'quantity' => $quantity,
            'unit_price' => $unit_price,
            'total' => $total,
            'current_user' => null,
            'pixel_event' => array(
                'event' => 'InitiateCheckout',
                'params' => array(
                    'content_ids' => array((string)$listing->public_id),
                    'content_type' => 'product',
                    'content_name' => (string)$listing->title,
                    'num_items' => (int)$quantity,
                    'currency' => strtoupper((string)($listing->currency ?? (function_exists('marvy_base_currency') ? marvy_base_currency() : 'NGN'))),
                    'value' => round((float)$total, 2),
                ),
            ),
        ));
    }

    private function effective_listing_price($listing) {
        $list = number_format((float)$listing->price, 8, '.', '');
        $promo = isset($listing->promo_price) && $listing->promo_price !== null
            ? number_format((float)$listing->promo_price, 8, '.', '') : null;
        if ($promo !== null && bccomp($promo, '0', 8) > 0 && bccomp($promo, $list, 8) < 0) {
            return $promo;
        }
        return $list;
    }

    /** POST /checkout — charge the cart (wallet) or start a gateway payment. */
    public function place() {
        $user = $this->current_user();
        if (!$user) {
            $this->session->set_userdata('redirect_after_login', '/checkout');
            redirect('login');
            return;
        }
        if ($this->input->method(true) !== 'POST') show_404();
        if ($this->cartservice->guest_items()) {
            $merged = $this->cartservice->merge_guest($user->id);
            if (empty($merged['ok'])) {
                $this->session->set_flashdata('error', $merged['error']);
                return redirect('guest-cart');
            }
        }

        $post = $this->input->post(null, true);
        $post = is_array($post) ? $post : array();
        $quoted = $this->shopcheckoutservice->quote($user->id, $post);
        $displayed = $post['displayed_quote_fingerprint'] ?? null;
        if (empty($quoted['ok'])) {
            $this->session->set_flashdata('error', $quoted['error']);
            return redirect('checkout');
        }
        if (!is_string($displayed) || !hash_equals(ShopCheckoutService::quote_fingerprint($quoted['view']), $displayed)) {
            $this->session->set_flashdata('error', 'Your order or shipping quote changed. Review the updated total before paying. No payment was started.');
            return redirect('checkout');
        }
        $chosen = trim((string)$this->input->post('payment_channel', true));
        if ($chosen === '' || $chosen === 'wallet') {
            $res = $this->shopcheckoutservice->checkout($user, $post, null, null, $displayed);
            if (empty($res['ok'])) {
                $this->session->set_flashdata('error', $res['error']);
                return redirect('checkout');
            }
            return $this->finish_checkout($res);
        }

        return $this->place_via_gateway($chosen, $user, $displayed);
    }

    /** Save the inline address independently of a shipping quote or payment. */
    public function save_address() {
        $user = $this->current_user();
        if (!$user) { $this->session->set_userdata('redirect_after_login', '/checkout'); return redirect('login'); }
        if ($this->input->method(true) !== 'POST') show_404();
        $this->load->library('ShippingAddressService');
        $input = $this->input->post(null, true);
        $instructions = ShippingAddressValidation::instructions(is_array($input) ? ($input['delivery_instructions'] ?? null) : null);
        if ($instructions === false) {
            $this->session->set_flashdata('error', 'Delivery instructions must be text of at most 1000 characters.');
            return redirect('checkout');
        }
        $this->session->set_flashdata('checkout_delivery_instructions', $instructions);
        $result = $this->shippingaddressservice->save((int)$user->id, is_array($input) ? $input : array());
        if (!empty($result['ok'])) {
            $address = $this->Shipping_address_model->find_for_user((int)$result['id'], (int)$user->id);
            if ($address) $this->session->set_flashdata('checkout_selected_address', (string)$address->public_id);
        }
        $this->session->set_flashdata(empty($result['ok']) ? 'error' : 'success', empty($result['ok'])
            ? $result['error'] : 'Address saved. Review it before placing your order.');
        return redirect('checkout');
    }

    /**
     * Collect the order total via a card/bank/ATM gateway deposit, then
     * auto-complete the checkout after the deposit is confirmed.
     */
    private function place_via_gateway($method_code, $user = null, $displayed = null) {
        if (!$user) $user = $this->current_user();
        $quote = $this->shopcheckoutservice->quote($user->id, $this->input->post(null, true));
        if (empty($quote['ok'])) {
            $this->session->set_flashdata('error', $quote['error']);
            return redirect('checkout');
        }
        $view = $quote['view'];
        if (!is_string($displayed) || !hash_equals(ShopCheckoutService::quote_fingerprint($view), $displayed)) {
            $this->session->set_flashdata('error', 'Your order or shipping quote changed. Review the updated total before paying. No payment was started.');
            return redirect('checkout');
        }

        $method = $this->valid_checkout_method($method_code);
        if (!$method) {
            $this->session->set_flashdata('error', 'Choose a valid payment method.');
            return redirect('checkout');
        }

        $pay_currency = marvy_pay_currency();
        $fx_rate = (float)marvy_display_rate($pay_currency);
        if ($fx_rate <= 0) $fx_rate = 1.0;

        // Gross up so the wallet credit (after method fee) covers the full order total.
        // Bonuses are left as extra wallet credit (not grossed down).
        $total_base = (string)$view['total'];
        $pct = (float)($method->fee_percent ?? 0);
        $fixed = (float)($method->fee_fixed ?? 0);
        $denom = 1 - ($pct / 100);
        if ($denom <= 0) $denom = 1;
        $needed_base = bcdiv(bcadd($total_base, (string)$fixed, 8), (string)$denom, 8);
        // Small cushion for rounding when a fee applies so auto-checkout does not fail by a fraction.
        if ($pct > 0 || $fixed > 0) {
            $needed_base = bcadd($needed_base, '0.01000000', 8);
        }
        $pay_amount = bcmul($needed_base, number_format($fx_rate, 8, '.', ''), 8);

        // Preserve the customer-approved server quote before contacting any
        // provider. An error here must fail closed without opening a payment.
        try {
            $this->load->library('ShopCheckoutIntentService');
            $reserved = $this->shopcheckoutintentservice->reserve(
                $user, $view, $this->input->post(null, true), $method->code
            );
        } catch (Throwable $e) {
            log_message('error', 'Shop checkout intent unavailable before payment.');
            $reserved = array('ok' => false, 'error' => 'Checkout could not be saved. No payment was started.');
        }
        if (empty($reserved['ok'])) {
            $this->session->set_flashdata('error', $reserved['error']);
            return redirect('checkout');
        }

        $intent = array(
            'user_id' => (int)$user->id,
            'cart_id' => (int)$view['cart']->id,
            'total_base' => $total_base,
            'quote_fingerprint' => ShopCheckoutService::quote_fingerprint($view),
            'address_fingerprint' => $reserved['address_fingerprint'] ?? null,
            'post' => $this->input->post(null, true),
            'created_at' => time(),
        );

        try {
            $res = $this->paymentservice->deposit($user, array(
                'payment_method' => $method->code,
                'amount' => $pay_amount,
                'currency' => $pay_currency,
                // Checkout may use a configured card/Fundsvera gateway whose
                // Add-funds tile is switched off; the flag is scoped to those
                // adapters inside PaymentService::deposit().
                'allow_inactive_gateway' => true,
                'idempotency_key' => $reserved['deposit_key'],
            ));
        } catch (Throwable $e) {
            log_message('error', 'shop checkout deposit threw: '.$e->getMessage());
            $this->session->set_flashdata('error', 'Could not start the payment right now. Please try again.');
            return redirect('checkout');
        }

        if (empty($res['ok'])) {
            $this->session->set_flashdata('error', $res['error'] ?? 'Could not start the payment.');
            return redirect('checkout');
        }

        $tx = $res['transaction'];
        $intent['deposit_public_id'] = $tx->public_id;
        $intent['deposit_id'] = (int)$tx->id;
        if (!empty($res['duplicate'])) {
            // A deposit replay must never bind an old payment to a newly
            // quoted cart. Retain an existing original session intent, if
            // present, rather than replacing it with the current POST.
            $this->session->set_flashdata('success',
                'This payment is already open. Return to this page in the original session after confirmation; do not start another payment.');
            redirect('dashboard/wallet/deposits/' . $tx->public_id);
            return;
        }
        $this->session->set_userdata('pending_shop_checkout', $intent);

        if (!empty($res['redirect_url'])) {
            return redirect($res['redirect_url']);
        }

        $this->session->set_flashdata('success',
            'Payment ready below. After confirmation, return to this page in the same session to attempt your order. Do not start another payment.');
        redirect('dashboard/wallet/deposits/' . $tx->public_id);
    }

    /**
     * Every way this checkout can be paid.
     *
     * Active deposit methods first (manual bank transfer on a default install),
     * then any hosted gateway whose credentials are configured — card gateways
     * and Fundsvera's bank-transfer checkout — even when its Add-funds tile is
     * switched off. A marketplace buyer with an empty wallet must still be able
     * to pay, and the credentials the operator pasted in Settings are what make
     * that possible.
     *
     * @return array payment_methods rows
     */
    private function checkout_methods() {
        $methods = array();
        try {
            $methods = $this->paymentservice->payable_methods();
        } catch (Throwable $e) {
            $methods = array();
        }
        try {
            $seen = array();
            foreach ($methods as $m) $seen[(string)$m->code] = true;
            foreach ($this->paymentservice->checkout_hosted_methods() as $row) {
                if (isset($seen[(string)$row->code])) continue;
                $seen[(string)$row->code] = true;
                $methods[] = $row;
            }
        } catch (Throwable $e) {
            // Card lookup must never take the whole payment section down.
            log_message('error', 'checkout card methods unavailable: '.$e->getMessage());
        }
        return $methods;
    }

    /** The chosen payment_channel, when this checkout may actually use it. */
    private function valid_checkout_method($code) {
        if (!is_string($code) || $code === '') return null;
        foreach ($this->checkout_methods() as $m) {
            if ((string)$m->code === $code) return $m;
        }
        return null;
    }

    private function finish_checkout($res) {
        $orders = isset($res['orders']) && is_array($res['orders']) ? $res['orders'] : array();
        $value = 0.0;
        $currency = function_exists('marvy_base_currency') ? marvy_base_currency() : 'NGN';
        $ids = array();
        foreach ($orders as $o) {
            if (!is_object($o)) continue;
            $line_total = (float)($o->gross_amount ?? 0) + (float)($o->shipping_cost ?? 0);
            $value += $line_total;
            if (!empty($o->currency)) $currency = (string)$o->currency;
            if (!empty($o->public_id)) $ids[] = (string)$o->public_id;
        }
        if (!empty($orders)) {
            $this->session->set_flashdata('pixel_event', json_encode(array(
                'event' => 'Purchase',
                'params' => array(
                    'content_ids' => $ids,
                    'content_type' => 'product',
                    'num_items' => count($orders),
                    'currency' => strtoupper((string)$currency),
                    'value' => round($value, 2),
                ),
            )));
        }
        $this->session->set_flashdata('success',
            count($orders) === 1 ? 'Order placed successfully.' : count($orders) . ' orders placed successfully.');
        if (count($orders) === 1) {
            return redirect('dashboard/marketplace/orders/' . $orders[0]->public_id);
        }
        redirect('dashboard/marketplace/orders');
    }

    private function render($title, $view, array $data) {
        $this->load->view('layouts/main', array(
            'content_view' => $view,
            'data' => array_merge(array('title' => $title), $data),
        ));
    }

    private function pixel_initiate_checkout(array $view) {
        $ids = array();
        $count = 0;
        foreach (($view['lines'] ?? array()) as $line) {
            $item = isset($line['item']) ? $line['item'] : null;
            if ($item && is_object($item) && !empty($item->public_id)) {
                $ids[] = (string)$item->public_id;
                $count += isset($line['quantity']) ? (int)$line['quantity'] : 1;
            }
        }
        return array(
            'event' => 'InitiateCheckout',
            'params' => array(
                'content_ids' => array_values($ids),
                'content_type' => 'product',
                'num_items' => $count > 0 ? $count : count($ids),
                'currency' => strtoupper((string)($view['currency'] ?? (function_exists('marvy_base_currency') ? marvy_base_currency() : 'NGN'))),
                'value' => round((float)($view['total'] ?? 0), 2),
            ),
        );
    }
}
