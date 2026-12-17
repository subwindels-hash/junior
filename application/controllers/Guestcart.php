<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Session-backed guest cart; no payments or account-cart IDs are accepted. */
class Guestcart extends Public_Controller {
    public function __construct() {
        parent::__construct();
        if (!marvy_feature_enabled('marketplace', true)) show_404();
        $this->load->library('CartService');
    }
    public function index() {
        if ($this->current_user() && !$this->cartservice->guest_items()) return redirect('cart');
        $view = $this->cartservice->guest_view();
        $view['guest_cart'] = true;
        $this->render_public('public/shop/cart', array_merge($view, array('title' => 'Your cart', 'current_user' => null)));
    }
    public function add() { return $this->change(true); }
    public function update() { return $this->change(false); }
    public function remove() {
        if ($this->input->method(true) !== 'POST') show_404();
        $res = $this->cartservice->guest_change($this->input->post('listing', true), 0);
        $this->session->set_flashdata(empty($res['ok']) ? 'error' : 'success', empty($res['ok']) ? $res['error'] : 'Removed from your cart.');
        return redirect('guest-cart');
    }
    private function change($increment) {
        if ($this->input->method(true) !== 'POST') show_404();
        $res = $this->cartservice->guest_change($this->input->post('listing', true), $this->input->post('quantity', true), $increment);
        $this->session->set_flashdata(empty($res['ok']) ? 'error' : 'success', empty($res['ok']) ? $res['error'] : ($increment ? 'Added to your cart.' : 'Cart updated.'));
        $dest = $this->input->post('redirect_to', true);
        if (!in_array($dest, array('shop', 'checkout'), true)) $dest = 'guest-cart';
        return redirect($dest);
    }
}
