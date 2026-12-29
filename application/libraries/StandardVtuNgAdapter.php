<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once __DIR__.'/SecureHttpClient.php';
require_once __DIR__.'/VtuProviderInterface.php';
require_once __DIR__.'/ProviderKey.php';
require_once __DIR__.'/StandardVtuNgTools.php';

/**
 * StandardVtuNgAdapter — standardvtu.com.ng (not the generic STANDARD_VTU).
 *
 * Implements every documented StandardVTU endpoint:
 *   - GET  /balance, /profile, /transactions, /plans, /status
 *   - GET  /cable-tv/validate, /electricity/validate
 *   - POST /airtime, /data, /cable-tv, /electricity, /exam-pin
 *   - POST /recharge-pin, /data-pin, /bulk-sms, /smm, /betting, /virtual-card
 *   - POST /transfer (admin-only through order(), never exposed to customers)
 *
 * See docs/module-standardvtu-provider.md.
 *
 * Money safety: VtuService refunds whenever a purchase returns ok:false, so
 * ok:false is reserved for outcomes where nothing was bought. A timeout, a 5xx
 * or an unreadable reply is returned as PROCESSING and stays charged until the
 * status endpoint or a person settles it.
 */
class StandardVtuNgAdapter implements VtuProviderInterface {

    const API_BASE = 'https://standardvtu.com.ng/api';

    /** Allow-listed API version suffixes (v1/v2 switcher in vendor docs). */
    private static $api_versions = array(
        'v1' => '/v1',
        'v2' => '/v2',
    );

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

    /**
     * Cable brands. A bouquet list is the one price list the purchase path
     * addresses by brand (`POST /cable-tv` takes `provider`), so a plan group
     * is only ever treated as CABLE when its network word is one of these.
     * Anything else stays DATA — a bouquet code sent to /data is refused by the
     * vendor, while a data plan sent to /cable-tv could bill the wrong thing.
     * Extend it per provider with retry_policy.standardvtu_ng.cable_networks.
     */
    private static $cable_networks = array('dstv', 'gotv', 'startimes', 'startime',
                                           'showmax', 'tstv', 'swift', 'canal');

    /** Data networks asked about when GET /plans cannot be read at all. */
    private static $data_networks = array('mtn', 'glo', 'airtel', '9mobile');

    /** Human labels for vendor network words used by catalogue_networks(). */
    private static $network_labels = array(
        'mtn' => 'MTN', 'glo' => 'Glo', 'airtel' => 'Airtel', '9mobile' => '9mobile',
        'smile' => 'Smile', 'spectranet' => 'Spectranet', 'ntel' => 'Ntel', 't2' => 'T2',
        'dstv' => 'DSTV', 'gotv' => 'GOtv', 'startimes' => 'StarTimes', 'startime' => 'StarTimes',
        'showmax' => 'Showmax', 'tstv' => 'TSTV',
    );

    /** Human labels for the discos the adapter can address. */
    private static $disco_labels = array(
        'IKEDC' => 'Ikeja Electric', 'EKEDC' => 'Eko Electric', 'AEDC' => 'Abuja Electric',
        'IBEDC' => 'Ibadan Electric', 'KEDCO' => 'Kano Electric',
    );

    private static $smm_platforms = array(
        'SVT-IG'    => 'instagram', 'INSTAGRAM' => 'instagram',
        'SVT-FB'    => 'facebook',  'FACEBOOK'  => 'facebook',
        'SVT-YT'    => 'youtube',   'YOUTUBE'   => 'youtube',
        'SVT-TT'    => 'tiktok',    'TIKTOK'    => 'tiktok',
    );

    private static $card_types = array(
        'VCARD-USD' => 'virtual', 'VIRTUAL' => 'virtual', 'USD' => 'virtual',
        'VCARD-NGN' => 'naira',   'NAIRA'   => 'naira',   'NGN' => 'naira',
    );

    /** Documented /exam-pin maximum; full PIN list is stored in vtu_transactions.extra. */
    const MAX_PINS = 10;

    /** vtu_transactions.token column limit. */
    const TOKEN_MAX_LEN = 128;

    private $provider;
    private $http;
    private $discos_map;
    private $cable_words;
    private $exam_words;
    private $plans_document = null;
    private $api_base;

    public function __construct($provider_row, $http = null) {
        $this->provider = $provider_row;
        $timeout = isset($provider_row->timeout_ms) ? $provider_row->timeout_ms / 1000 : 15;
        $this->http = $http ?: new SecureHttpClient(array('timeout' => $timeout));

        $this->discos_map = self::$discos;
        $this->cable_words = self::$cable_networks;
        $this->exam_words = array_values(self::$exam_types);
        $this->api_base = self::API_BASE;
        $version_pinned = false;
        $cfg = json_decode((string)($provider_row->retry_policy ?? ''), true);
        if (is_array($cfg) && isset($cfg['standardvtu_ng']) && is_array($cfg['standardvtu_ng'])) {
            $svt = $cfg['standardvtu_ng'];
            if (isset($svt['disco_ids']) && is_array($svt['disco_ids'])) {
                foreach ($svt['disco_ids'] as $code => $name) {
                    $this->discos_map[strtoupper((string)$code)] = (string)$name;
                }
            }
            // A brand or exam body the vendor adds after this shipped: name it
            // here and the sync classifies its plans without a code change.
            foreach (array('cable_networks' => 'cable_words', 'exam_networks' => 'exam_words') as $key => $prop) {
                if (empty($svt[$key]) || !is_array($svt[$key])) continue;
                foreach ($svt[$key] as $word) {
                    if (!is_scalar($word)) continue;
                    $clean = $this->word($word);
                    if ($clean !== '' && !in_array($clean, $this->$prop, true)) $this->$prop[] = $clean;
                }
            }
            $ver = isset($svt['api_version']) ? strtolower(trim((string)$svt['api_version'])) : '';
            if (isset(self::$api_versions[$ver])) {
                $this->api_base = self::API_BASE.self::$api_versions[$ver];
                $version_pinned = true;
            }
        }
        // The provider row's API URL field is the operator-visible base URL
        // (Admin > Providers). The vendor documentation is inconsistent
        // about it — /api/v1 in the switcher header, bare /api in every
        // example — so an allow-listed StandardVTU path typed there is
        // honoured, and anything else (another host, an unknown version)
        // is ignored in favour of the documented example paths. An explicit
        // retry_policy api_version above still wins: it is the deliberate
        // override, this is the form field.
        if (!$version_pinned && isset($provider_row->api_url) && is_string($provider_row->api_url)) {
            $parts = parse_url(trim($provider_row->api_url));
            // `www.` is the same vendor: an operator who types it (or pastes
            // the address bar) must not silently fall back to /api, where a
            // v1/v2 key is rejected as invalid.
            $host = (is_array($parts) && isset($parts['host']))
                ? preg_replace('/^www\./i', '', strtolower(trim((string)$parts['host']))) : '';
            if (is_array($parts) && isset($parts['path']) && $host === 'standardvtu.com.ng') {
                $path = rtrim((string)$parts['path'], '/');
                if ($path === '/api') {
                    $this->api_base = self::API_BASE;
                } elseif ($path === '/api/v1' || $path === '/api/v2') {
                    $this->api_base = self::API_BASE.substr($path, 4);
                }
            }
        }
    }

    public function base_url() {
        return $this->api_base;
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
        if (!empty($res['ok']) && $res['status'] === 'SUCCESSFUL'
                && empty($res['detail']['token']) && empty($res['detail']['extra']['pins'])) {
            $res['status'] = 'PROCESSING';
            $res['detail']['extra']['pins_pending'] = true;
        }
        return $res;
    }

    /* ----------------------- extended VTU services ----------------------- */

    /** POST /recharge-pin — recharge card PIN printing. */
    public function recharge_pin(array $p) {
        $valid = StandardVtuNgTools::validate('recharge-pin', array(
            'network'  => $this->network($p['network_code'] ?? ''),
            'amount'   => (string)(isset($p['amount']) ? (int)round((float)$p['amount']) : ''),
            'quantity' => (string)($p['quantity'] ?? ''),
        ));
        if (empty($valid['ok'])) return $valid;

        $res = $this->purchase('/recharge-pin', $valid['body'], $p);
        return $this->require_pins_or_processing($res, array(
            'network'    => $valid['body']['network'],
            'face_value' => $valid['body']['amount'],
            'quantity'   => $valid['body']['quantity'],
        ));
    }

    /** POST /data-pin — data PIN / voucher printing. */
    public function data_pin(array $p) {
        $valid = StandardVtuNgTools::validate('data-pin', array(
            'network'       => $this->network($p['network_code'] ?? ''),
            'plan_code'     => (string)($p['plan_code'] ?? $p['variation_code'] ?? ''),
            'quantity'      => (string)($p['quantity'] ?? ''),
            'business_name' => (string)($p['business_name'] ?? ''),
        ));
        if (empty($valid['ok'])) return $valid;

        $res = $this->purchase('/data-pin', $valid['body'], $p);
        $meta = array(
            'network'   => $valid['body']['network'],
            'plan_code' => $valid['body']['plan_code'],
            'quantity'  => $valid['body']['quantity'],
        );
        if (isset($valid['body']['business_name'])) {
            $meta['business_name'] = $valid['body']['business_name'];
        }
        return $this->require_pins_or_processing($res, $meta);
    }

    /** POST /bulk-sms — send SMS to up to 500 recipients. */
    public function bulk_sms(array $p) {
        $valid = StandardVtuNgTools::validate('bulk-sms', array(
            'sender_name' => (string)($p['sender_name'] ?? ''),
            'recipients'  => (string)($p['recipients'] ?? ''),
            'message'     => (string)($p['message'] ?? ''),
            'subject'     => (string)($p['subject'] ?? ''),
        ));
        if (empty($valid['ok'])) return $valid;

        $res = $this->purchase('/bulk-sms', $valid['body'], $p);
        if (!empty($res['ok'])) {
            $res['detail']['extra'] = array_merge(
                array(
                    'sender_name' => $valid['body']['sender_name'],
                ),
                isset($valid['body']['subject']) ? array('subject' => $valid['body']['subject']) : array(),
                $res['detail']['extra'] ?? array()
            );
        }
        return $res;
    }

    /** POST /smm — social media engagement order. */
    public function smm(array $p) {
        $raw_platform = strtoupper(trim((string)($p['platform'] ?? $p['network_code'] ?? '')));
        $platform = isset(self::$smm_platforms[$raw_platform])
            ? self::$smm_platforms[$raw_platform] : strtolower($raw_platform);
        $service = strtolower(trim((string)($p['service'] ?? $p['variation_code'] ?? '')));

        $valid = StandardVtuNgTools::validate('smm', array(
            'platform' => $platform,
            'service'  => $service,
            'link'     => (string)($p['link'] ?? ''),
            'quantity' => (string)($p['quantity'] ?? ''),
        ));
        if (empty($valid['ok'])) return $valid;

        $res = $this->purchase('/smm', $valid['body'], $p);
        if (!empty($res['ok'])) {
            $res['detail']['extra'] = array_merge(
                $valid['body'],
                $res['detail']['extra'] ?? array()
            );
        }
        return $res;
    }

    /** POST /betting — fund a sportsbook betting wallet. */
    public function betting(array $p) {
        $valid = StandardVtuNgTools::validate('betting', array(
            'provider'    => strtolower(trim((string)($p['provider'] ?? $p['network_code'] ?? ''))),
            'customer_id' => (string)($p['customer_id'] ?? ''),
            'amount'      => (string)(isset($p['amount']) ? rtrim(rtrim(number_format((float)$p['amount'], 2, '.', ''), '0'), '.') : ''),
        ));
        if (empty($valid['ok'])) return $valid;

        $res = $this->purchase('/betting', $valid['body'], $p);
        if (!empty($res['ok'])) {
            $res['detail']['extra'] = array_merge(
                array(
                    'provider'    => $valid['body']['provider'],
                    'customer_id' => $valid['body']['customer_id'],
                ),
                $res['detail']['extra'] ?? array()
            );
        }
        return $res;
    }

    /** POST /virtual-card — create a USD (virtual) or NGN (naira) virtual card. */
    public function virtual_card(array $p) {
        $raw_type = strtoupper(trim((string)($p['card_type'] ?? $p['network_code'] ?? '')));
        $card_type = isset(self::$card_types[$raw_type])
            ? self::$card_types[$raw_type] : strtolower($raw_type);
        $funding = $p['initial_funding'] ?? $p['amount'] ?? '';
        $valid = StandardVtuNgTools::validate('virtual-card', array(
            'card_type'       => $card_type,
            'card_holder'     => (string)($p['card_holder'] ?? ''),
            'initial_funding' => is_numeric($funding) ? rtrim(rtrim(number_format((float)$funding, 2, '.', ''), '0'), '.') : (string)$funding,
        ));
        if (empty($valid['ok'])) return $valid;

        $res = $this->purchase('/virtual-card', $valid['body'], $p);
        if (!empty($res['ok'])) {
            $extra = $res['detail']['extra'] ?? array();
            if ($res['status'] === 'SUCCESSFUL' && empty($extra['card_ref']) && empty($extra['masked_pan'])) {
                $res['status'] = 'PROCESSING';
                $extra['card_pending'] = true;
            }
            $res['detail']['extra'] = array_merge(
                array(
                    'card_holder'     => $valid['body']['card_holder'],
                    'requested_type'  => $valid['body']['card_type'],
                    'initial_funding' => $valid['body']['initial_funding'],
                ),
                $extra
            );
            if (empty($res['detail']['token'])) {
                $summary = trim((string)($extra['masked_pan'] ?? $extra['card_ref'] ?? ''));
                if ($summary !== '') {
                    $res['detail']['token'] = $this->clip_token($summary);
                }
            }
        }
        return $res;
    }

    /* ------------------------------ lookups ------------------------------ */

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

        $out = array('ok' => true, 'status' => $status, 'reference' => $reference);
        if ($status === 'SUCCESSFUL') {
            $detail = $this->extract_detail($row);
            if ($detail) $out['detail'] = $detail;
        }
        if (isset($row['failure_reason']) && is_string($row['failure_reason']) && $row['failure_reason'] !== '') {
            $out['failure_reason'] = $row['failure_reason'];
        }
        return $out;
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

    /**
     * Service types this adapter can pull a price list for.
     *
     * DATA only was the gap: a bouquet list the vendor publishes next to its
     * data plans was never asked for, so a cable provider present in the panel
     * could sync cleanly and still show nothing. Both are price lists of the
     * same `GET /plans` document, so both are asked for now. Everything else
     * the vendor sells (PINs, SMS, SMM, betting, cards, electricity) has no
     * price list and arrives through catalogue_networks() as `variable`.
     */
    public static function catalogue_types() { return array('DATA', 'CABLE'); }

    /**
     * Variations (data bundles, cable bouquets) for one of our network codes.
     *
     * One unfiltered `GET /plans` call and a local filter, deliberately: the
     * vendor's `?network=` filter only accepts the four telecom networks, so a
     * filtered call could never reveal a plan group it did not already know
     * about — the exact way a brand the panel had no row for stayed invisible.
     * Every row whose network matches is returned, whatever its plan family
     * (SME, gifting, corporate), because the purchase path takes its
     * `plan_code` back verbatim.
     *
     * @return array{ok:bool,variations?:array,service_id?:string,error?:string}
     */
    public function variations($network_code) {
        $network = $this->network($network_code);
        $res = $this->plans();
        if (empty($res['ok'])) return $res;

        $out = array();
        foreach ((array)$res['data'] as $row) {
            if (!is_array($row)) continue;
            if ($this->word($row['network'] ?? $network) !== $network) continue;
            $code = $row['plan_code'] ?? ($row['code'] ?? null);
            if (!is_scalar($code) || trim((string)$code) === '') continue;
            $out[] = array(
                'variation_code' => (string)$code,
                'name'           => $this->variation_name($row, $network, (string)$code),
                'amount'         => isset($row['price']) && is_numeric($row['price']) ? (string)$row['price'] : null,
                'validity'       => $row['validity'] ?? null,
                'product_type'   => $row['plan_type'] ?? null,
                'fixed_price'    => true,
            );
        }
        return array('ok' => true, 'service_id' => $network, 'variations' => $out);
    }

    /**
     * Every network this provider's catalogue needs.
     *
     * The sync used to ask only about networks that already had a row here and
     * were switched on, so a plan group or service the vendor published — new
     * or long-standing — was never requested and never reported. This walks the
     * vendor's own documents instead:
     *
     *   - `GET /plans` grouped by its `network` word → DATA (MTN-DATA) or, for a
     *     cable brand, CABLE (DSTV, SHOWMAX). An unknown word keeps its own
     *     spelling, so `smile` becomes SMILE-DATA and `network('SMILE-DATA')`
     *     round-trips the word the vendor expects back.
     *   - StandardVtuNgTools::catalogue_networks() → the PIN / SMS / SMM /
     *     betting / card / exam services that have no price list, as `variable`.
     *   - the discos this adapter can actually address, as `variable`
     *     electricity networks. A disco with no vendor name here is not
     *     invented: paying the wrong disco is worse than a clear error.
     *
     * @return array list of {code, name, service_type} (+ variable => true)
     */
    public function catalogue_networks() {
        $out = array();
        $grouped = $this->published_plan_groups();
        if (!$grouped) {
            // The plan list was unreadable: still report the networks this
            // adapter documents, so a provider with a flaky API is not
            // mistaken for a provider with nothing to sell.
            foreach (self::$data_networks as $word) $grouped[$word] = array();
            foreach ($this->cable_words as $word) $grouped[$word] = array();
        }
        foreach ($grouped as $word => $rows) {
            $type = $this->plan_service_type($word);
            $out[] = array(
                'code'         => $this->plan_code($word, $type),
                'name'         => $this->plan_label($word, $type),
                'service_type' => $type,
            );
        }
        // Airtime is variable-amount as well: the network rows are core
        // catalogue, but a provider whose airtime row was pruned (or a new
        // telecom the vendor adds) must be recoverable by a sync.
        foreach (self::$data_networks as $word) {
            $out[] = array(
                'code'         => strtoupper($word),
                'name'         => isset(self::$network_labels[$word]) ? self::$network_labels[$word] : strtoupper($word),
                'service_type' => 'AIRTIME',
                'variable'     => true,
            );
        }
        foreach (StandardVtuNgTools::catalogue_networks() as $row) $out[] = $row;
        // An exam body named in retry_policy is new to this build: report it as
        // a variable EXAM_PIN network so it can be priced instead of waiting
        // for a code change.
        foreach ($this->exam_words as $word) {
            if (isset(self::$exam_types[strtoupper($word)])) continue;
            $out[] = array(
                'code'         => strtoupper($word),
                'name'         => strtoupper($word),
                'service_type' => 'EXAM_PIN',
                'variable'     => true,
            );
        }
        foreach (array_keys($this->discos_map) as $code) {
            $out[] = array(
                'code'         => strtoupper((string)$code),
                'name'         => isset(self::$disco_labels[strtoupper((string)$code)])
                                    ? self::$disco_labels[strtoupper((string)$code)]
                                    : ucwords(strtolower(str_replace('-', ' ', (string)$code))),
                'service_type' => 'ELECTRICITY',
                'variable'     => true,
            );
        }
        // A real price list wins over a placeholder for the same code.
        $unique = array();
        foreach ($out as $row) {
            $code = strtoupper((string)$row['code']);
            if ($code === '' || isset($unique[$code])) continue;
            $unique[$code] = $row;
        }
        return array_values($unique);
    }

    /** GET /plans grouped by the vendor's network word (empty when unreadable). */
    private function published_plan_groups() {
        $res = $this->plans();
        if (empty($res['ok']) || !is_array($res['data'] ?? null)) return array();
        $grouped = array();
        foreach ($res['data'] as $row) {
            if (!is_array($row)) continue;
            $word = $this->word($row['network'] ?? null);
            if ($word === '') continue;
            $grouped[$word][] = $row;
        }
        ksort($grouped);
        return $grouped;
    }

    /** DATA, CABLE or EXAM_PIN for one plan group. */
    private function plan_service_type($word) {
        $word = $this->word($word);
        if (in_array($word, $this->cable_words, true)) return 'CABLE';
        if (in_array($word, $this->exam_words, true)) return 'EXAM_PIN';
        return 'DATA';
    }

    /** Our catalogue code for a plan group; network() must round-trip the word. */
    private function plan_code($word, $type) {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '-', (string)$word));
        $code = trim($code, '-');
        if ($code === '') $code = 'PLAN';
        return $type === 'DATA' ? $code.'-DATA' : $code;
    }

    /** Human label for a plan group. */
    private function plan_label($word, $type) {
        $word = $this->word($word);
        $label = isset(self::$network_labels[$word]) ? self::$network_labels[$word]
            : ucwords(str_replace('-', ' ', $word));
        if ($type === 'DATA') return $label.' Data';
        return $label;
    }

    /** Vendor row → product name, preferring the vendor's own plan name. */
    private function variation_name(array $row, $network, $code) {
        foreach (array('name', 'plan_name', 'title', 'description') as $key) {
            if (isset($row[$key]) && is_scalar($row[$key]) && trim((string)$row[$key]) !== '') {
                $name = trim((string)$row[$key]);
                return mb_substr($name, 0, 128);
            }
        }
        $parts = array(strtoupper($network));
        if (!empty($row['data_size']) && is_scalar($row['data_size'])) $parts[] = (string)$row['data_size'];
        if (!empty($row['plan_type']) && is_scalar($row['plan_type'])) $parts[] = (string)$row['plan_type'];
        if (count($parts) === 1) $parts[] = (string)$code;
        return trim(implode(' ', $parts));
    }

    /**
     * GET /plans with optional network filter (omitting returns all plans).
     *
     * The unfiltered document is memoised: a sync asks variations() once per
     * active network, and re-downloading the whole plan list for each one is
     * both slow and a needless load on the vendor. A filtered call is not
     * cached — it is a different question with a different answer.
     */
    public function plans($network = null) {
        $query = array();
        $clean = $network !== null ? $this->network($network) : '';
        if ($clean !== '') $query['network'] = $clean;
        if ($clean !== '') return $this->read('plans', $query);
        if ($this->plans_document === null) $this->plans_document = $this->read('plans', $query);
        return $this->plans_document;
    }

    /** GET /profile — vendor account details. */
    public function profile() {
        return $this->read('profile');
    }

    /** GET /transactions — filtered and paginated vendor history. */
    public function transactions(array $filters = array()) {
        return $this->read('transactions', $filters);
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

    /** Read profile, transactions (with filters/pagination), or plans. */
    public function read($what, array $query = array()) {
        if ($what === 'profile') {
            $path = '/profile';
            $params = array();
        } elseif ($what === 'transactions') {
            $path = '/transactions';
            $params = $this->transaction_query($query);
        } elseif ($what === 'plans') {
            $path = '/plans';
            $params = array();
            if (!empty($query['network']) && is_scalar($query['network'])) {
                // A convenience filter the vendor documents for its four
                // telecom networks only — never the source of truth for what
                // exists. variations()/catalogue_networks() read the whole
                // document so a brand this list does not name is still found.
                $net = $this->network($query['network']);
                if (in_array($net, self::$data_networks, true)) {
                    $params['network'] = $net;
                }
            }
        } else {
            return $this->fail('Unknown request');
        }

        $res = $this->get($path, $params);
        if (isset($res['error'])) return $res;
        if ($res['code'] !== 200 || $this->word($res['data']['status'] ?? null) !== 'success'
                || !is_array($res['data']['data'] ?? null)) {
            return $this->fail($this->message($res['data'], 'Could not read from StandardVTU'), $res['code']);
        }
        $out = array('ok' => true, 'data' => $res['data']['data']);
        if (isset($res['data']['pagination']) && is_array($res['data']['pagination'])) {
            $out['pagination'] = $res['data']['pagination'];
        }
        return $out;
    }

    /* ------------------------------ internals ---------------------------- */

    private function transaction_query(array $q) {
        $params = array();
        $status = $this->word($q['status'] ?? null);
        if ($status !== '' && in_array($status, StandardVtuNgTools::transaction_statuses(), true)) {
            $params['status'] = $status;
        }
        $service = $this->word($q['service'] ?? null);
        if ($service !== '' && in_array($service, StandardVtuNgTools::transaction_services(), true)) {
            $params['service'] = $service;
        }
        if (isset($q['page']) && is_numeric($q['page']) && (int)$q['page'] >= 1) {
            $params['page'] = (int)$q['page'];
        }
        $raw_limit = isset($q['limit']) && is_numeric($q['limit']) ? (int)$q['limit'] : 0;
        $params['limit'] = $raw_limit > 0 ? min(100, $raw_limit) : 20;
        return $params;
    }

    private function purchase($path, array $body, array $p, $send_reference = true) {
        $key = $this->api_key();
        if ($key === '') return $this->no_key();
        $ours = (string)($p['reference'] ?? '');
        if ($send_reference && $ours !== '') $body['reference'] = $ours;

        try {
            // One attempt and no redirects: a repeated POST could buy twice.
            $res = $this->http->post($this->api_base.$path, json_encode($body),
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
        $url = $this->api_base.$path.($query ? '?'.http_build_query($query) : '');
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
        $detail = $this->extract_detail($data);
        if ($detail) $out['detail'] = $detail;
        return $out;
    }

    /** Extract token, units, PIN list, and structured metadata from a vendor reply. */
    private function extract_detail(array $data) {
        $detail = array();
        $extra = array();

        foreach (array('token', 'units') as $key) {
            if (!empty($data[$key]) && is_scalar($data[$key])) {
                $detail[$key] = $key === 'token' ? $this->clip_token((string)$data[$key]) : (string)$data[$key];
            }
        }

        foreach (array('pins', 'cards', 'epins') as $pin_key) {
            if (!empty($data[$pin_key]) && is_array($data[$pin_key])) {
                $pins = array();
                $formatted = array();
                foreach ($data[$pin_key] as $pin) {
                    if (is_array($pin) && !empty($pin['pin'])) {
                        $entry = array('pin' => (string)$pin['pin']);
                        if (!empty($pin['serial']) && is_scalar($pin['serial'])) {
                            $entry['serial'] = (string)$pin['serial'];
                        }
                        $pins[] = $entry;
                        $formatted[] = $entry['pin'].(isset($entry['serial']) ? ' ('.$entry['serial'].')' : '');
                    } elseif (is_scalar($pin) && trim((string)$pin) !== '') {
                        $pstr = trim((string)$pin);
                        $pins[] = array('pin' => $pstr);
                        $formatted[] = $pstr;
                    }
                }
                if ($pins) {
                    $extra['pins'] = $pins;
                    if (empty($detail['token'])) {
                        $detail['token'] = $this->join_tokens($formatted);
                    }
                }
                break;
            }
        }

        foreach (array(
            'network', 'plan_code', 'data_size', 'face_value', 'quantity',
            'recipient_count', 'message_pages', 'platform', 'service',
            'provider', 'customer_id', 'amount_funded', 'surcharge',
            'card_ref', 'card_type', 'masked_pan', 'expiry',
            'initial_funding', 'creation_fee', 'amount_charged', 'balance_after',
            'phone', 'smartcard_number', 'meter_number', 'disco',
        ) as $meta_key) {
            if (array_key_exists($meta_key, $data) && $data[$meta_key] !== null && is_scalar($data[$meta_key]) && $data[$meta_key] !== '') {
                $extra[$meta_key] = $data[$meta_key];
            }
        }

        if ($extra) $detail['extra'] = $extra;
        return $detail;
    }

    private function require_pins_or_processing(array $res, array $meta) {
        if (!empty($res['ok'])) {
            $extra = array_merge($meta, $res['detail']['extra'] ?? array());
            if ($res['status'] === 'SUCCESSFUL' && empty($extra['pins']) && empty($res['detail']['token'])) {
                $res['status'] = 'PROCESSING';
                $extra['pins_pending'] = true;
                $extra['vendor_status'] = 'success';
            }
            $res['detail']['extra'] = $extra;
        }
        return $res;
    }

    private function join_tokens(array $items) {
        $joined = implode('; ', $items);
        if (strlen($joined) <= self::TOKEN_MAX_LEN) return $joined;
        $kept = array();
        $len = 0;
        foreach ($items as $item) {
            $add = ($kept ? 2 : 0) + strlen($item);
            if ($len + $add > self::TOKEN_MAX_LEN - 4) break;
            $kept[] = $item;
            $len += $add;
        }
        return $kept ? implode('; ', $kept).' ...' : substr($joined, 0, self::TOKEN_MAX_LEN);
    }

    private function clip_token($value) {
        return strlen($value) <= self::TOKEN_MAX_LEN ? $value : substr($value, 0, self::TOKEN_MAX_LEN);
    }

    /** Outcome unknown: keep the charge, never auto-refund. */
    private function unconfirmed($ours, array $data = array()) {
        return $this->result('PROCESSING', $data, $ours);
    }

    /** Data/PIN networks are stored as MTN-DATA / MTN-RPIN / MTN-DPIN; vendor wants "mtn". */
    private function network($code) {
        return strtolower(preg_replace('/-(DATA|RPIN|DPIN)$/i', '', (string)$code));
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

    /**
     * The secret exactly as it must go on the wire — never logged.
     *
     * `provider_api_key()` strips what a paste drags in (`Authorization:`,
     * `Token `/`Bearer `, quotes, wrapping whitespace). Before this only a
     * literal "Token " prefix was removed, so the most common paste — the
     * whole header line from the vendor dashboard — was sent verbatim and the
     * vendor answered "Invalid API secret key" about a key that was correct.
     */
    private function api_key() {
        $ci =& get_instance();
        $key = ProviderKey::from_row($ci, $this->provider);
        return $key === null ? '' : $key;
    }

    /**
     * Documented API version suffixes, and the one this row currently uses.
     *
     * StandardVTU ships both spellings (`/api` in every example, `/api/v1` in
     * the switcher), and a key issued for one is rejected by the other with
     * exactly "Invalid API secret key" — indistinguishable, to an operator,
     * from a wrong key. The connection probe tries the others before telling
     * anyone their key is bad.
     */
    public static function api_version_suffixes() { return array('v1', 'v2'); }

    /** '' for the documented `/api`, else 'v1'/'v2'. */
    public function api_version() {
        $base = $this->api_base;
        if (substr($base, -3) === '/v1') return 'v1';
        if (substr($base, -3) === '/v2') return 'v2';
        return '';
    }
}
