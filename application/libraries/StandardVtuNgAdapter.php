<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once __DIR__.'/SecureHttpClient.php';
require_once __DIR__.'/VtuProviderInterface.php';
require_once __DIR__.'/StandardVtuNgTools.php';

/**
 * StandardVtuNgAdapter — standardvtu.com.ng (not the generic STANDARD_VTU).
 *
 * Airtime, data, cable TV, electricity and exam PINs, from the vendor's
 * developer documentation. See docs/module-standardvtu-provider.md.
 *
 * Money safety: VtuService refunds whenever a purchase returns ok:false, so
 * ok:false is reserved for outcomes where nothing was bought. A timeout, a 5xx
 * or an unreadable reply is returned as PROCESSING and stays charged until the
 * status endpoint or a person settles it.
 */
class StandardVtuNgAdapter implements VtuProviderInterface {

    const API_BASE = 'https://standardvtu.com.ng/api';

    /**
     * Our disco codes -> vendor names. Only those the documentation names
     * (ikeja, eko, abuja, ibadan, kano). Add others with
     * retry_policy.standardvtu_ng.disco_ids once the vendor confirms them.
     */
    private static $discos = array(
        'IKEDC' => 'ikeja', 'EKEDC' => 'eko', 'AEDC' => 'abuja',
        'IBEDC' => 'ibadan', 'KEDCO' => 'kano',
    );

    private static $exam_types = array('WAEC' => 'waec', 'NECO' => 'neco', 'NABTEB' => 'nabteb');

    /** vtu_transactions.token is VARCHAR(128): four serial/PIN pairs fit. */
    const MAX_PINS = 4;

    private $provider;
    private $http;
    private $discos_map;

    public function __construct($provider_row, $http = null) {
        $this->provider = $provider_row;
        $timeout = isset($provider_row->timeout_ms) ? $provider_row->timeout_ms / 1000 : 15;
        $this->http = $http ?: new SecureHttpClient(array('timeout' => $timeout));

        $this->discos_map = self::$discos;
        $cfg = json_decode((string)($provider_row->retry_policy ?? ''), true);
        $ids = $cfg['standardvtu_ng']['disco_ids'] ?? null;
        if (is_array($ids)) {
            foreach ($ids as $code => $name) {
                $this->discos_map[strtoupper((string)$code)] = (string)$name;
            }
        }
    }

    public function airtime(array $p) {
        return $this->purchase('/airtime', array(
            'network' => $this->network($p['network_code'] ?? ''),
            'amount'  => (float)($p['amount'] ?? 0),
            'phone'   => (string)($p['msisdn'] ?? ''),
        ), $p);
    }

    public function data(array $p) {
        return $this->purchase('/data', array(
            'network'   => $this->network($p['network_code'] ?? ''),
            'plan_code' => (string)($p['variation_code'] ?? ''),
            'phone'     => (string)($p['msisdn'] ?? ''),
        ), $p);
    }

    public function cable(array $p) {
        return $this->purchase('/cable-tv', array(
            'provider'         => strtolower((string)($p['provider_code'] ?? '')),
            'plan_code'        => (string)($p['variation_code'] ?? ''),
            'smartcard_number' => (string)($p['smartcard'] ?? ''),
            'phone'            => (string)($p['phone'] ?? ''),
        ), $p);
    }

    public function electricity(array $p) {
        $disco = $this->disco($p);
        if ($disco === null) return $this->unknown_disco($p);
        return $this->purchase('/electricity', array(
            'disco'        => $disco,
            'meter_number' => (string)($p['meter'] ?? ''),
            'meter_type'   => strtolower((string)($p['meter_type'] ?? 'prepaid')),
            'amount'       => (float)($p['amount'] ?? 0),
            'phone'        => (string)($p['phone'] ?? ''),
        ), $p);
    }

    public function education(array $p) {
        $code = strtoupper((string)($p['exam_code'] ?? ''));
        if (!isset(self::$exam_types[$code])) {
            return $this->fail('StandardVTU sells WAEC, NECO and NABTEB PINs only.');
        }
        $quantity = (int)($p['quantity'] ?? 1);
        if ($quantity < 1 || $quantity > self::MAX_PINS) {
            return $this->fail('Buy between 1 and '.self::MAX_PINS.' PINs at a time.');
        }
        // The documented request has no reference field.
        $res = $this->purchase('/exam-pin', array(
            'exam_type' => self::$exam_types[$code],
            'quantity'  => $quantity,
            'phone'     => (string)($p['phone'] ?? ''),
        ), $p, false);
        // "Success" without the PINs is not a delivery.
        if (!empty($res['ok']) && $res['status'] === 'SUCCESSFUL' && empty($res['detail']['token'])) {
            $res['status'] = 'PROCESSING';
        }
        return $res;
    }

    /** The vendor's reply format is not documented, so parsing is tolerant. */
    public function verify(array $p) {
        if (!empty($p['smartcard'])) {
            // VtuService passes the cable provider in disco_code too.
            $res = $this->get('/cable-tv/validate', array(
                'provider'       => strtolower((string)($p['disco_code'] ?? '')),
                'account_number' => (string)$p['smartcard'],
            ));
        } else {
            $disco = $this->disco($p);
            if ($disco === null) return $this->unknown_disco($p);
            $res = $this->get('/electricity/validate', array(
                'disco'        => $disco,
                'meter_number' => (string)($p['meter'] ?? ''),
                'meter_type'   => strtolower((string)($p['meter_type'] ?? 'prepaid')),
            ));
        }
        if (isset($res['error'])) return $res;
        $code = $res['code'];
        $data = $res['data'];
        $inner = isset($data['data']) && is_array($data['data']) ? $data['data'] : $data;
        $name = $inner['customer_name'] ?? $inner['Customer_Name'] ?? $inner['name'] ?? null;

        if ($code < 200 || $code >= 300 || !is_string($name) || trim($name) === ''
                || in_array($this->word($data['status'] ?? null), array('failed', 'fail', 'error'), true)) {
            return $this->fail($this->message($data, 'Could not resolve that account'), $code);
        }
        return array(
            'ok'      => true,
            'name'    => trim($name),
            'address' => $inner['address'] ?? $inner['customer_address'] ?? null,
            'raw'     => $inner,
        );
    }

    /**
     * Only an answer about the exact reference asked for settles anything:
     * FAILED refunds the customer.
     */
    public function status($reference) {
        $reference = trim((string)$reference);
        if ($reference === '') return $this->fail('Transaction reference is empty');
        $res = $this->get('/status', array('reference' => $reference));
        if (isset($res['error'])) return $res;

        $row = isset($res['data']['data']) && is_array($res['data']['data']) ? $res['data']['data'] : array();
        if ($res['code'] < 200 || $res['code'] >= 300
                || $this->word($res['data']['status'] ?? null) !== 'success'
                || (string)($row['reference'] ?? '') !== $reference) {
            return $this->fail($this->message($res['data'], 'StandardVTU could not confirm that transaction'), $res['code']);
        }
        $raw = $this->word($row['transaction_status'] ?? null);
        $status = 'PROCESSING';
        if (in_array($raw, array('successful', 'success'), true)) $status = 'SUCCESSFUL';
        if (in_array($raw, array('failed', 'reversed'), true)) $status = 'FAILED';
        return array('ok' => true, 'status' => $status, 'reference' => $reference);
    }

    public function balance() {
        $res = $this->get('/balance');
        if (isset($res['error'])) return $res;
        $balance = $res['data']['data']['wallet_balance'] ?? null;
        if ($res['code'] !== 200 || !is_numeric($balance)) {
            return $this->fail($this->message($res['data'], 'No balance in response (HTTP '.$res['code'].')'), $res['code']);
        }
        return array('ok' => true, 'balance' => (string)$balance,
            'currency' => (string)($res['data']['data']['currency'] ?? 'NGN'));
    }

    /** Only data plans have a documented price list. */
    public static function catalogue_types() { return array('DATA'); }

    public function variations($network_code) {
        $network = $this->network($network_code);
        $res = $this->get('/plans', array('network' => $network));
        if (isset($res['error'])) return $res;
        $rows = $res['data']['data'] ?? null;
        if ($res['code'] !== 200 || $this->word($res['data']['status'] ?? null) !== 'success' || !is_array($rows)) {
            return $this->fail($this->message($res['data'], 'Could not list data plans'), $res['code']);
        }
        $out = array();
        foreach ($rows as $row) {
            if (!is_array($row) || empty($row['plan_code'])
                    || $this->word($row['network'] ?? $network) !== $network) continue;
            $out[] = array(
                'variation_code' => (string)$row['plan_code'],
                'name'           => trim(strtoupper($network).' '.($row['data_size'] ?? $row['plan_code'])
                                        .' '.($row['plan_type'] ?? '')),
                'amount'         => isset($row['price']) && is_numeric($row['price']) ? (string)$row['price'] : null,
                'validity'       => $row['validity'] ?? null,
                'product_type'   => $row['plan_type'] ?? null,
                'fixed_price'    => true,
            );
        }
        return array('ok' => true, 'service_id' => $network, 'variations' => $out);
    }

    /* ----------------------------- admin tools --------------------------- */

    /**
     * Order one of the StandardVtuNgTools services with the operator's own
     * vendor wallet. PROCESSING means the outcome is unknown: do not resend.
     */
    public function order($service, array $input, $reference) {
        $valid = StandardVtuNgTools::validate($service, $input);
        if (empty($valid['ok'])) return $valid;
        $send = empty(StandardVtuNgTools::services()[$service]['no_reference']);
        return $this->purchase('/'.$service, $valid['body'], array('reference' => $reference), $send);
    }

    /** The vendor's profile or recent transactions. */
    public function read($what) {
        $paths = array('profile' => array('/profile', array()),
                       'transactions' => array('/transactions', array('limit' => 20)));
        if (!isset($paths[$what])) return $this->fail('Unknown request');
        $res = $this->get($paths[$what][0], $paths[$what][1]);
        if (isset($res['error'])) return $res;
        if ($res['code'] !== 200 || $this->word($res['data']['status'] ?? null) !== 'success'
                || !is_array($res['data']['data'] ?? null)) {
            return $this->fail($this->message($res['data'], 'Could not read from StandardVTU'), $res['code']);
        }
        return array('ok' => true, 'data' => $res['data']['data']);
    }

    /* ------------------------------ internals ---------------------------- */

    private function purchase($path, array $body, array $p, $send_reference = true) {
        $key = $this->api_key();
        if ($key === '') return $this->no_key();
        $ours = (string)($p['reference'] ?? '');
        if ($send_reference && $ours !== '') $body['reference'] = $ours;

        try {
            // One attempt and no redirects: a repeated POST could buy twice.
            $res = $this->http->post(self::API_BASE.$path, json_encode($body),
                $this->headers($key, true), array('max_retries' => 0, 'follow_redirects' => false));
        } catch (Exception $e) {
            log_message('error', 'StandardVTU purchase transport error');
            return $this->unconfirmed($ours);
        }

        $code = (int)($res['http_code'] ?? 0);
        $data = json_decode((string)($res['body'] ?? ''), true);
        if (!is_array($data)) $data = array();
        $status = $this->word($data['status'] ?? null);

        // A client error means the request was refused. 408/409 are excluded:
        // the order may exist already.
        if ($code >= 400 && $code < 500 && $code !== 408 && $code !== 409) {
            return $this->fail($this->message($data, 'StandardVTU rejected the request (HTTP '.$code.')'), $code);
        }
        if ($code < 200 || $code >= 300) return $this->unconfirmed($ours);
        if (in_array($status, array('failed', 'fail', 'error'), true)) {
            return $this->fail($this->message($data, 'StandardVTU rejected the purchase'), $code);
        }
        if (!in_array($status, array('success', 'successful'), true)) {
            return $this->unconfirmed($ours, $data);
        }
        return $this->result('SUCCESSFUL', $data, $ours);
    }

    /** @return array{code:int,data:array} or a failure carrying 'error'. */
    private function get($path, array $query = array()) {
        $key = $this->api_key();
        if ($key === '') return $this->no_key();
        $url = self::API_BASE.$path.($query ? '?'.http_build_query($query) : '');
        try {
            $res = $this->http->get($url, $this->headers($key), array('sensitive_query' => true));
        } catch (Exception $e) {
            return $this->fail('Provider unreachable');
        }
        $code = (int)($res['http_code'] ?? 0);
        if ($code === 0) return $this->fail('Provider unreachable', 0);
        $data = json_decode((string)($res['body'] ?? ''), true);
        return array('code' => $code, 'data' => is_array($data) ? $data : array());
    }

    private function result($status, array $data, $ours) {
        // The cron only re-checks rows that have a reference, so fall back to
        // the one we sent.
        $reference = isset($data['reference']) && is_scalar($data['reference']) && $data['reference'] !== ''
            ? (string)$data['reference'] : $ours;
        $out = array('ok' => true, 'status' => $status, 'reference' => $reference !== '' ? $reference : null,
            'raw' => $data);
        if (isset($data['amount_charged']) && is_numeric($data['amount_charged'])) {
            $out['cost'] = (string)$data['amount_charged'];
        }
        foreach (array('token', 'units') as $key) {
            if (!empty($data[$key]) && is_scalar($data[$key])) $out['detail'][$key] = (string)$data[$key];
        }
        if (!empty($data['pins']) && is_array($data['pins'])) {
            $pins = array();
            foreach ($data['pins'] as $pin) {
                if (!empty($pin['pin'])) $pins[] = $pin['pin'].(empty($pin['serial']) ? '' : ' ('.$pin['serial'].')');
            }
            if ($pins) $out['detail']['token'] = implode('; ', $pins);
        }
        return $out;
    }

    /** Outcome unknown: keep the charge, never auto-refund. */
    private function unconfirmed($ours, array $data = array()) {
        return $this->result('PROCESSING', $data, $ours);
    }

    /** Data networks are stored as MTN-DATA etc.; the vendor wants "mtn". */
    private function network($code) {
        return strtolower(preg_replace('/-DATA$/i', '', (string)$code));
    }

    private function disco(array $p) {
        $code = strtoupper((string)($p['disco_code'] ?? ''));
        return isset($this->discos_map[$code]) ? $this->discos_map[$code] : null;
    }

    private function unknown_disco(array $p) {
        return $this->fail('StandardVTU has no confirmed name for disco "'.($p['disco_code'] ?? '')
            .'". Add it to retry_policy.standardvtu_ng.disco_ids.');
    }

    private function no_key() {
        return $this->fail('The provider API key could not be read. Re-save it in Admin > Providers.');
    }

    private function fail($error, $http_code = null) {
        $out = array('ok' => false, 'error' => $error);
        if ($http_code !== null) $out['http_code'] = $http_code;
        return $out;
    }

    private function word($value) {
        return is_string($value) ? strtolower(trim($value)) : '';
    }

    private function message(array $data, $fallback) {
        foreach (array('message', 'error', 'detail') as $key) {
            if (isset($data[$key]) && is_string($data[$key]) && trim($data[$key]) !== '') return trim($data[$key]);
        }
        return $fallback;
    }

    private function headers($key, $json = false) {
        $headers = array('Authorization: Token '.$key, 'Accept: application/json');
        if ($json) $headers[] = 'Content-Type: application/json';
        return $headers;
    }

    /** Never log the result. */
    private function api_key() {
        $ci =& get_instance();
        if (!isset($ci->encryptionservice)) $ci->load->library('EncryptionService');
        $raw = $ci->encryptionservice->open($this->provider->api_key_encrypted);
        return trim(preg_replace('/^Token\s+/i', '', trim((string)$raw)));
    }
}
