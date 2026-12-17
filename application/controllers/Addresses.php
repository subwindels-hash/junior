<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Authenticated address book; identifiers are always resolved for this user. */
class Addresses extends Auth_Controller {
    public function __construct() {
        parent::__construct();
        $this->load->model('Shipping_address_model');
        $this->load->library('ShippingAddressService');
    }
    public function index() {
        $page = max(1, (int)$this->input->get('page'));
        $limit = 50;
        $this->render_address('Saved shipping addresses', 'public/shop/addresses', array(
            'addresses'=>$this->Shipping_address_model->for_user($this->current_user->id, $limit, ($page - 1) * $limit),
            'page'=>$page, 'total'=>$this->Shipping_address_model->count_saved_for_user($this->current_user->id), 'per_page'=>$limit));
    }
    public function add() {
        $this->render_address('Add shipping address', 'public/shop/address_form', array('address'=>null));
    }
    public function edit($public_id) {
        $address = $this->Shipping_address_model->find_public_for_user($public_id, $this->current_user->id);
        if (!$address) show_404();
        $this->render_address('Edit shipping address', 'public/shop/address_form', array('address'=>$address));
    }
    public function save($public_id = null) {
        $this->post_only();
        $input = $this->input->post(null, true);
        $result = $this->shippingaddressservice->save($this->current_user->id, is_array($input) ? $input : array(), $public_id);
        $this->finish($result, 'Address saved. Existing orders retain their recorded destination.');
    }
    public function remove($public_id) {
        $this->post_only();
        $this->finish($this->shippingaddressservice->remove($this->current_user->id, $public_id), 'Address removed from your address book.');
    }
    public function make_default($public_id) {
        $this->post_only();
        $this->finish($this->shippingaddressservice->make_default($this->current_user->id, $public_id), 'Default address updated.');
    }
    private function finish($result, $success) {
        $this->session->set_flashdata(empty($result['ok']) ? 'error' : 'success', empty($result['ok']) ? $result['error'] : $success);
        redirect('dashboard/addresses');
    }
    private function post_only() { if ($this->input->method(true) !== 'POST') show_404(); }
    private function render_address($title, $view, array $data) {
        $this->load->view('layouts/main', array('content_view'=>$view, 'data'=>array_merge(array('title'=>$title), $data)));
    }
}
