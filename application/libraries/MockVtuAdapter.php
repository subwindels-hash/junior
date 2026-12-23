<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once __DIR__.'/VtuProviderInterface.php';

/**
 * MockVtuAdapter — offline VTU provider for development and tests.
 *
 * Behaves like a well-mannered real provider: returns references, resolves
 * meter/smartcard names, and rejects rather than throws. Recognises a few
 * trigger values so failure paths can be exercised without network access:
 *
 *   recipient ending 0000  → provider rejection
 *   recipient ending 9999  → async PROCESSING
 */
class MockVtuAdapter implements VtuProviderInterface {

    /** Service types the mock publishes a price list for. */
    private static $catalogue_types = array('DATA', 'CABLE', 'EXAM_PIN');

    /**
     * A deterministic product list, so a MOCK provider can be synced offline
     * and the sync itself can be exercised without a vendor. Codes match the
     * seeded vtu_networks; unknown codes get two generic variations rather
     * than an error, so adding a network never breaks the demo sync.
     */
    private static $variations = array(
        'MTN-DATA' => array(
            array('mtn-500mb', 'MTN 500MB / 30 days', '350.00'),
            array('mtn-1gb',   'MTN 1GB / 30 days',   '700.00'),
        ),
        'GLO-DATA' => array(
            array('glo-1gb', 'Glo 1GB / 30 days', '550.00'),
        ),
        'AIRTEL-DATA' => array(
            array('airtel-1gb', 'Airtel 1GB / 30 days', '650.00'),
        ),
        '9MOBILE-DATA' => array(
            array('9mobile-1gb', '9mobile 1GB / 30 days', '600.00'),
        ),
        'DSTV' => array(
            array('dstv-padi',    'DStv Padi',    '2150.00'),
            array('dstv-compact', 'DStv Compact', '7900.00'),
        ),
        'GOTV' => array(
            array('gotv-smallie', 'GOtv Smallie', '1100.00'),
        ),
        'STARTIMES' => array(
            array('startimes-basic', 'StarTimes Basic', '1500.00'),
        ),
        'WAEC' => array(
            array('waec-pin', 'WAEC Result Checker PIN', '3500.00'),
        ),
        'NECO' => array(
            array('neco-pin', 'NECO Result Checker PIN', '2000.00'),
        ),
        'JAMB' => array(
            array('jamb-pin', 'JAMB Registration PIN', '4500.00'),
        ),
    );

    private $provider;

    public function __construct($provider = null) { $this->provider = $provider; }

    public function airtime(array $p)     { return $this->purchase($p, 'airtime'); }
    public function data(array $p)        { return $this->purchase($p, 'data'); }
    public function cable(array $p)       { return $this->purchase($p, 'cable'); }
    public function electricity(array $p) {
        $res = $this->purchase($p, 'electricity');
        if (!empty($res['ok'])) {
            $res['detail'] = array(
                'token' => sprintf('%04d-%04d-%04d-%04d',
                    rand(1000,9999), rand(1000,9999), rand(1000,9999), rand(1000,9999)),
                'units' => number_format((float)($p['amount'] ?? 0) / 50, 1).' kWh',
            );
        }
        return $res;
    }
    public function education(array $p) {
        $res = $this->purchase($p, 'education');
        if (!empty($res['ok'])) {
            $qty = max(1, (int)($p['quantity'] ?? 1));
            $pins = array();
            $tokens = array();
            for ($i = 1; $i <= $qty; $i++) {
                $pin = strtoupper(bin2hex(random_bytes(6)));
                $serial = 'MOCK'.str_pad((string)$i, 6, '0', STR_PAD_LEFT);
                $pins[] = array('serial' => $serial, 'pin' => $pin);
                $tokens[] = $pin;
            }
            $res['detail'] = array(
                'token' => substr(implode('; ', $tokens), 0, 128),
                'extra' => array('pins' => $pins, 'quantity' => $qty),
            );
        }
        return $res;
    }

    public function recharge_pin(array $p) {
        $res = $this->purchase($p, 'recharge_pin');
        if (!empty($res['ok'])) {
            $qty = max(1, (int)($p['quantity'] ?? 1));
            $pins = array();
            $tokens = array();
            for ($i = 1; $i <= $qty; $i++) {
                $pin = strtoupper(bin2hex(random_bytes(6)));
                $serial = 'RPIN'.str_pad((string)$i, 6, '0', STR_PAD_LEFT);
                $pins[] = array('serial' => $serial, 'pin' => $pin);
                $tokens[] = $pin;
            }
            $res['detail'] = array(
                'token' => substr(implode('; ', $tokens), 0, 128),
                'extra' => array('pins' => $pins, 'quantity' => $qty, 'face_value' => $p['amount'] ?? null),
            );
        }
        return $res;
    }

    public function data_pin(array $p) {
        $res = $this->purchase($p, 'data_pin');
        if (!empty($res['ok'])) {
            $qty = max(1, (int)($p['quantity'] ?? 1));
            $pins = array();
            $tokens = array();
            for ($i = 1; $i <= $qty; $i++) {
                $pin = strtoupper(bin2hex(random_bytes(6)));
                $serial = 'DPIN'.str_pad((string)$i, 6, '0', STR_PAD_LEFT);
                $pins[] = array('serial' => $serial, 'pin' => $pin);
                $tokens[] = $pin;
            }
            $res['detail'] = array(
                'token' => substr(implode('; ', $tokens), 0, 128),
                'extra' => array(
                    'pins'          => $pins,
                    'quantity'      => $qty,
                    'plan_code'     => $p['plan_code'] ?? $p['variation_code'] ?? null,
                    'business_name' => $p['business_name'] ?? null,
                ),
            );
        }
        return $res;
    }

    public function bulk_sms(array $p) {
        $recipients = (string)($p['recipients'] ?? '');
        if ($recipients !== '' && substr($recipients, -4) === '0000') {
            return array('ok' => false, 'error' => 'Provider declined the transaction');
        }
        $count = count(array_filter(array_map('trim', explode(',', $recipients)), 'strlen'));
        $res = array(
            'ok'        => true,
            'reference' => 'MOCK-BULK-SMS-'.strtoupper(bin2hex(random_bytes(4))),
            'detail'    => array('extra' => array(
                'sender_name'     => $p['sender_name'] ?? '',
                'recipient_count' => $count,
                'message_pages'   => $p['message_pages'] ?? 1,
            )),
        );
        if ($recipients !== '' && substr($recipients, -4) === '9999') {
            $res['status'] = 'PROCESSING';
        }
        return $res;
    }

    public function smm(array $p) {
        $link = (string)($p['link'] ?? '');
        if (strpos($link, 'fail.test') !== false) {
            return array('ok' => false, 'error' => 'Provider declined the transaction');
        }
        $res = array(
            'ok'        => true,
            'reference' => 'MOCK-SMM-'.strtoupper(bin2hex(random_bytes(4))),
            'detail'    => array('extra' => array(
                'platform' => $p['platform'] ?? '',
                'service'  => $p['service'] ?? '',
                'link'     => $link,
                'quantity' => (int)($p['quantity'] ?? 0),
            )),
        );
        if (strpos($link, 'pending.test') !== false) {
            $res['status'] = 'PROCESSING';
        }
        return $res;
    }

    public function betting(array $p) {
        $cid = (string)($p['customer_id'] ?? '');
        if ($cid !== '' && substr($cid, -4) === '0000') {
            return array('ok' => false, 'error' => 'Provider declined the transaction');
        }
        $res = array(
            'ok'        => true,
            'reference' => 'MOCK-BETTING-'.strtoupper(bin2hex(random_bytes(4))),
            'detail'    => array('extra' => array(
                'provider'      => $p['provider'] ?? '',
                'customer_id'   => $cid,
                'amount_funded' => (float)($p['amount'] ?? 0),
            )),
        );
        if ($cid !== '' && substr($cid, -4) === '9999') {
            $res['status'] = 'PROCESSING';
        }
        return $res;
    }

    public function virtual_card(array $p) {
        $holder = (string)($p['card_holder'] ?? '');
        if (stripos($holder, 'DECLINE') !== false) {
            return array('ok' => false, 'error' => 'Provider declined the transaction');
        }
        $ref = 'VCR-MOCK-'.strtoupper(bin2hex(random_bytes(4)));
        $res = array(
            'ok'        => true,
            'reference' => 'MOCK-VCARD-'.strtoupper(bin2hex(random_bytes(4))),
            'detail'    => array(
                'token' => '**** **** **** 4821',
                'extra' => array(
                    'card_ref'        => $ref,
                    'card_type'       => ($p['card_type'] ?? 'virtual') === 'naira' ? 'NGN Virtual' : 'USD Virtual',
                    'masked_pan'      => '**** **** **** 4821',
                    'expiry'          => '06/29',
                    'initial_funding' => (float)($p['initial_funding'] ?? $p['amount'] ?? 0),
                    'card_holder'     => $holder,
                ),
            ),
        );
        if (stripos($holder, 'PENDING') !== false) {
            $res['status'] = 'PROCESSING';
        }
        return $res;
    }

    public function verify(array $p) {
        $target = (string)($p['meter'] ?? $p['smartcard'] ?? '');
        if ($target === '' || substr($target, -4) === '0000') {
            return array('ok' => false, 'error' => 'Not found');
        }
        return array('ok' => true, 'name' => 'MOCK CUSTOMER', 'address' => '1 Test Road');
    }

    public function status($reference) {
        return array('ok' => true, 'status' => 'SUCCESSFUL', 'reference' => $reference);
    }

    public function balance() {
        return array('ok' => true, 'balance' => '100000.00', 'currency' => 'NGN');
    }

    /* ---------------------------- catalogue ------------------------------ */

    /** Service types this adapter can mirror into vtu_products. */
    public static function catalogue_types() { return self::$catalogue_types; }

    /**
     * Offline stand-in for a vendor's variation list. Never random: a sync is
     * idempotent and its results are assertable.
     *
     * @return array{ok:bool,variations:array,service_id:string}
     */
    public function variations($network_code) {
        $code = strtoupper((string)$network_code);
        $rows = isset(self::$variations[$code]) ? self::$variations[$code] : array(
            array('mock-basic',  'Mock Basic '.$code,  '500.00'),
            array('mock-premium', 'Mock Premium '.$code, '1500.00'),
        );

        $out = array();
        foreach ($rows as $row) {
            $out[] = array(
                'variation_code' => $row[0],
                'name'           => $row[1],
                'amount'         => number_format((float)$row[2], 8, '.', ''),
                'fixed_price'    => true,
            );
        }
        return array(
            'ok'         => true,
            'service_id' => strtolower($code),
            'variations' => $out,
        );
    }

    private function purchase(array $p, $kind) {
        $target = (string)($p['msisdn'] ?? $p['meter'] ?? $p['smartcard'] ?? '');
        if ($target !== '' && substr($target, -4) === '0000') {
            return array('ok' => false, 'error' => 'Provider declined the transaction');
        }
        $out = array(
            'ok'        => true,
            'reference' => 'MOCK-'.strtoupper($kind).'-'.strtoupper(bin2hex(random_bytes(4))),
        );
        if ($target !== '' && substr($target, -4) === '9999') {
            $out['status'] = 'PROCESSING';
        }
        return $out;
    }
}
