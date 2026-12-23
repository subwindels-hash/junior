<?php
use PHPUnit\Framework\TestCase;

/**
 * StandardVTU documentation-to-code parity (directive §2, §9, §12).
 *
 * StandardVtuNgAdapterTest pins StandardVTU's behaviour service by service.
 * This file pins the PARITY contract as a whole: every documented endpoint
 * is called with exactly the documented method, path and field names; the
 * undocumented base-URL variants resolve only through the allow-list; and
 * the customer/admin surfaces the directive requires (wallet transfer,
 * status re-check, history + admin filters) are wired to real routes.
 *
 * Live-credential verification cannot happen in a test: what is proven here
 * is that the code sends what the documentation describes and settles money
 * only on the provider's own answer.
 */
class StandardVtuParityTest extends TestCase
{
    private static $root;

    public static function setUpBeforeClass(): void
    {
        self::$root = dirname(dirname(__DIR__));
        if (!defined('BASEPATH')) define('BASEPATH', self::$root.'/system/');
        if (!function_exists('get_instance')) {
            eval('function &get_instance() { return $GLOBALS["__fake_ci"]; }');
        }
        if (!function_exists('log_message')) eval('function log_message($l,$m){}');
        require_once self::$root.'/application/libraries/StandardVtuNgAdapter.php';
    }

    private function adapter($code, $body, &$http = null, $extra = array())
    {
        $http = new class($code, $body) {
            public $calls = array();
            private $reply;
            public function __construct($code, $body) {
                $this->reply = array('http_code' => $code,
                    'body' => is_array($body) ? json_encode($body) : $body);
            }
            public function post($url, $data, $headers, $options = array()) {
                $this->calls[] = array('method' => 'POST', 'url' => $url, 'data' => $data,
                    'headers' => $headers, 'options' => $options);
                return $this->reply;
            }
            public function get($url, $headers, $options = array()) {
                $this->calls[] = array('method' => 'GET', 'url' => $url, 'data' => null,
                    'headers' => $headers, 'options' => $options);
                return $this->reply;
            }
        };
        $GLOBALS['__fake_ci'] = (object)array('encryptionservice' => new class {
            public function open($v) { return $v; }
        });
        $row = (object)array_merge(array(
            'api_key_encrypted' => 'secret', 'retry_policy' => null, 'timeout_ms' => 15000,
        ), $extra);
        return new StandardVtuNgAdapter($row, $http);
    }

    private function sent($http, $i = 0)
    {
        return json_decode((string)$http->calls[$i]['data'], true);
    }

    /* --------------------- documented request shapes --------------------- */

    public function testCableValidationUsesTheDocumentedQuery()
    {
        $res = $this->adapter(200, array('status' => 'success',
            'data' => array('customer_name' => 'ADA OKAFOR')), $http)
            ->verify(array('smartcard' => '7040304050', 'disco_code' => 'GOTV'));
        $this->assertTrue($res['ok']);
        $this->assertSame('ADA OKAFOR', $res['name']);
        $this->assertSame('GET', $http->calls[0]['method']);
        $this->assertSame('https://standardvtu.com.ng/api/cable-tv/validate'
            .'?provider=gotv&account_number=7040304050', $http->calls[0]['url']);
    }

    public function testElectricityValidationCarriesMeterType()
    {
        $this->adapter(200, array('customer_name' => 'ADA OKAFOR'), $http)
            ->verify(array('meter' => '04270054321', 'disco_code' => 'AEDC', 'meter_type' => 'POSTPAID'));
        $this->assertSame('https://standardvtu.com.ng/api/electricity/validate?disco=abuja'
            .'&meter_number=04270054321&meter_type=postpaid', $http->calls[0]['url']);
    }

    public function testExamPinSendsNoReferenceBecauseTheDocumentationHasNone()
    {
        $pins = array(array('serial' => 'S1', 'pin' => '123456789012'));
        $res = $this->adapter(200, array('status' => 'success', 'pins' => $pins), $http)
            ->education(array('exam_code' => 'NECO', 'quantity' => 1,
                'phone' => '08031230000', 'reference' => 'INTERNAL-ONLY'));
        $this->assertSame('SUCCESSFUL', $res['status']);
        $body = $this->sent($http);
        $this->assertSame(array('exam_type', 'quantity', 'phone'), array_keys($body));
        $this->assertSame('neco', $body['exam_type']);
    }

    public function testTransferToolSendsTheDocumentedShape()
    {
        $res = $this->adapter(200, array('status' => 'success', 'reference' => 'VTU_TRF_1'), $http)
            ->order('transfer', array('recipient' => 'janedoe', 'amount' => '5000',
                'narration' => 'Payment for services'), 'SVT-REF');
        $this->assertSame('SUCCESSFUL', $res['status']);
        $this->assertSame('https://standardvtu.com.ng/api/transfer', $http->calls[0]['url']);
        $body = $this->sent($http);
        $this->assertSame('janedoe', $body['recipient']);
        $this->assertSame('Payment for services', $body['narration']);
        $this->assertSame('SVT-REF', $body['reference']);
    }

    public function testExtendedCustomerMethodsMapPanelCodesToVendorCodes()
    {
        $pins = array(array('serial' => 'S1', 'pin' => '111122223333'));

        // Data PIN without a business name omits the optional field entirely.
        $this->adapter(200, array('status' => 'success', 'pins' => $pins), $h1)
            ->data_pin(array('network_code' => 'MTN-DPIN', 'plan_code' => 'MTN-1GB',
                'quantity' => 1, 'reference' => 'R1'));
        $body = $this->sent($h1);
        $this->assertSame('mtn', $body['network']);
        $this->assertArrayNotHasKey('business_name', $body);

        // 1xBet's panel code lower-cases to the vendor's provider name.
        $this->adapter(200, array('status' => 'success', 'reference' => 'B1'), $h2)
            ->betting(array('network_code' => '1XBET', 'customer_id' => 'U9',
                'amount' => '2000', 'reference' => 'R2'));
        $this->assertSame('1xbet', $this->sent($h2)['provider']);

        // The NGN card network maps to the vendor's "naira" card type.
        $this->adapter(200, array('status' => 'success', 'card_ref' => 'C1',
            'masked_pan' => '**** 4821', 'expiry' => '06/29'), $h3)
            ->virtual_card(array('network_code' => 'VCARD-NGN', 'card_holder' => 'Ada Okafor',
                'initial_funding' => '5000', 'reference' => 'R3'));
        $this->assertSame('naira', $this->sent($h3)['card_type']);

        // TikTok's panel code maps to the vendor platform name.
        $this->adapter(200, array('status' => 'success', 'reference' => 'S1'), $h4)
            ->smm(array('network_code' => 'SVT-TT', 'variation_code' => 'views',
                'link' => 'https://tiktok.com/@ada', 'quantity' => 500, 'reference' => 'R4'));
        $this->assertSame('tiktok', $this->sent($h4)['platform']);
    }

    public function testInvalidExtendedOrdersSendNothing()
    {
        $adapter = $this->adapter(200, array('status' => 'success'), $http);
        $this->assertFalse($adapter->recharge_pin(array(
            'network_code' => 'MTN-RPIN', 'amount' => 75, 'quantity' => 1))['ok']);
        $this->assertFalse($adapter->virtual_card(array(
            'card_type' => 'virtual', 'card_holder' => 'Ada', 'initial_funding' => '100'))['ok']);
        $this->assertFalse($adapter->betting(array(
            'network_code' => 'BET9JA', 'customer_id' => 'U1', 'amount' => '50'))['ok']);
        $this->assertFalse($adapter->smm(array(
            'network_code' => 'SVT-IG', 'variation_code' => 'followers',
            'link' => 'notaurl', 'quantity' => 100))['ok']);
        $this->assertCount(0, $http->calls);
    }

    public function testBalanceRejectsAuthFailures()
    {
        $res = $this->adapter(401, array('status' => 'error', 'message' => 'Bad key'))->balance();
        $this->assertFalse($res['ok']);
    }

    /* ---------------------- base URL allow-list (§9) --------------------- */

    public function testProviderApiUrlIsHonouredOnlyForAllowListedStandardVtuPaths()
    {
        $cases = array(
            'https://standardvtu.com.ng/api/v1'  => 'https://standardvtu.com.ng/api/v1/balance',
            'https://standardvtu.com.ng/api/v2/' => 'https://standardvtu.com.ng/api/v2/balance',
            'https://standardvtu.com.ng/api'     => 'https://standardvtu.com.ng/api/balance',
            'https://standardvtu.com.ng/api/v9'  => 'https://standardvtu.com.ng/api/balance',
            'https://evil.example/api/v1'        => 'https://standardvtu.com.ng/api/balance',
            'https://standardvtu.com.ng/other'   => 'https://standardvtu.com.ng/api/balance',
            ''                                   => 'https://standardvtu.com.ng/api/balance',
        );
        foreach ($cases as $url => $expected) {
            $this->adapter(200, array('status' => 'success',
                'data' => array('wallet_balance' => 1, 'currency' => 'NGN')), $http,
                array('api_url' => $url))->balance();
            $this->assertSame($expected, $http->calls[0]['url'], 'api_url '.$url);
        }
    }

    public function testRetryPolicyVersionOverridesTheFormApiUrl()
    {
        $this->adapter(200, array('status' => 'success',
            'data' => array('wallet_balance' => 1, 'currency' => 'NGN')), $http, array(
            'api_url' => 'https://standardvtu.com.ng/api/v1',
            'retry_policy' => json_encode(array('standardvtu_ng' => array('api_version' => 'v2'))),
        ))->balance();
        $this->assertSame('https://standardvtu.com.ng/api/v2/balance', $http->calls[0]['url']);
    }

    /* --------------------------- surface wiring -------------------------- */

    private function src($rel)
    {
        $path = self::$root.'/'.$rel;
        $this->assertFileExists($path);
        return file_get_contents($path);
    }

    public function testWalletTransferSurfacesAreWired()
    {
        $routes = $this->src('application/config/routes.php');
        $this->assertStringContainsString("dashboard/wallet/transfer/send", $routes);
        $this->assertStringContainsString("dashboard/wallet/transfer/lookup", $routes);
        $this->assertStringContainsString("dashboard/wallet/transfer/receipt/(:any)", $routes);

        $wallet = $this->src('application/controllers/dashboard/Wallet.php');
        foreach (array('function transfer()', 'function send_transfer()',
                       'function lookup_recipient()', 'function transfer_receipt(') as $needle) {
            $this->assertStringContainsString($needle, $wallet);
        }
        $this->assertStringContainsString('WalletTransferService', $wallet);

        $form = $this->src('application/views/dashboard/wallet/transfer.php');
        foreach (array('name="recipient"', 'name="amount"', 'name="narration"',
                       'name="confirm"', 'name="form_token"', 'get_csrf_token_name()',
                       '/dashboard/wallet/transfer/lookup', "dashboard/wallet/transfer/send") as $needle) {
            $this->assertStringContainsString($needle, $form);
        }

        $this->assertStringContainsString('WALLET_TRANSFER_OUT',
            $this->src('application/libraries/LedgerService.php'));
        $this->assertStringContainsString('function transfer(',
            $this->src('application/libraries/LedgerService.php'));
        $this->assertStringContainsString('function find_by_phone(',
            $this->src('application/models/User_model.php'));
        $this->assertStringContainsString('wallet.transfer_received',
            $this->src('application/libraries/NotificationService.php'));

        $feed = $this->src('application/libraries/ActivityFeed.php');
        $this->assertStringContainsString("'WALLET'", $feed);
        $this->assertStringContainsString('dashboard/wallet/transfer/receipt/', $feed);
    }

    public function testCustomerStatusRecheckIsWired()
    {
        $routes = $this->src('application/config/routes.php');
        $this->assertStringContainsString("dashboard/vtu/recheck/(:any)", $routes);

        $vtu = $this->src('application/controllers/dashboard/Vtu.php');
        $this->assertStringContainsString('function recheck(', $vtu);
        $this->assertStringContainsString('settle_from_provider_update', $vtu);

        $receipt = $this->src('application/views/dashboard/vtu/receipt.php');
        $this->assertStringContainsString('dashboard/vtu/recheck/', $receipt);
    }

    public function testCustomerAndAdminHistoryFiltersAreWired()
    {
        $vtu = $this->src('application/controllers/dashboard/Vtu.php');
        $this->assertStringContainsString('date_bound', $vtu);
        $this->assertStringContainsString("'reference'", $vtu);

        $history = $this->src('application/views/dashboard/vtu/history.php');
        foreach (array('name="from"', 'name="to"', 'name="reference"') as $needle) {
            $this->assertStringContainsString($needle, $history);
        }

        $admin = $this->src('application/controllers/admin/Vtu.php');
        $this->assertStringContainsString('find_by_identifier', $admin);
        $this->assertStringContainsString("'customer'", $admin);
        // Regression: the no-match sentinel user_id -1 is truthy in PHP, so
        // "customer found" must come from the lookup result itself — the
        // "No account matches" alert depends on it.
        $this->assertStringContainsString('$owner !== null', $admin);
        $this->assertStringNotContainsString("!empty(\$filters['user_id'])", $admin);

        $admin_view = $this->src('application/views/admin/vtu/index.php');
        foreach (array('name="customer"', 'name="from"', 'name="to"') as $needle) {
            $this->assertStringContainsString($needle, $admin_view);
        }
    }

    public function testChargePreviewsExistWhereTheDirectiveRequiresTotals()
    {
        foreach (array('education' => 'education-estimate', 'recharge_pin' => 'recharge-estimate',
                       'data_pin' => 'datapin-estimate') as $view => $id) {
            $html = $this->src('application/views/dashboard/vtu/'.$view.'.php');
            $this->assertStringContainsString('id="'.$id.'"', $html, $view);
            $this->assertStringContainsString('data-price', $html, $view);
        }
        $betting = $this->src('application/views/dashboard/vtu/betting.php');
        $this->assertStringContainsString('id="betting-total"', $betting);
        $card = $this->src('application/views/dashboard/vtu/virtual_card.php');
        $this->assertStringContainsString('id="card-total"', $card);
    }
}
