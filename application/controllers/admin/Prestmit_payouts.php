<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Treasury transfers: move the business's Prestmit partner balance (its fees
 * and margin) to one of its own bank accounts registered on Prestmit.
 * Viewing needs providers.view + providers.manage; moving money also needs
 * payouts.review and the Prestmit PIN/2FA typed for each transfer.
 */
class Prestmit_payouts extends Admin_Controller {
    public function __construct() {
        parent::__construct();
        $this->require_perm('providers.view');
        $this->require_perm('providers.manage');
        $this->load->library('PrestmitPayoutService');
        $this->load->model('Prestmit_payout_model');
        $this->output->set_header('Cache-Control: no-store, private')
            ->set_header('Referrer-Policy: no-referrer')->set_header('X-Robots-Tag: noindex, nofollow');
    }
    public function index($provider_public_id) {
        if ($this->input->method(true) !== 'GET') show_404();
        $provider = $this->prestmitpayoutservice->treasury_provider($provider_public_id);
        if (!$provider) show_404();
        $page = max(1, (int)$this->input->get('page'));
        $can_send = $this->auth->can('payouts.review');
        $ready = $this->prestmitpayoutservice->schema_ready();
        $this->load->view('layouts/app', array('title' => 'Prestmit treasury transfers',
            'nav_active' => 'admin/providers', 'content_view' => 'admin/providers/prestmit_payouts',
            'current_user' => $this->current_user, 'permissions' => $this->auth->permissions(),
            'provider' => array('public_id' => $provider->public_id, 'name' => $provider->name, 'status' => $provider->status,
                'environment' => rtrim($provider->api_url, '/') === PrestmitAdapter::LIVE_URL ? 'Live' : 'Sandbox'),
            'enabled' => $this->prestmitpayoutservice->treasury_enabled(), 'can_send' => $can_send, 'schema_ready' => $ready,
            'form' => $can_send ? $this->prestmitpayoutservice->treasury_form($provider, $this->current_user->id) : array('ok' => false, 'error' => null),
            'payouts' => $ready ? $this->Prestmit_payout_model->listing('TREASURY', $page, $provider->id) : array(),
            'total' => $ready ? $this->Prestmit_payout_model->count_listing('TREASURY', $provider->id) : 0, 'page' => $page));
    }
    public function create($provider_public_id) {
        $this->post_with('payouts.review');
        $res = $this->prestmitpayoutservice->create_treasury($provider_public_id, $this->current_user->id, array(
            'bank_account_id' => $this->input->post('bank_account_id', true), 'amount' => $this->input->post('amount', true),
            'pin' => $this->input->post('pin', false), 'two_fa' => $this->input->post('two_fa', false),
            'confirm' => $this->input->post('confirm', true)));
        $this->result($provider_public_id, $res, 'Transfer sent to Prestmit. Its status updates automatically.');
    }
    public function check($provider_public_id, $payout_public_id) {
        $this->post_with('providers.manage');
        $payout = $this->payout($provider_public_id, $payout_public_id);
        $this->result($provider_public_id, $this->prestmitpayoutservice->reconcile($payout->id, $this->current_user->id), 'Prestmit status checked.');
    }
    public function release($provider_public_id, $payout_public_id) {
        $this->post_with('payouts.review');
        $payout = $this->payout($provider_public_id, $payout_public_id);
        $this->result($provider_public_id, $this->prestmitpayoutservice->release($payout->id, $this->current_user->id,
            $this->input->post('confirm', true)), 'Uncertain transfer marked FAILED (not sent).');
    }
    private function post_with($permission) {
        if ($this->input->method(true) !== 'POST') show_404();
        $this->require_perm($permission);
        if (!$this->prestmitpayoutservice->schema_ready()) {
            $this->session->set_flashdata('error', 'Bank payouts need the database upgrade (migration 047). Run php index.php migrate latest, or import database/upgrade-047-prestmit-payouts.sql in phpMyAdmin after a backup.');
            redirect('admin/providers');
        }
    }
    private function payout($provider_public_id, $payout_public_id) {
        $provider = $this->prestmitpayoutservice->treasury_provider($provider_public_id);
        $payout = $this->Prestmit_payout_model->by_public_id($payout_public_id, 'TREASURY');
        if (!$provider || !$payout || (int)$payout->provider_id !== (int)$provider->id) show_404();
        return $payout;
    }
    private function result($provider_public_id, $res, $success) {
        $this->session->set_flashdata(!empty($res['ok']) ? 'success' : 'error', !empty($res['ok'])
            ? (!empty($res['uncertain']) ? 'Prestmit did not give a clear answer. The transfer stays SENDING: do NOT send it again until it is reconciled.' : $success)
            : $res['error']);
        redirect('admin/providers/'.rawurlencode((string)$provider_public_id).'/payouts');
    }
}
