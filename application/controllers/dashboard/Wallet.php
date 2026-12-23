<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Dashboard/Wallet — deposit initialization, transaction and deposit history.
 * Gateway checkout + webhooks are handled by PaymentService (Session 11).
 */
class Wallet extends Auth_Controller {

    const PER_PAGE = 25;

    public function __construct() {
        parent::__construct();
        $this->load->model(array('Wallet_model','Wallet_transaction_model','Payment_transaction_model'));
        $this->load->library(array('PaymentService','form_validation'));
    }

    public function transactions() {
        $wallet = $this->Wallet_model->for_user($this->current_user->id);
        $page = max(1, (int)$this->input->get('page'));
        $limit = self::PER_PAGE;
        $txns = $this->Wallet_transaction_model->for_wallet($wallet->id, $limit, ($page-1)*$limit);
        $total = (int)$this->db->where('wallet_id', $wallet->id)->count_all_results('wallet_transactions');

        $this->load->view('layouts/app', array(
            'title' => 'Transactions',
            'nav_active' => 'dashboard/transactions',
            'content_view' => 'dashboard/wallet/transactions',
            'current_user' => $this->current_user,
            'permissions' => $this->auth->permissions(),
            'wallet' => $wallet,
            'transactions' => $txns,
            'page' => $page,
            'total_pages' => max(1, (int)ceil($total / $limit)),
        ));
    }

    /**
     * GET — the send-money form. Amounts are denominated in the panel base
     * currency, like every other charge in the panel; WalletTransferService
     * converts per wallet at the ledger.
     */
    public function transfer() {
        $wallet = $this->Wallet_model->for_user($this->current_user->id);
        $this->load->view('layouts/app', array(
            'title' => 'Send money',
            'nav_active' => 'dashboard/transfer',
            'content_view' => 'dashboard/wallet/transfer',
            'current_user' => $this->current_user,
            'permissions' => $this->auth->permissions(),
            'wallet' => $wallet,
            'base_currency' => marvy_base_currency(),
        ));
    }

    /**
     * POST — send a wallet transfer. The money path is
     * WalletTransferService → LedgerService::transfer (one atomic paired
     * movement); this controller only shapes input and redirects, exactly
     * like the VTU purchase actions.
     */
    public function send_transfer() {
        if ($this->input->method(true) !== 'POST') show_404();
        $this->load->library('WalletTransferService');
        $res = $this->wallettransferservice->transfer($this->current_user, array(
            'recipient'       => $this->input->post('recipient', true),
            'amount'          => $this->input->post('amount', true),
            // Narration is free text and is escaped on every receipt that
            // shows it; the service trims and length-checks it.
            'narration'       => $this->input->post('narration'),
            'idempotency_key' => $this->transfer_key(),
            'source'          => 'WEB',
        ));
        if (empty($res['ok'])) {
            $this->session->set_flashdata('error', $res['error']);
            redirect('dashboard/wallet/transfer');
            return;
        }
        $this->session->set_flashdata('success', 'Transfer sent to '
            .htmlspecialchars((string)$res['recipient_username']).'.');
        redirect('dashboard/wallet/transfer/receipt/'.$res['transaction']->public_id);
    }

    /**
     * POST (AJAX) — resolve a recipient username, email or phone to the
     * account name, so the sender confirms against a person, not a string.
     * Returns the username and display name only, never contact details.
     */
    public function lookup_recipient() {
        if ($this->input->method(true) !== 'POST') show_404();
        $this->load->library('WalletTransferService');
        $res = $this->wallettransferservice->find_recipient(
            $this->input->post('recipient', true), $this->current_user->id);
        $this->output
             ->set_content_type('application/json')
             ->set_output(json_encode($res));
    }

    /** GET — one sent transfer's receipt (the sender's own record). */
    public function transfer_receipt($public_id) {
        $this->load->model('Service_transaction_model');
        $tx = $this->Service_transaction_model->find_public_for_user(
            $public_id, $this->current_user->id);
        if (!$tx || ($tx->service_domain ?? '') !== 'WALLET' || ($tx->service_type ?? '') !== 'TRANSFER') {
            show_404();
        }
        $meta = json_decode((string)($tx->metadata ?? ''), true);
        $this->load->view('layouts/app', array(
            'title' => 'Transfer receipt',
            'nav_active' => 'dashboard/transfer',
            'content_view' => 'dashboard/wallet/transfer_receipt',
            'current_user' => $this->current_user,
            'permissions' => $this->auth->permissions(),
            'tx' => $tx,
            'meta' => is_array($meta) ? $meta : array(),
        ));
    }

    /** The double-send key for one attempt, or null when none was supplied. */
    private function transfer_key() {
        $token = trim((string)$this->input->post('form_token', true));
        if ($token === '') return null;
        return 'wallet-transfer:'.$this->current_user->id.':'.substr(sha1($token), 0, 32);
    }

    public function add_funds() {
        $wallet = $this->Wallet_model->for_user($this->current_user->id);
        // Only methods whose gateway is actually configured: an active row with
        // no API credentials would take the customer all the way to "Pay" and
        // then fail at the last step.
        $methods = $this->paymentservice->payable_methods();

        // Deposit bounds come from settings, not the view. They were hardcoded
        // as 5/10000 in the template, which silently contradicted the settings
        // table and made no sense at all once the base currency became naira.
        $this->load->model('Setting_model');

        // The currency the wallet itself holds is a one-time choice, offered
        // only while it is empty and has never moved money (Wallet_model's
        // rule, shared with the admin customer file). A wallet that already
        // holds a foreign currency keeps showing what it holds instead.
        $this->load->library('CurrencyService');
        $currency_choices = array();
        $can_choose_currency = false;
        try {
            $can_choose_currency = $this->Wallet_model->is_virgin($wallet);
            if ($can_choose_currency) $currency_choices = $this->currencyservice->active();
        } catch (Throwable $e) {
            log_message('error', 'wallet currency choice unavailable: '.$e->getMessage());
        }

        // The customer's standing virtual account (when bank transfers are a
        // payable method). Read from our own table only — no provider call on
        // a page render; creation happens on the virtual-account form.
        $va_available = false;
        $virtual_account = null;
        foreach ($methods as $m) {
            if (strtolower((string)$m->code) === 'fundsvera') { $va_available = true; break; }
        }
        if ($va_available) {
            try {
                $this->load->model('Fundsvera_virtual_account_model');
                $virtual_account = $this->Fundsvera_virtual_account_model->for_user($this->current_user->id);
            } catch (Throwable $e) {
                log_message('error', 'virtual account lookup failed: '.$e->getMessage());
            }
        }

        // The currency each method's provider is actually handed. Almost
        // always the pay currency; an NGN-only bank rail (Fundsvera) on a
        // non-NGN-default panel collects naira converted at today's rate, and
        // the method card must say so instead of promising a USD transfer.
        $method_collects = array();
        foreach ($methods as $m) {
            try {
                $method_collects[$m->code] = $this->paymentservice->collect_currency_for($m);
            } catch (Throwable $e) {
                log_message('error', 'collect currency lookup failed for '.$m->code.': '.$e->getMessage());
            }
        }

        $this->load->view('layouts/app', array(
            'title' => 'Add Funds',
            'nav_active' => 'dashboard/add-funds',
            'content_view' => 'dashboard/wallet/add_funds',
            'current_user' => $this->current_user,
            'permissions' => $this->auth->permissions(),
            'wallet' => $wallet,
            'methods' => $methods,
            'method_collects' => $method_collects,
            'can_choose_currency' => $can_choose_currency,
            'currency_choices' => $currency_choices,
            'va_available' => $va_available,
            'virtual_account' => $virtual_account,
            'min_deposit' => $this->Setting_model->get('min_deposit', '500.00000000'),
            'max_deposit' => $this->Setting_model->get('max_deposit', '5000000.00000000'),
            'base_currency' => marvy_base_currency(),
            // The currency this deposit is actually charged in (the default
            // display currency) and the rate it is quoted at. Both are read
            // once here so the form, the summary panel and the JavaScript that
            // recalculates the running total cannot disagree — the customer
            // pays at exactly the rate printed on the page.
            'pay_currency' => marvy_pay_currency(),
            'fx_rate'      => marvy_display_rate(marvy_pay_currency()),
        ));
    }

    /**
     * POST /dashboard/wallet/currency — the one-time choice of what the
     * wallet holds. Wallet_model enforces the only rule that matters: an
     * empty, never-used wallet may choose; anything with history may not,
     * because re-labelling a funded wallet re-denominates its whole ledger.
     */
    public function currency() {
        if ($this->input->method(true) !== 'POST') show_404();
        $res = $this->Wallet_model->choose_currency(
            $this->current_user->id,
            $this->input->post('currency', true),
            $this->current_user->id
        );
        if (empty($res['ok'])) {
            $this->session->set_flashdata('error', $res['error'] ?? 'Could not set the wallet currency.');
        } elseif (empty($res['unchanged'])) {
            $this->session->set_flashdata('success',
                'Your wallet now holds '.htmlspecialchars($this->input->post('currency', true)).'. '
                .'Purchases are still priced in '.marvy_base_currency()
                .' and charged at the current exchange rate.');
        }
        redirect('dashboard/add-funds');
    }

    /** POST /dashboard/wallet/deposit — initialise a payment. */
    public function deposit() {
        if ($this->input->method(true) !== 'POST') show_404();
        $this->form_validation->set_rules('payment_method','Payment method','required|trim');
        $this->form_validation->set_rules('amount','Amount','required|numeric|greater_than[0]');
        if (!$this->form_validation->run()) {
            $this->session->set_flashdata('error', validation_errors());
            redirect('dashboard/add-funds');
        }

        // One deposit per rendered form: the hidden form_token scopes the
        // idempotency key to this customer and this exact attempt, so a
        // double-click or a browser retry resolves to the SAME transaction
        // instead of opening a second checkout at the provider.
        $form_token = substr((string)$this->input->post('form_token', true), 0, 40);

        try {
            $res = $this->paymentservice->deposit($this->current_user, array(
                'payment_method'  => $this->input->post('payment_method', true),
                'amount'          => $this->input->post('amount'),
                // The amount field is labelled in — and the rate line quotes —
                // the default display currency, so that is what the gateway is
                // handed. PaymentService converts to the accounting currency
                // at the rate it pins on the deposit.
                'currency'        => marvy_pay_currency(),
                'idempotency_key' => $form_token !== '' ? 'form:'.$form_token : null,
            ));
        } catch (Throwable $e) {
            // A provider or storage failure during initiation must never
            // strand the customer on an error page: land back on the form
            // with a message they can act on.
            log_message('error', 'deposit initiation threw: '.$e->getMessage());
            $this->session->set_flashdata('error',
                'Could not start the payment right now — please try again. If it keeps failing, contact support.');
            redirect('dashboard/add-funds');
        }

        if (empty($res['ok'])) {
            $this->session->set_flashdata('error', $res['error'] ?? 'Could not initiate payment');
            redirect('dashboard/add-funds');
        }

        $tx = $res['transaction'];
        if (!empty($res['duplicate'])) {
            // The same form was submitted twice: take the customer to the
            // deposit that already exists (with its resume link) rather than
            // starting anything new.
            $this->session->set_flashdata('success',
                'This deposit is already open — continue from here.');
            redirect('dashboard/wallet/deposits/'.$tx->public_id);
        }
        if (!empty($res['redirect_url'])) {
            redirect($res['redirect_url']);
        }
        // No hosted checkout URL (manual instructions, or the provider
        // returned details without a checkout link): show the deposit page,
        // which renders the account details and any resume link.
        $this->session->set_flashdata('success',
            'Your deposit is ready below — pay by card or bank transfer. Your wallet will be '
            .'credited once the payment is confirmed.');
        redirect('dashboard/wallet/deposits/'.$tx->public_id);
    }

    /**
     * POST /dashboard/wallet/deposits/:public_id/card — pay an open Fundsvera
     * deposit by card through a configured hosted card gateway.
     *
     * Fundsvera's secured checkout only produces bank-transfer instructions;
     * this route re-uses the exact same deposit and asks Paystack /
     * Flutterwave / Razorpay / Stripe for a card checkout URL. A successful
     * card webhook credits the same deposit once, so the customer never has
     * two payments to reconcile.
     */
    public function card($public_id) {
        if ($this->input->method(true) !== 'POST') show_404();

        $tx = $this->Payment_transaction_model->find_public_for_user($public_id, $this->current_user->id);
        if (!$tx) show_404();

        $res = $this->paymentservice->card_checkout($tx, $this->current_user);
        if (empty($res['ok'])) {
            $this->session->set_flashdata('error', $res['error'] ?? 'Could not start the card payment.');
            redirect('dashboard/wallet/deposits/'.$public_id);
            return;
        }
        if (!empty($res['redirect_url'])) {
            redirect($res['redirect_url']);
        }
        $this->session->set_flashdata('success', 'Your card payment is ready below.');
        redirect('dashboard/wallet/deposits/'.$public_id);
    }

    /**
     * POST /dashboard/wallet/virtual-account — the customer's standing bank
     * account for wallet top-ups.
     *
     * Without an amount: create the account on first use (or return the
     * existing one) and land back on Add Funds, where it is shown. With an
     * amount: also open a declared virtual-account deposit, so the payment
     * has a quoted amount to be checked against when the bank reports it —
     * the webhook (never this page) is what credits the wallet.
     */
    public function virtual_account() {
        if ($this->input->method(true) !== 'POST') show_404();

        $amount = trim((string)$this->input->post('amount', true));

        try {
            if ($amount !== '' && is_numeric($amount)) {
                $res = $this->paymentservice->open_virtual_account_deposit($this->current_user, $amount);
            } else {
                $res = $this->paymentservice->virtual_account($this->current_user);
            }
        } catch (Throwable $e) {
            log_message('error', 'virtual account request threw: '.$e->getMessage());
            $this->session->set_flashdata('error',
                'Could not set up the bank account right now — please try again shortly.');
            redirect('dashboard/add-funds');
            return;
        }

        if (empty($res['ok'])) {
            $this->session->set_flashdata('error', $res['error'] ?? 'Could not set up the bank account.');
            redirect('dashboard/add-funds');
            return;
        }

        if (!empty($res['transaction'])) {
            $tx = $res['transaction'];
            $this->session->set_flashdata('success',
                'Deposit '.substr($tx->public_id, 0, 12).'… is open — transfer '
                .marvy_money($tx->amount, $tx->currency).' to your account below. Your wallet is '
                .'credited automatically once the bank confirms the payment.');
            redirect('dashboard/wallet/deposits/'.$tx->public_id);
            return;
        }

        $account = $res['account'];
        $this->session->set_flashdata('success',
            'Your dedicated account '.htmlspecialchars($account->account_number)
            .' ('.htmlspecialchars($account->bank_name).') is ready — pay into it any time and '
            .'your wallet is credited automatically when the bank confirms.');
        redirect('dashboard/add-funds');
    }

    public function deposits($public_id = null) {
        $tx = $public_id
            ? $this->Payment_transaction_model->find_public_for_user($public_id, $this->current_user->id)
            : null;

        // The customer has just come back from the provider's checkout — this
        // URL is HostedGateway::return_url(). Settle the deposit NOW: a
        // capture-step gateway (PayPal) can only be completed from here, and a
        // self-settling gateway is asked directly whether the payment landed,
        // so a late or missing webhook never keeps a paid deposit waiting.
        // All money movement happens inside PaymentService (settle_hosted_
        // return → confirm), which is idempotent — the webhook landing mid-
        // view credits nothing twice. Failures are deliberately silent: an
        // unsettleable deposit simply renders as it did before.
        if ($tx && in_array($tx->status, array('CREATED', 'PENDING'), true)) {
            try {
                $this->paymentservice->settle_hosted_return($tx, 'RETURN');
                $tx = $this->Payment_transaction_model->find_public_for_user($public_id, $this->current_user->id)
                    ?: $tx;
            } catch (Throwable $e) {
                log_message('error', 'settle on return failed for '.$public_id.': '.$e->getMessage());
            }
        }

        // If this deposit was started from the shop checkout, complete the
        // order automatically once the wallet has been credited.
        if ($tx) {
            $this->maybe_complete_shop_checkout($tx);
        }

        $deposits = $this->Payment_transaction_model->for_user($this->current_user->id, 25);

        // A bank-transfer deposit is useless to the customer without the
        // account details, and those live on the checkout row rather than on
        // the transaction. Loaded here so the view stays free of queries.
        $checkout = null;
        $gateway_checkout = null;
        $card_checkout = null;
        $card_method = null;
        if ($tx && $tx->status === 'PENDING') {
            try {
                $this->load->model('Fundsvera_checkout_model');
                $checkout = $this->Fundsvera_checkout_model->for_transaction($tx->id);
            } catch (Throwable $e) {
                log_message('error', 'could not load checkout details: '.$e->getMessage());
            }
            // Hosted gateways (Paystack, Stripe, PayPal, CoinPayments, …) store
            // what they showed the customer on the transaction itself, so an
            // interrupted payment can be resumed rather than restarted.
            $meta = json_decode((string)$tx->metadata, true);
            if (is_array($meta)) {
                if (!empty($meta['checkout'])) $gateway_checkout = $meta['checkout'];
                if (!empty($meta['card_checkout'])) $card_checkout = $meta['card_checkout'];
            }
            // A Fundsvera deposit can also be paid by card when a hosted card
            // gateway is configured. Exposing it here keeps the deposit page
            // free of service queries.
            try {
                $card_method = $this->paymentservice->card_method_for_deposit();
            } catch (Throwable $e) {
                log_message('error', 'could not resolve a card gateway: '.$e->getMessage());
            }
        }
        $this->load->view('layouts/app', array(
            'title' => 'Deposits',
            'nav_active' => 'dashboard/add-funds',
            'content_view' => 'dashboard/wallet/deposits',
            'current_user' => $this->current_user,
            'permissions' => $this->auth->permissions(),
            'deposits' => $deposits,
            'active_deposit' => $tx,
            'checkout' => $checkout,
            'gateway_checkout' => $gateway_checkout,
            'card_method' => $card_method,
            'card_checkout' => $card_checkout,
        ));
    }

    /**
     * Complete a shop checkout that was paid via a gateway deposit.
     *
     * The deposit credits the wallet (same as any other top-up). This
     * turns that funded wallet into the actual marketplace order(s) so the
     * customer does not have to return to checkout and click again.
     */
    private function maybe_complete_shop_checkout($tx)
    {
        $intent = $this->session->userdata('pending_shop_checkout');
        if (empty($intent) || !is_array($intent)) return;
        if ((int)($intent['user_id'] ?? 0) !== (int)$this->current_user->id) return;
        if ((string)($intent['deposit_public_id'] ?? '') !== (string)$tx->public_id) return;

        if ($tx->status === 'FAILED') {
            $this->session->unset_userdata('pending_shop_checkout');
            $this->session->set_flashdata('error', 'Payment failed. Your order was not placed. Please try again.');
            redirect('checkout');
            return;
        }

        if ($tx->status !== 'SUCCESS') {
            // Still pending (e.g. bank transfer awaiting confirmation). Keep the
            // intent so a same-session return after confirmation can complete it.
            return;
        }

        // New persisted intents use the same once-only execution claim as
        // the webhook. Never race that worker with a second session purchase.
        if (strpos((string)($tx->idempotency_key ?? ''), 'payment:deposit:shopchk-') === 0) {
            try {
                $this->load->library('ShopCheckoutExecutionService');
                $execution = $this->shopcheckoutexecutionservice->complete((int)$tx->id);
            } catch (Throwable $e) { $execution = array('status' => 'REVIEW'); }
            $state = $execution['status'] ?? 'REVIEW';
            if ($state !== 'NOT_SUPPORTED') {
                $this->session->unset_userdata('pending_shop_checkout');
                if ($state === 'COMPLETED' && !empty($execution['order_id'])) {
                    $this->load->model('Marketplace_order_model');
                    $order = $this->Marketplace_order_model->find_id((int)$execution['order_id']);
                    if ($order && (int)$order->buyer_id === (int)$this->current_user->id) {
                        if (($execution['reason'] ?? '') === 'DELIVERY_MISSING') {
                            $this->session->set_flashdata('error', 'Your order was placed, but digital access needs review. Please contact support; do not pay again.');
                        } else {
                            $this->session->set_flashdata('success', 'Payment confirmed and your order was placed.');
                        }
                        redirect('dashboard/marketplace/orders/'.$order->public_id);
                        return;
                    }
                }
                $this->session->set_flashdata('error', 'Your payment was credited to your wallet. Your order needs review; please contact support and do not pay again.');
                redirect('dashboard/marketplace/orders');
                return;
            }
        }

        // Old session-only intents have no reliable basket snapshot. Never
        // spend a successful deposit on whatever happens to be in today's cart.
        if (empty($intent['quote_fingerprint']) || !is_string($intent['quote_fingerprint'])) {
            $this->session->unset_userdata('pending_shop_checkout');
            $this->session->set_flashdata('error', 'Payment was credited to your wallet, but the original cart cannot be verified. Review your cart before ordering from your wallet; do not pay again.');
            redirect('checkout');
            return;
        }

        // Clear before attempting to prevent loops / double-submits.
        $this->session->unset_userdata('pending_shop_checkout');

        try {
            $this->load->library(array('CartService', 'ShopCheckoutService'));
            $res = $this->shopcheckoutservice->checkout($this->current_user, $intent['post'] ?? array(), $intent['quote_fingerprint'], $intent['address_fingerprint'] ?? null);
        } catch (Throwable $e) {
            log_message('error', 'auto shop checkout after deposit failed: '.$e->getMessage());
            $this->session->set_flashdata('error',
                'Payment received and your wallet was credited, but the order could not be placed automatically. '
                . 'Please return to checkout to place your order from your wallet balance.');
            redirect('checkout');
            return;
        }

        if (empty($res['ok'])) {
            log_message('error', 'auto shop checkout after deposit declined: ' . ($res['error'] ?? 'unknown'));
            $this->session->set_flashdata('error',
                'Payment received and your wallet was credited, but the order could not be placed automatically: '
                . ($res['error'] ?? 'please try again.') . ' Your balance is available in your wallet.');
            redirect('checkout');
            return;
        }

        $orders = isset($res['orders']) && is_array($res['orders']) ? $res['orders'] : array();
        $value = 0.0;
        $currency = function_exists('marvy_base_currency') ? marvy_base_currency() : 'NGN';
        $ids = array();
        foreach ($orders as $o) {
            if (!is_object($o)) continue;
            $value += (float)($o->gross_amount ?? 0) + (float)($o->shipping_cost ?? 0);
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
            count($orders) === 1
                ? 'Payment confirmed and your order was placed successfully.'
                : 'Payment confirmed and ' . count($orders) . ' orders were placed successfully.');
        if (count($orders) === 1) {
            redirect('dashboard/marketplace/orders/' . $orders[0]->public_id);
            return;
        }
        redirect('dashboard/marketplace/orders');
    }
}
