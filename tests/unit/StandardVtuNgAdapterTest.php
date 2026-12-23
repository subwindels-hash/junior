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

    private function adapter($code, $body, &$http = null)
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
            'api_key_encrypted' => 'secret', 'retry_policy' => null, 'timeout_ms' => 15000), $http);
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
        $this->assertFalse($adapter->education(array('exam_code' => 'WAEC', 'quantity' => 5))['ok']);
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
        $this->assertSame('https://standardvtu.com.ng/api/plans?network=mtn', $http->calls[0]['url']);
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
}
