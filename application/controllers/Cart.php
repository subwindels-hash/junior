<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Cart — /cart. Requires an account, same as every other purchase path in
 * this panel (a wallet, and therefore a cart, only exists for a signed-in
 * customer).
 */
class Cart extends Auth_Controller {

    public function __construct() {
        parent::__construct();
        if (!marvy_feature_enabled('marketplace', true)) show_404();
        $this->load->library('CartService');
        $this->load->model('Coupon_model');
    }

    /** GET /cart */
    public function index() {
        $view = $this->cartservice->view($this->current_user->id);
        $view['available_coupons'] = $this->Coupon_model->public_valid(10);
        $this->render('Your cart', 'public/shop/cart', $view);
    }

    /** POST /cart/add */
    public function add() {
        $this->post_only();
        $res = $this->cartservice->add(
            $this->current_user->id,
            $this->input->post('listing', true),
            $this->input->post('quantity', true)
        );
        $this->finish($res, 'Added to your cart.');
        $redirect_to = $this->input->post('redirect_to', true) ?: 'cart';
        // Never redirect to an arbitrary browser-supplied URL.
        if (!in_array($redirect_to, array('cart', 'shop', 'checkout'), true)) $redirect_to = 'cart';
        // Buy-now redirects straight to checkout, which fires InitiateCheckout;
        // only emit AddToCart for the "stay on cart" path.
        if (!empty($res['ok']) && !empty($res['listing']) && $redirect_to !== 'checkout') {
            $l = $res['listing'];
            $qty = max(1, min(99, (int)$this->input->post('quantity')));
            $unit = ($l->promo_price !== null && (float)$l->promo_price > 0 && bccomp((string)$l->promo_price, (string)$l->price, 8) < 0)
                ? (float)$l->promo_price : (float)$l->price;
            $this->session->set_flashdata('pixel_event', json_encode(array(
                'event' => 'AddToCart',
                'params' => array(
                    'content_ids' => array((string)$l->public_id),
                    'content_type' => 'product',
                    'content_name' => (string)$l->title,
                    'currency' => strtoupper((string)($l->currency ?? (function_exists('marvy_base_currency') ? marvy_base_currency() : 'NGN'))),
                    'value' => round($unit * $qty, 2),
                ),
            )));
        }
        redirect($redirect_to);
    }

    /** POST /cart/update */
    public function update() {
        $this->post_only();
        $res = $this->cartservice->set_quantity(
            $this->current_user->id,
            $this->input->post('listing', true),
            $this->input->post('quantity', true)
        );
        $this->finish($res, 'Cart updated.');
        redirect('cart');
    }

    /** POST /cart/remove */
    public function remove() {
        $this->post_only();
        $res = $this->cartservice->remove($this->current_user->id, $this->input->post('listing', true));
        $this->finish($res, 'Removed from your cart.');
        redirect('cart');
    }

    /** POST /cart/coupon */
    public function coupon() {
        $this->post_only();
        $action = $this->input->post('action', true);
        $res = $action === 'remove'
            ? $this->cartservice->remove_coupon($this->current_user->id)
            : $this->cartservice->apply_coupon($this->current_user->id, $this->input->post('code', true));
        $this->finish($res, $action === 'remove' ? 'Coupon removed.' : 'Coupon applied.');
        redirect('cart');
    }

    /* ------------------------------ helpers ----------------------------- */

    private function post_only() {
        if ($this->input->method(true) !== 'POST') show_404();
    }

    private function finish($res, $success) {
        $this->session->set_flashdata(empty($res['ok']) ? 'error' : 'success',
            empty($res['ok']) ? $res['error'] : $success);
    }

    private function render($title, $view, array $data) {
        $this->load->view('layouts/main', array(
            'content_view' => $view,
            'data' => array_merge(array('title' => $title), $data),
        ));
    }
}
