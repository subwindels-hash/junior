<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Dashboard/Referrals — the customer affiliate dashboard (Session 14).
 *
 * Read-only: the link/code, live signup and commission stats, the referred-user
 * list and the commission ledger. All money and commission mutations live in
 * AffiliateService; this controller never writes.
 */
class Referrals extends Auth_Controller {

    const PER_PAGE = 20;

    public function __construct() {
        parent::__construct();
        $this->load->library(array('AffiliateService'));
        $this->load->model(array('Referral_model', 'Referral_commission_model'));
    }

    public function index() {
        $stats = $this->affiliateservice->stats($this->current_user, self::PER_PAGE);

        $this->load->library(array('PayoutService', 'EarningsService'));
        $user = $this->current_user;
        $payouts_enabled = $this->earningsservice->payouts_enabled();
        $accounts = $payouts_enabled ? $this->payoutservice->payout_accounts($user->id) : null;
        $payout_account = null;
        if ($accounts && !empty($accounts['account'])) {
            $a = $accounts['account'];
            $payout_account = (object)array(
                'bank_name' => $a['bank_name'],
                'account_last4' => $a['last4'],
                'verified_name' => $a['verified_name'],
            );
        }
        $can_verify_bank = $accounts && !empty($accounts['available']);
        $banks = null;
        if ($can_verify_bank && (!$payout_account || $this->input->get('change_bank') === '1')) {
            try {
                $this->load->library('PrestmitPayoutService');
                $banks = $this->prestmitpayoutservice->banks();
            } catch (Throwable $e) {
                $banks = array('ok' => false, 'error' => 'The bank list is unavailable right now.');
            }
        }

        $this->load->view('layouts/app', array(
            'title'        => 'Referrals',
            'nav_active'   => 'dashboard/referrals',
            'content_view' => 'dashboard/referrals/index',
            'current_user' => $this->current_user,
            'permissions'  => $this->auth->permissions(),
            'stats'        => $stats,
            'code'         => $stats['code'],
            'link'         => $stats['link'],
            'payout_account'  => $payout_account,
            'can_verify_bank' => $can_verify_bank,
            'banks'           => $banks,
            'payouts_enabled' => $payouts_enabled,
            // Typed account saved on Payout account (migration 052): shown so an
            // affiliate can see, at a glance, where a commission withdrawal goes.
            'saved_bank_details' => $this->payoutservice->bank_details_public($user->id),
        ));
    }

    /** Paginated commission ledger. */
    public function commissions() {
        $page   = max(1, (int)$this->input->get('page'));
        $status = strtoupper((string)$this->input->get('status', true));
        $status = in_array($status, array('PENDING','PAID','REVERSED','REJECTED'), true) ? $status : null;
        $limit  = self::PER_PAGE;

        $rows  = $this->Referral_commission_model->for_referrer(
            $this->current_user->id, $limit, ($page - 1) * $limit, $status
        );
        $total = $this->Referral_commission_model->count_for_referrer($this->current_user->id, $status);

        $this->load->view('layouts/app', array(
            'title'        => 'Referral commissions',
            'nav_active'   => 'dashboard/referrals',
            'content_view' => 'dashboard/referrals/commissions',
            'current_user' => $this->current_user,
            'permissions'  => $this->auth->permissions(),
            'commissions'  => $rows,
            'status'       => $status,
            'page'         => $page,
            'total'        => $total,
            'total_pages'  => max(1, (int)ceil($total / $limit)),
        ));
    }
}
