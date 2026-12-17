<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Giftcard_sales extends Auth_Controller {
    public function __construct() {
        parent::__construct();
        $this->load->library(array('GiftcardSellService', 'PrestmitPayoutService'));
        $this->load->model(array('Giftcard_sale_model', 'Prestmit_payout_model'));
        $this->output->set_header('Cache-Control: no-store, private');
    }
    public function index() {
        $catalogue = $this->giftcardsellservice->catalogue();
        $page = max(1, (int)$this->input->get('page'));
        $quote = $this->input->get('quote', true);
        $quote_row = $quote ? $this->Giftcard_sale_model->public_row($quote, $this->current_user->id) : null;
        $sales = $this->Giftcard_sale_model->listing($this->current_user->id, $page);
        $bank_payouts = $this->prestmitpayoutservice->customer_enabled();
        $account = $bank_payouts ? $this->prestmitpayoutservice->active_account($this->current_user->id) : null;
        // The bank list is a provider call: only load it when the form is shown.
        $banks = $bank_payouts && (!$account || $this->input->get('change_bank') === '1')
            ? $this->prestmitpayoutservice->banks() : null;
        $this->load->view('layouts/app', array(
            'title' => 'Sell gift cards', 'nav_active' => 'dashboard/giftcards',
            'content_view' => 'dashboard/giftcards/sell', 'current_user' => $this->current_user,
            'permissions' => $this->auth->permissions(), 'catalogue' => $catalogue,
            'sales' => $sales,
            'payouts' => $this->Prestmit_payout_model->for_sales(array_map(function ($row) { return $row->id; }, $sales)),
            'bank_payouts' => $bank_payouts, 'payout_account' => $account, 'banks' => $banks,
            'total' => $this->Giftcard_sale_model->count_listing($this->current_user->id), 'page' => $page,
            'quote' => $quote_row,
            // The account CAPTURED for this quote — what the payout will
            // actually use — not whichever account is active today.
            'quote_account' => $quote_row && !empty($quote_row->payout_bank_account_id)
                ? $this->Payout_bank_account_model->find((int)$quote_row->payout_bank_account_id) : null,
        ));
    }
    public function quote() {
        $this->post_only();
        // One settlement path: the service captures the payout account at
        // quote time. There is no wallet/bank choice any more.
        $res = $this->giftcardsellservice->quote($this->current_user, array(
            'giftcard_id' => $this->input->post('giftcard_id', true),
            'amount' => $this->input->post('amount', true)));
        if (empty($res['ok'])) {
            $this->session->set_flashdata('error', $res['error']);
            return redirect('dashboard/giftcards/sell');
        }
        redirect('dashboard/giftcards/sell?quote='.rawurlencode($res['sale']->public_id));
    }
    public function submit($public_id) {
        $this->post_only();
        if (!$this->Giftcard_sale_model->public_row($public_id, $this->current_user->id)) show_404();
        // Do not HTML-filter a bearer code: mutate neither its characters nor its value.
        $sale = $this->Giftcard_sale_model->public_row($public_id, $this->current_user->id);
        $res = $sale->card_form === 'Physical'
            ? $this->giftcardsellservice->submit_images($this->current_user, $public_id,
                $_FILES['images'] ?? null, $this->input->post('accepted', true))
            : $this->giftcardsellservice->submit($this->current_user, $public_id,
                $this->input->post('code', false), $this->input->post('accepted', true));
        $this->session->set_flashdata(!empty($res['ok']) ? 'success' : 'error', !empty($res['ok'])
            ? 'Sale submitted for review. Nothing is paid until the provider confirms completion.' : $res['error']);
        redirect('dashboard/giftcards/sell');
    }
    /** Save and verify the customer's own payout account (always the signed-in user). */
    public function bank() {
        $this->post_only();
        $res = $this->prestmitpayoutservice->save_account($this->current_user,
            $this->input->post('bank_id', true), $this->input->post('account_number', true));
        $this->session->set_flashdata(!empty($res['ok']) ? 'success' : 'error', !empty($res['ok'])
            ? 'Payout account verified as '.$res['account']->verified_name.'. Check the name matches your account.' : $res['error']);
        redirect('dashboard/giftcards/sell');
    }
    private function post_only() { if ($this->input->method(true) !== 'POST') show_404(); }
}
