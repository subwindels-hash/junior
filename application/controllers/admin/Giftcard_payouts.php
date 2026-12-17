<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Staff queue for gift-card sale proceeds owed by bank transfer.
 * Sending moves real money: it needs giftcards.refund AND payouts.review, and
 * the Prestmit account PIN/2FA typed for every transfer (never stored).
 */
class Giftcard_payouts extends Admin_Controller {
    public function __construct() {
        parent::__construct();
        $this->require_perm('giftcards.view');
        $this->load->library('PrestmitPayoutService');
        $this->load->model('Prestmit_payout_model');
        $this->output->set_header('Cache-Control: no-store, private')->set_header('Referrer-Policy: no-referrer');
    }
    public function index() {
        if ($this->input->method(true) !== 'GET') show_404();
        $page = max(1, (int)$this->input->get('page'));
        $this->load->view('layouts/app', array(
            'title' => 'Gift-card bank payouts', 'nav_active' => 'admin/giftcards',
            'content_view' => 'admin/giftcards/payouts', 'current_user' => $this->current_user,
            'permissions' => $this->auth->permissions(), 'page' => $page,
            'listing' => $this->prestmitpayoutservice->customer_listing($page),
            'sending_enabled' => $this->prestmitpayoutservice->customer_enabled(),
            'schema_ready' => $this->prestmitpayoutservice->schema_ready(),
        ));
    }
    public function send($public_id) {
        $payout = $this->guard($public_id, array('giftcards.refund', 'payouts.review'));
        // PIN/2FA are read raw (no XSS filter mutation) and passed straight through.
        $this->result($this->prestmitpayoutservice->send($payout->id, $this->current_user->id,
            $this->input->post('pin', false), $this->input->post('two_fa', false), $this->input->post('confirm', true)),
            'Payout sent to Prestmit. Its status updates automatically; an uncertain response stays SENDING until reconciled.');
    }
    public function check($public_id) {
        $payout = $this->guard($public_id, array('giftcards.refund'));
        $this->result($this->prestmitpayoutservice->reconcile($payout->id, $this->current_user->id), 'Prestmit status checked.');
    }
    public function manual($public_id) {
        $payout = $this->guard($public_id, array('giftcards.refund', 'payouts.review'));
        $this->result($this->prestmitpayoutservice->mark_manual($payout->id, $this->current_user->id,
            $this->input->post('reference', true)), 'Payout recorded as paid manually.');
    }
    /** Release a HELD payout to one named verified account of the same customer. */
    public function release_hold($public_id) {
        $payout = $this->guard($public_id, array('giftcards.refund', 'payouts.review'));
        $this->result($this->prestmitpayoutservice->resolve_hold($payout->id, $this->current_user->id,
            array('bank_account_id' => $this->input->post('bank_account_id', true))),
            'Hold released — the payout is queued for bank transfer.');
    }
    public function requeue($public_id) {
        $payout = $this->guard($public_id, array('giftcards.refund', 'payouts.review'));
        $this->result($this->prestmitpayoutservice->requeue($payout->id, $this->current_user->id), 'Payout queued again.');
    }
    public function release($public_id) {
        $payout = $this->guard($public_id, array('giftcards.refund', 'payouts.review'));
        $this->result($this->prestmitpayoutservice->release($payout->id, $this->current_user->id,
            $this->input->post('confirm', true)), 'Uncertain payout released.');
    }
    private function guard($public_id, array $permissions) {
        if ($this->input->method(true) !== 'POST') show_404();
        foreach ($permissions as $permission) $this->require_perm($permission);
        if (!$this->prestmitpayoutservice->schema_ready()) {
            $this->session->set_flashdata('error', 'Bank payouts need the database upgrade (migration 047). Run php index.php migrate latest, or import database/upgrade-047-prestmit-payouts.sql in phpMyAdmin after a backup.');
            redirect('admin/giftcards/payouts');
        }
        $payout = $this->Prestmit_payout_model->by_public_id($public_id, 'CUSTOMER');
        if (!$payout) show_404();
        return $payout;
    }
    private function result($res, $success) {
        $this->session->set_flashdata(!empty($res['ok']) ? 'success' : 'error', !empty($res['ok'])
            ? (!empty($res['uncertain']) ? 'Prestmit did not give a clear answer. The payout stays SENDING: do NOT pay it again until it is reconciled.' : $success)
            : $res['error']);
        redirect('admin/giftcards/payouts');
    }
}
