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
 * PaymentService flow as Add Funds). Once that deposit is confirmed the
 * wallet is credited and the pending checkout is completed automatically
 * on the deposit return page (Wallet::deposits / maybe_complete_shop_checkout).
 */
class Checkout extends Auth_Controller {

    /** Saved addresses shown in the checkout picker (bounded list). */
    const ADDRESS_PER_PAGE = 50;

    public function __construct() {
        parent::__construct();
        if (!marvy_feature_enabled('marketplace', true)) show_404();
        $this->load->library(array('CartService', 'ShopCheckoutService', 'PaymentService'));
        $this->load->model(array('Wallet_model', 'Shipping_address_model', 'Shipping_method_model'));
    }

    /** GET /checkout */
    public function index() {
        $check = $this->shopcheckoutservice->quote($this->current_user->id);
        if (empty($check['ok'])) {
            $this->session->set_flashdata('error', $check['error']);
            return redirect('cart');
        }

        $methods = array();
        try { $methods = $this->paymentservice->payable_methods(); } catch (Throwable $e) { $methods = array(); }

        $pay_currency = marvy_pay_currency();
        $fx_rate = marvy_display_rate($pay_currency);

        $this->render('Checkout', 'public/shop/checkout', array_merge($check['view'], array(
            'wallet' => $this->Wallet_model->for_user($this->current_user->id),
            'current_user' => $this->current_user,
            'addresses' => $this->Shipping_address_model->for_user($this->current_user->id, self::ADDRESS_PER_PAGE),
            'shipping_methods' => $this->Shipping_method_model->active_for_currency(marvy_base_currency()),
            'checkout_token' => bin2hex(random_bytes(16)),
            'payment_methods' => $methods,
            'pay_currency' => $pay_currency,
            'fx_rate' => $fx_rate,
        )));
    }

    /** POST /checkout — charge the cart (wallet) or start a gateway payment. */
    public function place() {
        if ($this->input->method(true) !== 'POST') show_404();

        $chosen = trim((string)$this->input->post('payment_channel', true));
        if ($chosen === '' || $chosen === 'wallet') {
            $res = $this->shopcheckoutservice->checkout($this->current_user, $this->input->post(null, true));
            if (empty($res['ok'])) {
                $this->session->set_flashdata('error', $res['error']);
                return redirect('checkout');
            }
            return $this->finish_checkout($res);
        }

        return $this->place_via_gateway($chosen);
    }

    /**
     * Collect the order total via a card/bank/ATM gateway deposit, then
     * auto-complete the checkout after the deposit is confirmed.
     */
    private function place_via_gateway($method_code) {
        $quote = $this->shopcheckoutservice->quote($this->current_user->id, $this->input->post(null, true));
        if (empty($quote['ok'])) {
            $this->session->set_flashdata('error', $quote['error']);
            return redirect('checkout');
        }
        $view = $quote['view'];

        $method = $this->valid_payable_method($method_code);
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

        $intent = array(
            'user_id' => (int)$this->current_user->id,
            'cart_id' => (int)$view['cart']->id,
            'total_base' => $total_base,
            'post' => $this->input->post(null, true),
            'created_at' => time(),
        );

        try {
            $res = $this->paymentservice->deposit($this->current_user, array(
                'payment_method' => $method->code,
                'amount' => $pay_amount,
                'currency' => $pay_currency,
                'idempotency_key' => 'shopchk:' . substr(hash('sha256', (string)($intent['post']['idempotency_key'] ?? bin2hex(random_bytes(8)))), 0, 40),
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
        $this->session->set_userdata('pending_shop_checkout', $intent);

        if (!empty($res['duplicate'])) {
            $this->session->set_flashdata('success',
                'This payment is already open — continue below. Once it is confirmed, your order will be placed automatically.');
            redirect('dashboard/wallet/deposits/' . $tx->public_id);
            return;
        }

        if (!empty($res['redirect_url'])) {
            return redirect($res['redirect_url']);
        }

        $this->session->set_flashdata('success',
            'Payment ready below. Once it is confirmed, your order will be placed automatically.');
        redirect('dashboard/wallet/deposits/' . $tx->public_id);
    }

    private function valid_payable_method($code) {
        if (!is_string($code) || $code === '') return null;
        try {
            $methods = $this->paymentservice->payable_methods();
        } catch (Throwable $e) {
            return null;
        }
        foreach ($methods as $m) {
            if ((string)$m->code === $code) return $m;
        }
        return null;
    }

    private function finish_checkout($res) {
        $this->session->set_flashdata('success',
            count($res['orders']) === 1 ? 'Order placed successfully.' : count($res['orders']) . ' orders placed successfully.');
        if (count($res['orders']) === 1) {
            return redirect('dashboard/marketplace/orders/' . $res['orders'][0]->public_id);
        }
        redirect('dashboard/marketplace/orders');
    }

    private function render($title, $view, array $data) {
        $this->load->view('layouts/main', array(
            'content_view' => $view,
            'data' => array_merge(array('title' => $title), $data),
        ));
    }
}
