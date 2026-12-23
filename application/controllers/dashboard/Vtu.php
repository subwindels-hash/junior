<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Dashboard/Vtu — airtime, data, cable, electricity and exam PINs (§9, §17).
 *
 * The controller only validates shape and renders. Every purchase goes through
 * VtuService → TransactionEngine, which owns pricing, the wallet charge, the
 * refund-on-failure and the audit trail. No controller in this app may write
 * wallet or transaction tables directly.
 */
class Vtu extends Auth_Controller {

    const PER_PAGE = 15;

    /** tab => [service_type, view, human label] */
    private static $tabs = array(
        'airtime'      => array('AIRTIME',      'airtime',      'Airtime'),
        'data'         => array('DATA',         'data',         'Data'),
        'cable'        => array('CABLE',        'cable',        'Cable TV'),
        'electricity'  => array('ELECTRICITY',  'electricity',  'Electricity'),
        'education'    => array('EXAM_PIN',     'education',    'Exam PINs'),
        'recharge-pin' => array('RECHARGE_PIN', 'recharge_pin', 'Recharge PIN'),
        'data-pin'     => array('DATA_PIN',     'data_pin',     'Data PIN'),
        'bulk-sms'     => array('BULK_SMS',     'bulk_sms',     'Bulk SMS'),
        'smm'          => array('SMM',          'smm',          'SMM Boost'),
        'betting'      => array('BETTING',      'betting',      'Betting'),
        'virtual-card' => array('VIRTUAL_CARD', 'virtual_card', 'Virtual Card'),
    );

    public function __construct() {
        parent::__construct();
        $this->load->model(array(
            'Vtu_network_model', 'Vtu_product_model', 'Vtu_transaction_model',
            'Service_transaction_model', 'Wallet_model',
        ));
        $this->load->library(array('VtuService', 'form_validation'));
    }

    public function index() { $this->airtime(); }

    public function airtime()      { $this->render('airtime'); }
    public function data()         { $this->render('data'); }
    public function cable()        { $this->render('cable'); }
    public function electricity()  { $this->render('electricity'); }
    public function education()    { $this->render('education'); }
    public function recharge_pin() { $this->render('recharge-pin'); }
    public function data_pin()     { $this->render('data-pin'); }
    public function bulk_sms()     { $this->render('bulk-sms'); }
    public function smm()          { $this->render('smm'); }
    public function betting()      { $this->render('betting'); }
    public function virtual_card() { $this->render('virtual-card'); }

    /* ------------------------------ actions ----------------------------- */

    /** POST — buy. One entry point for all VTU service types. */
    public function buy($tab) {
        if (!isset(self::$tabs[$tab])) show_404();
        if ($this->input->method() !== 'post') show_404();

        $input = array(
            'network'         => $this->input->post('network', true),
            'product'         => $this->input->post('product', true),
            'msisdn'          => $this->input->post('msisdn', true),
            'smartcard'       => $this->input->post('smartcard', true),
            'meter'           => $this->input->post('meter', true),
            'meter_type'      => $this->input->post('meter_type', true),
            'amount'          => $this->input->post('amount', true),
            'initial_funding' => $this->input->post('initial_funding', true),
            'quantity'        => $this->input->post('quantity', true),
            'phone'           => $this->input->post('phone', true),
            'customer_name'   => $this->input->post('customer_name', true),
            'business_name'   => $this->input->post('business_name', true),
            'sender_name'     => $this->input->post('sender_name', true),
            'recipients'      => $this->input->post('recipients', true),
            // Unfiltered so SMS text, subjects and URL query strings are not mangled.
            // VtuService validates every field strictly and views escape on output.
            'message'         => $this->input->post('message'),
            'subject'         => $this->input->post('subject'),
            'link'            => $this->input->post('link'),
            'customer_id'     => $this->input->post('customer_id', true),
            'card_holder'     => $this->input->post('card_holder', true),
            // Scoped to the user so one customer's retry key cannot collide
            // with another's, and a double-click cannot double-charge. A
            // MISSING token yields null, not a hash of the empty string: that
            // hash was the same for every tokenless purchase, so a client
            // without the hidden field could buy exactly once and every later
            // attempt silently resolved to that first purchase.
            'coupon_code'     => $this->input->post('coupon_code', true),
            'idempotency_key' => $this->purchase_key(),
            'source'          => 'WEB',
        );

        $method = self::$tabs[$tab][1];
        $result = $this->vtuservice->$method($this->current_user, $input);

        if (empty($result['ok'])) {
            $this->session->set_flashdata('error', $result['error']);
            redirect('dashboard/vtu/'.$tab);
            return;
        }

        $tx = $result['transaction'];
        $this->session->set_flashdata('success',
            self::$tabs[$tab][2].' purchase '.strtolower($tx->status).'.'
            .(!empty($result['coupon_code']) && bccomp((string)$result['discount'], '0', 8) > 0
                ? ' Coupon '.htmlspecialchars((string)$result['coupon_code']).' applied — you saved '
                  .htmlspecialchars(marvy_money($result['discount'])).'.'
                : ''));
        redirect('dashboard/vtu/receipt/'.$tx->public_id);
    }

    /** The double-click key for one attempt, or null when none was supplied. */
    private function purchase_key() {
        $token = trim((string)$this->input->post('form_token', true));
        if ($token === '') return null;
        return 'vtu:'.$this->current_user->id.':'.substr(sha1($token), 0, 32);
    }

    /**
     * POST (AJAX) — resolve a meter or smartcard to a customer name before
     * the customer commits money to it.
     */
    public function verify() {
        if ($this->input->method() !== 'post') show_404();
        $res = $this->vtuservice->verify(array(
            'service_type' => $this->input->post('service_type', true),
            'network'      => $this->input->post('network', true),
            'meter'        => $this->input->post('meter', true),
            'smartcard'    => $this->input->post('smartcard', true),
            'meter_type'   => $this->input->post('meter_type', true),
        ));
        $this->output
             ->set_content_type('application/json')
             ->set_output(json_encode($res));
    }

    /** Products for a network, for the dependent dropdown. */
    public function products($network_code, $service_type) {
        $network = $this->Vtu_network_model->find_by_code(strtoupper($network_code));
        $rows = array();
        if ($network) {
            foreach ($this->Vtu_product_model->active_for($network->id, strtoupper($service_type)) as $p) {
                $rows[] = array(
                    'code'  => $p->code,
                    'name'  => $p->name,
                    'price' => $p->price,
                    // Preformatted so the dropdown JS does not have to know
                    // about currencies — same text the server renders.
                    'price'      => $p->price !== null ? (string)(float)$p->price : null,
                    'price_text' => $p->price !== null ? marvy_naira($p->price) : null,
                    'validity'   => $p->validity,
                    'min_amount' => $p->min_amount,
                    'max_amount' => $p->max_amount,
                );
            }
        }
        $this->output->set_content_type('application/json')->set_output(json_encode($rows));
    }

    /**
     * POST — re-check one of the customer's own settling purchases against
     * the provider (GET /api/status upstream). The provider is ASKED, never
     * told: VtuService::settle_from_provider_update() takes only the
     * reference from us and settles through the same TransactionEngine
     * transition the cron uses, so a customer click and a cron tick can
     * never disagree about what a status means — and a FAILED answer refunds
     * exactly as the worker's would. Scoped to the customer's own rows, and
     * throttled so the button cannot become a provider-hammering loop; the
     * cron sweep keeps working regardless.
     */
    public function recheck($public_id) {
        if ($this->input->method(true) !== 'post') show_404();
        $tx = $this->Service_transaction_model->find_public_for_user(
            $public_id, $this->current_user->id);
        if (!$tx || ($tx->service_domain ?? '') !== 'VTU') show_404();

        $dest = 'dashboard/vtu/receipt/'.$tx->public_id;
        if (!in_array($tx->status, array('PENDING', 'PROCESSING'), true)) {
            $this->session->set_flashdata('info', 'This purchase is already '.$tx->status.'.');
            redirect($dest);
            return;
        }
        if (empty($tx->provider_reference)) {
            $this->session->set_flashdata('error',
                'This purchase has no provider reference yet, so its status cannot be re-checked. '
                .'It is being settled automatically — please check back shortly.');
            redirect($dest);
            return;
        }

        $throttle_key = 'vtu_recheck_'.$tx->id;
        $last = (int)$this->session->userdata($throttle_key);
        if ($last > 0 && (time() - $last) < 30) {
            $this->session->set_flashdata('info',
                'We just checked this purchase moments ago. Please wait a little before checking again.');
            redirect($dest);
            return;
        }
        $this->session->set_userdata($throttle_key, time());

        $res = $this->vtuservice->settle_from_provider_update((string)$tx->provider_reference);
        if (!empty($res['settled'])) {
            $this->session->set_flashdata('success', 'Status updated: '.$res['status']
                (($res['status'] ?? '') === 'FAILED' ? ' — the charge was refunded to your wallet.' : '.'));
        } elseif (!empty($res['error'])) {
            $this->session->set_flashdata('error',
                'The provider could not confirm this purchase yet: '.$res['error']
                .' It stays in PROCESSING and will be checked automatically.');
        } else {
            $this->session->set_flashdata('info',
                'The provider still reports this purchase as in progress. It will settle automatically.');
        }
        redirect($dest);
    }

    public function receipt($public_id) {
        $tx = $this->Service_transaction_model->find_public_for_user(
            $public_id, $this->current_user->id);
        if (!$tx) show_404();

        $this->view('receipt', 'Receipt', array(
            'tx'     => $tx,
            'detail' => $this->Vtu_transaction_model->for_transaction($tx->id),
        ));
    }

    /** Unified VTU history (§20). */
    public function history() {
        $page = max(1, (int)$this->input->get('page'));
        $offset = ($page - 1) * self::PER_PAGE;
        // Date bounds arrive as Y-m-d from the filter form and become the
        // model's created_at bounds; an unparseable date is ignored rather
        // than turning the page into a database error.
        $from = $this->date_bound($this->input->get('from', true), false);
        $to   = $this->date_bound($this->input->get('to', true), true);
        $filters = array_filter(array(
            'domain'    => 'VTU',
            'type'      => $this->input->get('type', true),
            'status'    => $this->input->get('status', true),
            'from'      => $from,
            'to'        => $to,
            'reference' => trim((string)$this->input->get('reference', true)),
        ));
        // The raw Y-m-d values, for re-displaying the filter form as typed.
        $filter_inputs = array(
            'from'      => $from ? substr($from, 0, 10) : '',
            'to'        => $to ? substr($to, 0, 10) : '',
            'reference' => $filters['reference'] ?? '',
        );

        $this->view('history', 'VTU History', array(
            'transactions' => $this->Service_transaction_model->history_for_user(
                $this->current_user->id, $filters, self::PER_PAGE, $offset),
            'total'   => $this->Service_transaction_model->count_history_for_user(
                $this->current_user->id, $filters),
            'page'    => $page,
            'per_page'=> self::PER_PAGE,
            'filters' => $filters,
            'filter_inputs' => $filter_inputs,
        ));
    }

    /** Y-m-d → start/end-of-day UTC bound, or null when it is not a real date. */
    private function date_bound($raw, $end_of_day) {
        $raw = trim((string)$raw);
        if ($raw === '') return null;
        $dt = DateTime::createFromFormat('!Y-m-d', $raw);
        if (!$dt || $dt->format('Y-m-d') !== $raw) return null;
        return $raw.($end_of_day ? ' 23:59:59' : ' 00:00:00');
    }

    /* ------------------------------ render ------------------------------ */

    private function render($tab) {
        list($service_type, $view, $label) = self::$tabs[$tab];
        $networks = $this->Vtu_network_model->active($service_type);

        // Products for the selected network (?network=CODE — the no-JS
        // fallback when the dependent-dropdown fetch cannot run), else the
        // first network so the page is useful before any JS runs.
        $products = array();
        $selected_network = null;
        if ($networks) {
            $want = strtoupper(trim((string)$this->input->get('network', true)));
            foreach ($networks as $n) {
                if ($want !== '' && strcasecmp($n->code, $want) === 0) { $selected_network = $n; break; }
            }
            if (!$selected_network) $selected_network = $networks[0];
            $products = $this->Vtu_product_model->active_for($selected_network->id, $service_type);
        }

        // Single row, not a list — Wallet_model::for_user() returns one wallet.
        $wallet = $this->Wallet_model->for_user($this->current_user->id);

        $this->view($view, $label, array(
            'tab'      => $tab,
            'tabs'     => self::$tabs,
            'networks' => $networks,
            'selected_network' => $selected_network ? $selected_network->code : null,
            'products' => $products,
            'wallet'   => $wallet,
        ));
    }

    private function view($view, $title, array $data) {
        $this->load->view('layouts/app', array_merge(array(
            'title'        => $title,
            'nav_active'   => 'dashboard/vtu',
            'content_view' => 'dashboard/vtu/'.$view,
            'current_user' => $this->current_user,
            'permissions'  => $this->auth->permissions(),
            'tabs'         => self::$tabs,
        ), $data));
    }
}
