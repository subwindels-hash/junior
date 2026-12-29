<?php
use PHPUnit\Framework\TestCase;

/** standardvtu.com.ng electricity, driven by a scripted HTTP double. */
class StandardVtuNgAdapterTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $root = dirname(dirname(__DIR__));
        if (!defined('BASEPATH')) define('BASEPATH', $root.'/system/');
        if (!function_exists('get_instance')) {
            eval('function &get_instance() { return $GLOBALS["__fake_ci"]; }');
        }
        if (!function_exists('log_message')) eval('function log_message($l,$m){}');
        require_once $root.'/application/libraries/StandardVtuNgAdapter.php';
    }

    private function adapter($code, $body, &$http = null, $retry_policy = null)
    {
        $http = new class($code, $body) {
            public $calls = array();
            private $reply;
            public function __construct($code, $body) {
                $this->reply = array('http_code' => $code,
                    'body' => is_array($body) ? json_encode($body) : $body);
            }
            public function post($url, $data, $headers, $options = array()) {
                $this->calls[] = compact('url', 'data', 'headers', 'options');
                return $this->reply;
            }
            public function get($url, $headers, $options = array()) {
                $this->calls[] = compact('url', 'headers', 'options');
                return $this->reply;
            }
        };
        $GLOBALS['__fake_ci'] = (object)array('encryptionservice' => new class {
            public function open($v) { return $v; }
        });
        return new StandardVtuNgAdapter((object)array(
            'api_key_encrypted' => 'secret', 'retry_policy' => $retry_policy, 'timeout_ms' => 15000), $http);
    }

    private function payload($disco = 'IKEDC')
    {
        return array('disco_code' => $disco, 'meter' => '04270054321', 'meter_type' => 'PREPAID',
            'amount' => '4000.00000000', 'phone' => '08031230000', 'reference' => 'ELE_001');
    }

    public function testSuccessfulPaymentMatchesDocumentedExample()
    {
        $res = $this->adapter(200, array('status' => 'success', 'reference' => 'VTU_ELE_4F812D3',
            'amount_charged' => 3920.00, 'token' => '2468-1357-9012-8642', 'units' => '65.42 kWh'), $http)
            ->electricity($this->payload());

        $this->assertTrue($res['ok']);
        $this->assertSame('SUCCESSFUL', $res['status']);
        $this->assertSame('VTU_ELE_4F812D3', $res['reference']);
        $this->assertSame('2468-1357-9012-8642', $res['detail']['token']);
        $this->assertSame('3920', $res['cost']);

        $call = $http->calls[0];
        $this->assertSame('https://standardvtu.com.ng/api/electricity', $call['url']);
        $this->assertContains('Authorization: Token secret', $call['headers']);
        $this->assertSame(0, $call['options']['max_retries']);
        $sent = json_decode($call['data'], true);
        $this->assertSame('ikeja', $sent['disco']);
        $this->assertSame('prepaid', $sent['meter_type']);
        $this->assertSame('ELE_001', $sent['reference']);
    }

    public function testClearRejectionsFail()
    {
        foreach (array(array(200, array('status' => 'error')), array(401, array()),
                       array(422, array('message' => 'Bad meter'))) as $case) {
            $this->assertFalse($this->adapter($case[0], $case[1])->electricity($this->payload())['ok']);
        }
    }

    public function testUncertainOutcomesAreNeverReportedAsFailed()
    {
        foreach (array(array(0, null), array(500, ''), array(409, array()), array(302, ''),
                       array(200, '<html>'), array(200, array('status' => 'pending'))) as $case) {
            $res = $this->adapter($case[0], $case[1])->electricity($this->payload());
            $this->assertTrue($res['ok']);
            $this->assertSame('PROCESSING', $res['status']);
        }
    }

    public function testRefusedOrdersSendNothing()
    {
        $adapter = $this->adapter(200, array('status' => 'success'), $http);
        $this->assertFalse($adapter->electricity($this->payload('PHED'))['ok']);
        $this->assertFalse($adapter->education(array('exam_code' => 'JAMB', 'quantity' => 1))['ok']);
        $this->assertFalse($adapter->education(array('exam_code' => 'WAEC', 'quantity' => 11))['ok']);
        $this->assertCount(0, $http->calls);
    }

    public function testAirtimeDataAndCableRequests()
    {
        $adapter = $this->adapter(200, array('status' => 'success'), $http);
        $adapter->airtime(array('network_code' => 'MTN', 'amount' => '200', 'msisdn' => '08031230000'));
        $adapter->data(array('network_code' => 'MTN-DATA', 'variation_code' => 'MTN-1GB',
            'msisdn' => '08031230000', 'reference' => 'DATA_001'));
        $adapter->cable(array('provider_code' => 'GOTV', 'variation_code' => 'gotv-max',
            'smartcard' => '7040304050', 'phone' => '08031230000'));

        $this->assertSame('https://standardvtu.com.ng/api/airtime', $http->calls[0]['url']);
        $this->assertSame('mtn', json_decode($http->calls[1]['data'], true)['network']);
        $this->assertSame('MTN-1GB', json_decode($http->calls[1]['data'], true)['plan_code']);
        $this->assertSame('https://standardvtu.com.ng/api/cable-tv', $http->calls[2]['url']);
        $this->assertSame('gotv', json_decode($http->calls[2]['data'], true)['provider']);
    }

    public function testExamPinsAreSavedAndFitTheTokenColumn()
    {
        $pins = array();
        for ($i = 0; $i < 4; $i++) $pins[] = array('serial' => 'WAEC123456789'.$i, 'pin' => '12345678901'.$i);
        $res = $this->adapter(200, array('status' => 'success', 'pins' => $pins))
            ->education(array('exam_code' => 'WAEC', 'quantity' => 4, 'reference' => 'X'));
        $this->assertSame('SUCCESSFUL', $res['status']);
        $this->assertTrue(strlen($res['detail']['token']) <= 128);

        $empty = $this->adapter(200, array('status' => 'success'))
            ->education(array('exam_code' => 'WAEC', 'quantity' => 1));
        $this->assertSame('PROCESSING', $empty['status']);
    }

    public function testLostReplyKeepsOurReferenceForTheStatusCheck()
    {
        $res = $this->adapter(0, null)->electricity($this->payload());
        $this->assertSame('ELE_001', $res['reference']);
    }

    public function testStatusOnlySettlesTheReferenceAskedFor()
    {
        $reply = function ($status) {
            return array('status' => 'success',
                'data' => array('reference' => 'VTU_1', 'transaction_status' => $status));
        };
        foreach (array('successful' => 'SUCCESSFUL', 'failed' => 'FAILED',
                       'reversed' => 'FAILED', 'pending' => 'PROCESSING') as $raw => $expected) {
            $this->assertSame($expected, $this->adapter(200, $reply($raw))->status('VTU_1')['status']);
        }
        $this->assertFalse($this->adapter(200, $reply('failed'))->status('OTHER')['ok']);
        $this->assertFalse($this->adapter(404, array('status' => 'error'))->status('VTU_1')['ok']);
    }

    public function testBalanceAndDataPlans()
    {
        $res = $this->adapter(200, array('status' => 'success',
            'data' => array('wallet_balance' => 18500.50, 'currency' => 'NGN')))->balance();
        $this->assertSame('18500.5', $res['balance']);

        $res = $this->adapter(200, array('status' => 'success', 'data' => array(array(
            'network' => 'MTN', 'plan_code' => 'MTN-1GB', 'data_size' => '1 GB',
            'plan_type' => 'MONTHLY', 'price' => 280.00, 'validity' => '30 Days'))), $http)
            ->variations('MTN-DATA');
        $this->assertSame('MTN-1GB', $res['variations'][0]['variation_code']);
        $this->assertSame('280', $res['variations'][0]['amount']);
        $this->assertSame('MTN 1 GB MONTHLY', $res['variations'][0]['name']);
        // One unfiltered document: the vendor's ?network= filter only accepts
        // the four telecom networks, so asking for one plan group can never
        // reveal a group nobody had a row for.
        $this->assertSame('https://standardvtu.com.ng/api/plans', $http->calls[0]['url']);
    }

    /* ------------------- every service, not a known list ------------------ */

    /**
     * The gap: the sync only ever asked about DATA networks that already had a
     * row and were switched on, so a plan group the vendor published for a
     * brand the panel did not carry — and the bouquet list published next to
     * it — was never requested and never reported.
     */
    public function testDiscoveryReadsThePlanListRatherThanAKnownNetworkList()
    {
        $adapter = $this->adapter(200, array('status' => 'success', 'data' => array(
            array('network' => 'MTN', 'plan_code' => 'MTN-1GB', 'data_size' => '1 GB', 'price' => 280),
            array('network' => 'smile', 'plan_code' => 'SMILE-10GB', 'data_size' => '10 GB', 'price' => 2500),
            array('network' => 'dstv', 'plan_code' => 'dstv-padi', 'name' => 'DStv Padi', 'price' => 2150),
            array('network' => 'showmax', 'plan_code' => 'showmax-mobile', 'name' => 'Showmax Mobile', 'price' => 1200),
        )), $http);

        $by_code = array();
        foreach ($adapter->catalogue_networks() as $n) $by_code[$n['code']] = $n;

        // A brand the panel has no row for is discovered, and its code
        // round-trips the word the vendor expects back.
        $this->assertArrayHasKey('SMILE-DATA', $by_code);
        $this->assertSame('DATA', $by_code['SMILE-DATA']['service_type']);
        $this->assertSame('Smile Data', $by_code['SMILE-DATA']['name']);

        // Bouquets are a CABLE price list, addressed by brand.
        $this->assertSame('CABLE', $by_code['DSTV']['service_type']);
        $this->assertSame('CABLE', $by_code['SHOWMAX']['service_type']);
        $this->assertSame('Showmax', $by_code['SHOWMAX']['name']);

        // The known telecom still arrives as its panel code.
        $this->assertArrayHasKey('MTN-DATA', $by_code);
        $this->assertSame('DATA', $by_code['MTN-DATA']['service_type']);
    }

    /** The whole plan list is fetched once, however many networks ask for it. */
    public function testThePlanListIsFetchedOncePerSync()
    {
        $adapter = $this->adapter(200, array('status' => 'success', 'data' => array(
            array('network' => 'MTN', 'plan_code' => 'MTN-1GB', 'data_size' => '1 GB', 'price' => 280),
            array('network' => 'GLO', 'plan_code' => 'GLO-1GB', 'data_size' => '1 GB', 'price' => 270),
        )), $http);

        $adapter->catalogue_networks();
        $adapter->variations('MTN-DATA');
        $adapter->variations('GLO-DATA');

        $this->assertCount(1, $http->calls, 'one document, not one call per network');
        $this->assertSame('https://standardvtu.com.ng/api/plans', $http->calls[0]['url']);
    }

    /** A bouquet row is named by the vendor, not recomposed from data fields. */
    public function testCableBouquetsKeepTheirPublishedNames()
    {
        $res = $this->adapter(200, array('status' => 'success', 'data' => array(
            array('network' => 'DSTV', 'plan_code' => 'dstv-compact', 'name' => 'DStv Compact', 'price' => 7900),
            array('network' => 'MTN', 'plan_code' => 'MTN-1GB', 'price' => 280),
        )))->variations('DSTV');
        $this->assertTrue($res['ok']);
        $this->assertCount(1, $res['variations']);
        $this->assertSame('DStv Compact', $res['variations'][0]['name']);
        $this->assertSame('dstv-compact', $res['variations'][0]['variation_code']);
    }

    /** Every service without a price list is reported, so none can be absent. */
    public function testDiscoveryReportsTheServicesThatHaveNoPriceList()
    {
        $adapter = $this->adapter(200, array('status' => 'success', 'data' => array()));
        $by_code = array();
        foreach ($adapter->catalogue_networks() as $n) $by_code[$n['code']] = $n;

        foreach (array('MTN' => 'AIRTIME', 'GLO' => 'AIRTIME',
                       'MTN-RPIN' => 'RECHARGE_PIN', 'GLO-DPIN' => 'DATA_PIN',
                       'BULK-SMS' => 'BULK_SMS', 'SVT-IG' => 'SMM', 'BET9JA' => 'BETTING',
                       'VCARD-USD' => 'VIRTUAL_CARD', 'NABTEB' => 'EXAM_PIN',
                       'IKEDC' => 'ELECTRICITY', 'EKEDC' => 'ELECTRICITY') as $code => $type) {
            $this->assertArrayHasKey($code, $by_code, $code.' must be reported');
            $this->assertSame($type, $by_code[$code]['service_type']);
            $this->assertTrue(!empty($by_code[$code]['variable']),
                $code.' has no price list, so the sync must create it as a variable row');
        }
        $this->assertSame('NABTEB', $by_code['NABTEB']['name']);
    }

    /** An unreadable plan list must not look like a provider with one network. */
    public function testAnUnreadablePlanListStillReportsTheDocumentedNetworks()
    {
        $adapter = $this->adapter(500, array('status' => 'error', 'message' => 'down'));
        $codes = array();
        foreach ($adapter->catalogue_networks() as $n) $codes[] = $n['code'];
        foreach (array('MTN-DATA', 'GLO-DATA', 'AIRTEL-DATA', '9MOBILE-DATA',
                       'DSTV', 'GOTV', 'STARTIMES', 'BULK-SMS', 'IKEDC') as $code) {
            $this->assertContains($code, $codes, $code.' is documented and must survive a failed call');
        }
    }

    /**
     * The URL field decides the version, so `www.` must not silently drop the
     * operator back to /api — where a v1 key is rejected as invalid.
     */
    public function testTheApiUrlPinsTheVersionEvenWithWww()
    {
        foreach (array('https://standardvtu.com.ng/api/v1'         => 'https://standardvtu.com.ng/api/v1',
                       'https://www.standardvtu.com.ng/api/v1/'    => 'https://standardvtu.com.ng/api/v1',
                       'https://WWW.StandardVTU.com.ng/api/v2'     => 'https://standardvtu.com.ng/api/v2',
                       'https://standardvtu.com.ng/api/'           => 'https://standardvtu.com.ng/api',
                       'https://standardvtu.com.ng'                => 'https://standardvtu.com.ng/api') as $typed => $expected) {
            $adapter = new StandardVtuNgAdapter((object)array(
                'api_key_encrypted' => 'secret', 'retry_policy' => null,
                'timeout_ms' => 15000, 'api_url' => $typed,
            ), new class { public function get($u, $h, $o = array()) { return array('http_code' => 200, 'body' => '{}'); } });
            $this->assertSame($expected, $adapter->base_url(), $typed);
        }
    }

    /** A cable brand the vendor adds later can be named without a code change. */
    public function testRetryPolicyCanNameNewCableBrandsAndExamBodies()
    {
        $policy = json_encode(array('standardvtu_ng' => array(
            'cable_networks' => array('Zambezi'),
            'exam_networks'  => array('jamb'),
            'disco_ids'      => array('PHED' => 'ph'),
        )));
        $adapter = $this->adapter(200, array('status' => 'success', 'data' => array(
            array('network' => 'zambezi', 'plan_code' => 'zam-1', 'price' => 500),
        )), $http, $policy);

        $by_code = array();
        foreach ($adapter->catalogue_networks() as $n) $by_code[$n['code']] = $n;
        $this->assertSame('CABLE', $by_code['ZAMBEZI']['service_type']);
        $this->assertSame('EXAM_PIN', $by_code['JAMB']['service_type']);
        $this->assertSame('ELECTRICITY', $by_code['PHED']['service_type']);
    }

    public function testMeterValidation()
    {
        $res = $this->adapter(200, array('customer_name' => 'ADA OKAFOR'), $http)
            ->verify($this->payload());
        $this->assertSame('ADA OKAFOR', $res['name']);
        $this->assertSame('https://standardvtu.com.ng/api/electricity/validate?disco=ikeja'
            .'&meter_number=04270054321&meter_type=prepaid', $http->calls[0]['url']);
    }

    public function testToolOrdersAreValidatedAndSentOnce()
    {
        $res = $this->adapter(200, array('status' => 'success', 'reference' => 'VTU_BET_1'), $http)
            ->order('betting', array('provider' => 'bet9ja', 'customer_id' => 'U1', 'amount' => '5000',
                'injected' => 'x'), 'SVT-1');
        $this->assertSame('SUCCESSFUL', $res['status']);
        $this->assertSame('https://standardvtu.com.ng/api/betting', $http->calls[0]['url']);
        $this->assertSame('{"provider":"bet9ja","customer_id":"U1","amount":5000,"reference":"SVT-1"}',
            str_replace('5000.0', '5000', $http->calls[0]['data']));
        $this->assertSame(0, $http->calls[0]['options']['max_retries']);
    }

    public function testEveryToolServiceAcceptsItsDocumentedExample()
    {
        $examples = array(
            'recharge-pin' => array('network' => 'mtn', 'amount' => '100', 'quantity' => '2'),
            'data-pin'     => array('network' => 'mtn', 'plan_code' => 'MTN-1GB', 'quantity' => '1'),
            'exam-pin'     => array('exam_type' => 'waec', 'quantity' => '2', 'phone' => '08031230000'),
            'bulk-sms'     => array('sender_name' => 'MYBRAND', 'recipients' => '08031230000, 08031230001', 'message' => 'Hi'),
            'smm'          => array('platform' => 'instagram', 'service' => 'followers',
                'link' => 'https://instagram.com/myprofile', 'quantity' => '100'),
            'betting'      => array('provider' => 'bet9ja', 'customer_id' => 'BET9JA_USER123', 'amount' => '5000'),
            'virtual-card' => array('card_type' => 'virtual', 'card_holder' => 'John Doe', 'initial_funding' => '10000'),
            'transfer'     => array('recipient' => 'janedoe', 'amount' => '5000'),
        );
        $this->assertSame(array_keys($examples), array_keys(StandardVtuNgTools::services()));
        foreach ($examples as $service => $input) {
            $this->assertTrue(StandardVtuNgTools::validate($service, $input)['ok']);
        }
    }

    public function testBadToolOrdersSendNothing()
    {
        $adapter = $this->adapter(200, array('status' => 'success'), $http);
        foreach (array(
            array('transfer', array('recipient' => 'janedoe', 'amount' => '-5')),
            array('betting', array('provider' => 'other', 'customer_id' => 'U1', 'amount' => '500')),
            array('bulk-sms', array('sender_name' => 'AB', 'recipients' => 'abc', 'message' => 'Hi')),
            array('balance', array()),
        ) as $case) {
            $this->assertFalse($adapter->order($case[0], $case[1], 'SVT-1')['ok']);
        }
        $this->assertCount(0, $http->calls);
    }

    public function testApiVersionIsAllowListedAndNewDiscosMap()
    {
        $this->adapter(200, array('status' => 'success'), $h1, json_encode(array('standardvtu_ng' => array('api_version' => 'v1'))))
            ->balance();
        $this->assertSame('https://standardvtu.com.ng/api/v1/balance', $h1->calls[0]['url']);

        $this->adapter(200, array('status' => 'success'), $h2, json_encode(array('standardvtu_ng' => array('api_version' => 'v2'))))
            ->balance();
        $this->assertSame('https://standardvtu.com.ng/api/v2/balance', $h2->calls[0]['url']);

        $this->adapter(200, array('status' => 'success'), $h3, json_encode(array('standardvtu_ng' => array('api_version' => 'evil/path'))))
            ->balance();
        $this->assertSame('https://standardvtu.com.ng/api/balance', $h3->calls[0]['url']);

        $this->adapter(200, array('status' => 'success'), $h4)->electricity($this->payload('IBEDC'));
        $this->adapter(200, array('status' => 'success'), $h5)->electricity($this->payload('KEDCO'));
        $this->assertSame('ibadan', json_decode($h4->calls[0]['data'], true)['disco']);
        $this->assertSame('kano', json_decode($h5->calls[0]['data'], true)['disco']);
    }

    public function testTenExamPinsStoreFullExtraAndClipLegacyToken()
    {
        $pins = array();
        for ($i = 0; $i < 10; $i++) $pins[] = array('serial' => 'NABTEB000'.$i, 'pin' => '98765432100'.$i);
        $res = $this->adapter(200, array('status' => 'success', 'pins' => $pins))
            ->education(array('exam_code' => 'NABTEB', 'quantity' => 10, 'phone' => '08031230000'));
        $this->assertSame('SUCCESSFUL', $res['status']);
        $this->assertLessThanOrEqual(128, strlen($res['detail']['token']));
        $this->assertCount(10, $res['detail']['extra']['pins']);
    }

    public function testExtendedCustomerMethodsAndPendingGuards()
    {
        $pins = array(array('serial' => 'S1', 'pin' => '111122223333'));

        $rpin = $this->adapter(200, array('status' => 'success', 'reference' => 'RP1', 'pins' => $pins), $h1)
            ->recharge_pin(array('network_code' => 'MTN-RPIN', 'amount' => 100, 'quantity' => 1, 'reference' => 'REF-RP'));
        $this->assertSame('SUCCESSFUL', $rpin['status']);
        $this->assertCount(1, $rpin['detail']['extra']['pins']);
        $this->assertSame('https://standardvtu.com.ng/api/recharge-pin', $h1->calls[0]['url']);

        $rpin_missing = $this->adapter(200, array('status' => 'success', 'reference' => 'RP2'))
            ->recharge_pin(array('network_code' => 'MTN-RPIN', 'amount' => 100, 'quantity' => 1, 'reference' => 'REF-RP2'));
        $this->assertSame('PROCESSING', $rpin_missing['status']);
        $this->assertTrue($rpin_missing['detail']['extra']['pins_pending']);

        $dpin = $this->adapter(200, array('status' => 'success', 'reference' => 'DP1', 'pins' => $pins), $h2)
            ->data_pin(array('network_code' => 'GLO-DPIN', 'plan_code' => 'glo-1gb', 'quantity' => 1, 'business_name' => 'Shop', 'reference' => 'REF-DP'));
        $this->assertSame('SUCCESSFUL', $dpin['status']);
        $this->assertSame('glo', json_decode($h2->calls[0]['data'], true)['network']);
        $this->assertSame('Shop', json_decode($h2->calls[0]['data'], true)['business_name']);

        $dpin_missing = $this->adapter(200, array('status' => 'success', 'reference' => 'DP2'))
            ->data_pin(array('network_code' => 'GLO-DPIN', 'plan_code' => 'glo-1gb', 'quantity' => 1, 'reference' => 'REF-DP2'));
        $this->assertSame('PROCESSING', $dpin_missing['status']);
        $this->assertTrue($dpin_missing['detail']['extra']['pins_pending']);

        $sms = $this->adapter(200, array('status' => 'success', 'reference' => 'SMS1'), $h3)
            ->bulk_sms(array('sender_name' => 'MYAPP', 'recipients' => '08031230000, 08031230001', 'message' => 'Hello', 'reference' => 'REF-SMS'));
        $this->assertSame('SUCCESSFUL', $sms['status']);
        $this->assertSame('https://standardvtu.com.ng/api/bulk-sms', $h3->calls[0]['url']);

        $smm = $this->adapter(200, array('status' => 'success', 'reference' => 'SMM1'), $h4)
            ->smm(array('network_code' => 'SVT-IG', 'variation_code' => 'followers', 'link' => 'https://instagram.com/test', 'quantity' => 100, 'reference' => 'REF-SMM'));
        $this->assertSame('SUCCESSFUL', $smm['status']);
        $this->assertSame('instagram', json_decode($h4->calls[0]['data'], true)['platform']);

        $bet = $this->adapter(200, array('status' => 'success', 'reference' => 'BET1'), $h5)
            ->betting(array('network_code' => 'BET9JA', 'customer_id' => 'USER1', 'amount' => '1500', 'reference' => 'REF-BET'));
        $this->assertSame('SUCCESSFUL', $bet['status']);
        $this->assertSame('bet9ja', json_decode($h5->calls[0]['data'], true)['provider']);

        $card = $this->adapter(200, array('status' => 'success', 'reference' => 'VC1', 'card_ref' => 'CARD-123', 'masked_pan' => '4111****1111', 'expiry' => '08/29'), $h6)
            ->virtual_card(array('card_type' => 'virtual', 'card_holder' => 'Ada Okafor', 'initial_funding' => '10000', 'reference' => 'REF-VC'));
        $this->assertSame('SUCCESSFUL', $card['status']);
        $this->assertSame('CARD-123', $card['detail']['extra']['card_ref']);

        $card_missing = $this->adapter(200, array('status' => 'success', 'reference' => 'VC2'))
            ->virtual_card(array('card_type' => 'naira', 'card_holder' => 'Ada Okafor', 'initial_funding' => '5000', 'reference' => 'REF-VC2'));
        $this->assertSame('PROCESSING', $card_missing['status']);
        $this->assertTrue($card_missing['detail']['extra']['card_pending']);
    }

    public function testProfilePlansAndFilteredTransactions()
    {
        $this->adapter(200, array('status' => 'success', 'data' => array('username' => 'ops')), $hp)->profile();
        $this->assertSame('https://standardvtu.com.ng/api/profile', $hp->calls[0]['url']);

        $this->adapter(200, array('status' => 'success', 'data' => array()), $hpl)->plans('mtn');
        $this->assertSame('https://standardvtu.com.ng/api/plans?network=mtn', $hpl->calls[0]['url']);

        $this->adapter(200, array('status' => 'success', 'data' => array()), $ht)
            ->read('transactions', array('status' => 'successful', 'service' => 'betting', 'page' => 2, 'limit' => 250));
        $this->assertSame(
            'https://standardvtu.com.ng/api/transactions?status=successful&service=betting&page=2&limit=100',
            $ht->calls[0]['url']
        );

        $this->adapter(200, array('status' => 'success', 'data' => array()), $ht2)
            ->read('transactions', array('status' => 'invalid', 'service' => 'bogus', 'page' => 0, 'limit' => 0));
        $this->assertSame('https://standardvtu.com.ng/api/transactions?limit=20', $ht2->calls[0]['url']);
    }

    public function testToolsHelpersEnforceTransferAdminOnlyAndSmsRules()
    {
        $services = StandardVtuNgTools::services();
        $this->assertTrue(!empty($services['transfer']['admin_only']));

        $parsed = StandardVtuNgTools::parse_recipients("0803 123 0000, 08031230000\n0805-123-0001");
        $this->assertTrue($parsed['ok']);
        $this->assertSame(2, $parsed['count']);
        $this->assertSame('08031230000,08051230001', $parsed['recipients']);

        $many = array();
        for ($i = 0; $i < 501; $i++) $many[] = '0803'.str_pad((string)$i, 7, '0', STR_PAD_LEFT);
        $this->assertFalse(StandardVtuNgTools::parse_recipients(implode(',', $many))['ok']);

        $this->assertSame(1, StandardVtuNgTools::sms_pages(str_repeat('a', 160)));
        $this->assertSame(2, StandardVtuNgTools::sms_pages(str_repeat('a', 161)));
        $this->assertSame(1, StandardVtuNgTools::sms_pages(str_repeat('é', 70)));
        $this->assertSame(2, StandardVtuNgTools::sms_pages(str_repeat('é', 71)));
    }
}
