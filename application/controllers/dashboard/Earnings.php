<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Earnings — the customer's earnings wallet and payout requests.
 *
 * Separate from dashboard/Wallet on purpose. The wallet holds money the
 * customer paid in to spend here; earnings are money the platform owes them.
 * They have different rules (one is non-withdrawable, one is payable) and
 * showing them as one balance would misrepresent both.
 */
class Earnings extends Auth_Controller {

    public function __construct() {
        parent::__construct();
        $this->load->library(array('EarningsService', 'PayoutService', 'ReferralService'));
        $this->load->model(array('Earning_model', 'Payout_request_model'));
    }

    /** GET /dashboard/earnings */
    public function index() {
        $user = $this->current_user;
        $payouts_enabled = $this->earningsservice->payouts_enabled();

        // Bank payouts go to a bank-verified account when verification is
        // available (shared with gift-card bank payouts). Never pass the full
        // account number to the view.
        $accounts = $payouts_enabled ? $this->payoutservice->payout_accounts($user->id) : null;
        $account = null;
        if ($accounts && $accounts['account']) {
            $a = $accounts['account'];
            $account = (object)array('bank_name' => $a['bank_name'], 'account_last4' => $a['last4'],
                'verified_name' => $a['verified_name']);
        }
        $can_verify = $accounts && $accounts['available'];
        $banks = null;
        if ($can_verify && (!$account || $this->input->get('change_bank') === '1')) {
            $banks = $this->prestmitpayoutservice->banks();
        }

        $this->render('Earnings', 'dashboard/earnings/index', array(
            'balance'         => $this->earningsservice->balance($user->id),
            'by_source'       => $this->earningsservice->by_source($user->id),
            'recent'          => $this->earningsservice->history($user->id, 10),
            'payouts'         => $this->Payout_request_model->for_user($user->id, 5),
            'referral'        => $this->referralservice->dashboard_for($user),
            'min_payout'      => $this->earningsservice->min_payout(),
            'payouts_enabled' => $payouts_enabled,
            'payout_account'  => $account,
            'can_verify_bank' => $can_verify,
            'banks'           => $banks,
            // The account the customer typed on the Payout account page. It is
            // what a withdrawal falls back to when no bank-verified rail exists.
            'saved_bank_details' => $this->payoutservice->bank_details_public($user->id),
        ));
    }

    /** GET /dashboard/earnings/history */
    public function history() {
        $user  = $this->current_user;
        $page  = max(1, (int)$this->input->get('page'));
        $limit = 25;

        $this->render('Earnings history', 'dashboard/earnings/history', array(
            'entries' => $this->earningsservice->history($user->id, $limit, ($page - 1) * $limit),
            'total'   => $this->Earning_model->count_for_user($user->id),
            'page'    => $page,
            'limit'   => $limit,
        ));
    }

    /** POST /dashboard/earnings/withdraw */
    public function withdraw() {
        if ($this->input->method(true) !== 'POST') show_404();

        $res = $this->payoutservice->request($this->current_user, array(
            'amount'           => $this->input->post('amount'),
            'method'           => $this->input->post('method', true),
            'bank_name'        => $this->input->post('bank_name', true),
            'account_number'   => $this->input->post('account_number', true),
            'account_name'     => $this->input->post('account_name', true),
            // Older form posts.
            'destination'      => $this->input->post('destination', true),
            'destination_name' => $this->input->post('destination_name', true),
        ));

        if (empty($res['ok'])) {
            $this->session->set_flashdata('error', $res['error']);
        } elseif (!empty($res['converted'])) {
            $this->session->set_flashdata('success', 'Your earnings were added to your wallet balance.');
        } else {
            $this->session->set_flashdata('success',
                'Payout requested. The amount is held while staff review it.');
        }
        redirect('dashboard/earnings');
    }

    /**
     * POST /dashboard/earnings/bank — add or change the bank-verified payout
     * account. The same account receives gift-card/affiliate bank payouts.
     */
    public function bank() {
        if ($this->input->method(true) !== 'POST') show_404();
        $accounts = $this->payoutservice->payout_accounts($this->current_user->id);
        $return_to = $this->safe_return_to($this->input->post('return_to', true), 'dashboard/earnings#withdraw');
        if (!$accounts || !$accounts['available']) {
            $this->session->set_flashdata('error', 'Bank account verification is not available right now.');
            redirect($return_to);
        }
        $res = $this->prestmitpayoutservice->save_account($this->current_user,
            $this->input->post('bank_id', true), $this->input->post('account_number', true));
        $this->session->set_flashdata(empty($res['ok']) ? 'error' : 'success', !empty($res['ok'])
            ? 'Payout account verified as '.$res['account']->verified_name.'. Check the name matches your account.' : $res['error']);
        redirect($return_to);
    }

    private function safe_return_to($value, $default) {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') return $default;
        // Allow only same-site relative dashboard paths (no scheme/host).
        if (preg_match('#^dashboard/[a-z0-9/_-]*(\#[a-z0-9_-]+)?$#i', $value)) return $value;
        return $default;
    }

    /** POST /dashboard/earnings/payouts/:id/cancel */
    public function cancel_payout($public_id = null) {
        if ($this->input->method(true) !== 'POST') show_404();

        $payout = $this->Payout_request_model->find_public_for_user($public_id, $this->current_user->id);
        if (!$payout) show_404();

        $res = $this->payoutservice->cancel($payout, $this->current_user);
        $this->session->set_flashdata(empty($res['ok']) ? 'error' : 'success',
            empty($res['ok']) ? $res['error'] : 'Payout request cancelled and your earnings released.');
        redirect('dashboard/earnings');
    }

    /** Shared shell render, matching the other dashboard controllers. */
    private function render($title, $view, array $data) {
        $this->load->view('layouts/app', array_merge(array(
            'title'        => $title,
            'nav_active'   => 'dashboard/earnings',
            'content_view' => $view,
            'current_user' => $this->current_user,
            'permissions'  => $this->auth->permissions(),
        ), $data));
    }
}
