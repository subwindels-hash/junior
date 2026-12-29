<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Admin/Standardvtu — order StandardVTU's extra services (PINs, SMS, SMM,
 * betting, virtual cards, transfers) and look at the vendor account.
 *
 * Everything here spends the operator's vendor wallet and a transfer sends it
 * to a third party, so the page is for super administrators only. No panel
 * wallet is touched. Each attempt is audit-logged before it is sent.
 */
class Standardvtu extends Admin_Controller {

    public function __construct() {
        parent::__construct();
        $this->require_perm('providers.manage');
        if (!$this->auth->has_role(array('SUPER_ADMIN'))) {
            show_error('Forbidden — super administrators only', 403);
        }
        $this->load->model(array('Provider_model', 'Audit_log_model'));
        $this->load->library('Provider_manager');
    }

    public function index() {
        require_once APPPATH.'libraries/StandardVtuNgTools.php';
        $provider = $this->provider();
        $reference = trim((string)$this->input->get('reference', true));
        $filters = array(
            'status'  => trim((string)$this->input->get('status', true)),
            'service' => trim((string)$this->input->get('service', true)),
            'page'    => max(1, (int)$this->input->get('page')),
            'limit'   => max(1, min(100, (int)($this->input->get('limit') ?: 20))),
        );
        $data = array('balance' => null, 'profile' => null, 'transactions' => null, 'lookup' => null);
        if ($provider) {
            $adapter = $this->adapter($provider);
            $data['balance']      = $adapter->balance();
            $data['profile']      = $adapter->read('profile');
            $data['transactions'] = $adapter->read('transactions', $filters);
            if ($reference !== '') $data['lookup'] = $adapter->status($reference);
        }
        // What "Sync services" maintains, per service type: the vendor's own
        // service matrix, so an operator can see that a service is imported
        // before they go looking for it in Admin > Catalogue.
        $catalogue = array();
        foreach (StandardVtuNgTools::catalogue_networks() as $row) {
            $catalogue[$row['service_type']][] = $row['name'];
        }

        // One use only, so a double click or a resubmitted page cannot pay twice.
        $token = bin2hex(random_bytes(16));
        $this->session->set_userdata('standardvtu_token', $token);

        $this->load->view('layouts/app', array_merge($data, array(
            'title'        => 'StandardVTU services',
            'nav_active'   => 'admin/standardvtu',
            'content_view' => 'admin/standardvtu/index',
            'current_user' => $this->current_user,
            'permissions'  => $this->auth->permissions(),
            'provider'     => $provider,
            'services'     => StandardVtuNgTools::services(),
            'catalogue'    => $catalogue,
            'catalogue_labels' => array(
                'AIRTIME'      => 'Airtime',
                'RECHARGE_PIN' => 'Recharge card PINs',
                'DATA_PIN'     => 'Data PINs / vouchers',
                'BULK_SMS'     => 'Bulk SMS',
                'SMM'          => 'Social media orders',
                'BETTING'      => 'Betting wallet funding',
                'VIRTUAL_CARD' => 'Virtual cards',
                'EXAM_PIN'     => 'Exam PINs',
            ),
            'tx_statuses'  => StandardVtuNgTools::transaction_statuses(),
            'tx_services'  => StandardVtuNgTools::transaction_services(),
            'filters'      => $filters,
            'token'        => $token,
            'reference'    => $reference,
        )));
    }

    public function send() {
        if ($this->input->method(true) !== 'POST') show_404();

        $token = (string)$this->session->userdata('standardvtu_token');
        $this->session->unset_userdata('standardvtu_token');
        if ($token === '' || !hash_equals($token, (string)$this->input->post('token'))) {
            return $this->back('error', 'That form was already sent or has expired. Check recent transactions before trying again.');
        }
        if (!$this->input->post('confirm')) return $this->back('error', 'Tick the confirmation box to send.');
        $provider = $this->provider();
        if (!$provider) return $this->back('error', 'Add an active STANDARDVTU_NG provider first.');

        $service = (string)$this->input->post('service');
        // Unfiltered: XSS cleaning would rewrite SMS text and links. The
        // adapter validates every field and the views escape on output.
        $input = (array)$this->input->post('field');
        $reference = 'SVT-'.strtoupper(bin2hex(random_bytes(8)));

        $this->audit('standardvtu.order_sent', $provider, array('service' => $service, 'reference' => $reference));
        $res = $this->adapter($provider)->order($service, $input, $reference);
        $this->audit('standardvtu.order_result', $provider, array(
            'service' => $service, 'reference' => $reference,
            'outcome' => !empty($res['ok']) ? $res['status'] : 'REJECTED',
            'vendor_reference' => $res['reference'] ?? null,
        ));

        if (empty($res['ok'])) return $this->back('error', $res['error']);
        if ($res['status'] !== 'SUCCESSFUL') {
            return $this->back('error', 'No clear answer from StandardVTU (our reference '.$reference
                .'). The order may have gone through: check recent transactions before sending it again.');
        }
        $this->session->set_flashdata('standardvtu_result', $res['raw']);
        return $this->back('success', 'Order accepted.');
    }

    private function provider() {
        foreach ($this->Provider_model->find_by(array('status' => 'ACTIVE')) as $row) {
            if (strtoupper((string)$row->api_type) === 'STANDARDVTU_NG') return $row;
        }
        return null;
    }

    private function adapter($provider) {
        return $this->provider_manager->adapter($provider, Provider_manager::FAMILY_VTU);
    }

    private function back($type, $message) {
        $this->session->set_flashdata($type, (string)$message);
        redirect('admin/standardvtu');
    }

    private function audit($action, $provider, array $after) {
        $this->Audit_log_model->record(
            $this->current_user->id, $action, 'providers', (string)$provider->id,
            null, $after,
            $this->input->ip_address(), $this->input->user_agent(), $this->request_id
        );
    }
}
