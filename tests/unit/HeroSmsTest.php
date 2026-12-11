<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/_support/FakeDb.php';
require_once dirname(__DIR__).'/_support/IntegrationHarness.php';

/** Offline HeroSMS customer-API contracts and money/lifecycle regressions. */
class HeroSmsTest extends TestCase
{
    private static $root;
    private $environment = array();

    public static function setUpBeforeClass(): void
    {
        self::$root = dirname(dirname(__DIR__));
        if (!defined('BASEPATH')) define('BASEPATH', self::$root.'/system/');
        if (!class_exists('CI_Model')) eval('#[AllowDynamicProperties] class CI_Model { public $db; }');
        if (!function_exists('get_instance')) eval('function &get_instance(){ return $GLOBALS["__fake_ci"]; }');
        if (!function_exists('log_message')) eval('function log_message($l,$m){}');
        require_once self::$root.'/application/core/MY_Model.php';
        require_once self::$root.'/application/helpers/marvy_helper.php';
        require_once self::$root.'/application/libraries/HeroSmsAdapter.php';
    }

    protected function setUp(): void
    {
        foreach (array('HEROSMS_API_KEY', 'VP_HEROSMS_API_KEY', 'HEROSMS_CURRENCY',
                       'VP_HEROSMS_CURRENCY', 'HEROSMS_RATE_TO_BASE', 'VP_HEROSMS_RATE_TO_BASE',
                       'FIVESIM_API_KEY', 'VP_FIVESIM_API_KEY', 'FIVESIM_BASE_URL', 'FIVESIM_RATE_TO_BASE') as $key) {
            $this->environment[$key] = getenv($key);
            putenv($key);
        }
        putenv('HEROSMS_API_KEY=unit-test-customer-key');
        putenv('HEROSMS_CURRENCY=USD');
        putenv('HEROSMS_RATE_TO_BASE=1500');
        unset($GLOBALS['__marvy_base_currency']);
        if (class_exists('Currency_model', false) && method_exists('Currency_model', 'forget')) Currency_model::forget();
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        unset($GLOBALS['__marvy_base_currency']);
        if (class_exists('Currency_model', false) && method_exists('Currency_model', 'forget')) Currency_model::forget();
    }

    private function provider(array $overrides = array())
    {
        return (object)array_merge(array(
            'id' => 9, 'name' => 'HeroSMS', 'api_type' => 'HEROSMS',
            'api_url' => 'https://hero-sms.com/api/v1', 'status' => 'ACTIVE',
            'currency' => 'USD', 'api_key_encrypted' => '', 'timeout_ms' => 15000,
            'retry_policy' => null,
        ), $overrides);
    }

    private function adapter(array $script = array(), array $overrides = array())
    {
        // The key and FX rate are set by setUp; the real app's helper still
        // needs a CI instance for the base-currency lookup.
        $app = new IntegrationHarness();
        $app->seed_minimal();
        $http = new HeroSmsTestHttp($script);
        return array(new HeroSmsAdapter($this->provider($overrides), $http), $http);
    }

    private function app(array $script = array(), $ci_nested_transactions = false)
    {
        $app = new IntegrationHarness();
        if ($ci_nested_transactions) $app->db = new HeroSmsCiDepthFakeDb(IntegrationHarness::ddl());
        $app->seed_minimal()->seed_numbers();
        $app->db->where('api_type', 'MOCK_NUMBER')->update('providers', array(
            'api_type' => 'HEROSMS', 'api_url' => HeroSmsAdapter::BASE_URL,
            'currency' => 'USD',
            'retry_policy' => json_encode(array('herosms' => array('currency' => 'USD'))),
        ));
        $app->db->where('code', 'NG-WHATSAPP')->update('number_products', array(
            'provider_country' => '19', 'provider_product' => 'wa',
            'provider_operator' => 'any', 'ttl_minutes' => 20,
        ));
        $user = $app->register('hero_customer', 'hero-customer@example.test');
        $app->credit($user, '10000');
        $http = new HeroSmsTestHttp($script);
        $app->securehttpclient = $http;
        $app->library(array('NumberService', 'CronWorkers'));
        return array($app, $user, $http);
    }

    private static function response($body, $http = 200)
    {
        return array('http_code' => $http, 'body' => is_array($body) ? json_encode($body) : $body,
                     'request_id' => 'unit-test');
    }

    private static function purchase($extra = array())
    {
        return self::response(array('data' => array(array_merge(array(
            'id' => 123456789, 'phone' => 2348012345678, 'country' => 19,
            'service' => 'wa', 'operator' => 'mtn', 'price' => 0.12,
            'verificationType' => 'sms', 'subtype' => 1,
            'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'expiredAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 1200),
        ), $extra))));
    }

    private static function sms($id = 'sms-17', $code = '471925')
    {
        return array('id' => $id, 'smsCode' => $code, 'smsText' => 'Your code is '.$code,
                     'receivedAt' => '2026-12-01T12:30:00Z', 'type' => 'sms', 'phoneFrom' => 'WhatsApp');
    }

    private static function inbox(array $messages = array(), array $meta = array('hasMore' => false))
    {
        return self::response(array('data' => $messages, 'meta' => $meta));
    }

    private static function active(array $overrides = array())
    {
        return self::response(array('data' => array(array_merge(array(
            'id' => 123456789, 'phone' => 2348012345678, 'country' => 19,
            'service' => 'wa', 'operator' => 'mtn', 'verificationType' => 'sms',
            'subtype' => 1, 'price' => 0.12, 'otpLast' => null, 'otpTotalCount' => 0,
            'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'expiredAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 1200),
        ), $overrides)), 'meta' => array('hasMore' => false)));
    }

    private static function review()
    {
        return array('actor_id' => 1, 'verified' => true, 'reason' => 'Matched purchase in vendor history');
    }

    private static function input($key = null)
    {
        return array('country' => 'NG', 'service' => 'WHATSAPP', 'idempotency_key' => $key ?: 'hero:1:unique');
    }

    public function testHeroSmsIsDiscoverableToProviderViewersWithoutGrantingManageAccess()
    {
        $view = file_get_contents(self::$root.'/application/views/admin/providers/index.php');
        $controller = file_get_contents(self::$root.'/application/controllers/admin/Providers.php');
        $this->assertStringContainsString('if ($has(\'providers.view\') && isset($api_types[\'HEROSMS\']))', $view);
        $this->assertStringContainsString('if (!empty($setup_herosms) && $has(\'providers.manage\'))', $view);
        $this->assertStringContainsString('Connecting HeroSMS requires the providers.manage permission.', $view);
        $this->assertStringContainsString('$this->require_perm(\'providers.manage\')', $controller);
    }

    public function testRegistryUsesTheCustomerNumberFamily()
    {
        $app = new IntegrationHarness();
        $app->seed_minimal();
        $app->library('Provider_manager');
        $this->assertContains('HEROSMS', Provider_manager::supported_types(Provider_manager::FAMILY_NUMBER));
        $this->assertNotContains('HEROSMS', Provider_manager::supported_types(Provider_manager::FAMILY_VTU));
        $this->assertInstanceOf('NumberProviderInterface', $app->provider_manager->adapter($this->provider(), Provider_manager::FAMILY_NUMBER));
    }

    public function testPurchaseUsesHeaderAuthMappedIdsAndAPriceCapWithoutRetry()
    {
        list($adapter, $http) = $this->adapter(array(self::purchase()));
        $res = $adapter->reserve(array('country' => 'NG', 'product' => 'WHATSAPP',
            'max_price' => '450.00000000', 'reseller_user_id' => 'customer_123'));
        $this->assertTrue($res['ok']);
        $this->assertSame('123456789', $res['reference']);
        $this->assertSame('+2348012345678', $res['msisdn']);
        $this->assertSame('180.00000000', $res['cost']);
        $call = $http->calls[0];
        $this->assertSame('POST', $call['method']);
        $this->assertSame('https://hero-sms.com/api/v1/activations', $call['url']);
        $this->assertContains('Authorization: ApiKey unit-test-customer-key', $call['headers']);
        $this->assertStringNotContainsString('unit-test-customer-key', $call['url']);
        $this->assertSame(0, $call['options']['max_retries']);
        $this->assertFalse($call['options']['follow_redirects']);
        $body = json_decode($call['data'], true);
        $this->assertSame(19, $body['country']);
        $this->assertSame('wa', $body['service']);
        $this->assertSame(1, $body['amount']);
        $this->assertSame(0.3, $body['maxPrice']);
        $this->assertSame('customer_123', $body['resellerUserId']);
        $this->assertArrayNotHasKey('ref', $body);
        // OpenAPI defines duration as a long-term rental in hours; omit it.
        $this->assertArrayNotHasKey('duration', $body);
    }

    public function testUnsupportedOrUnverifiableActivationLifetimesRequireReview()
    {
        $start = time();
        foreach (array(
            array('subtype' => 2),
            array('subtype' => null),
            array('subtype' => '1not-valid'),
            array('createdAt' => null),
            array('expiredAt' => null),
            array('expiredAt' => 'not-a-date'),
            array('expiredAt' => gmdate('Y-m-d\TH:i:s\Z', $start - 1)),
            array('createdAt' => gmdate('Y-m-d\TH:i:s\Z', $start),
                  'expiredAt' => gmdate('Y-m-d\TH:i:s\Z', $start + 24 * 3600)),
        ) as $override) {
            list($adapter, $http) = $this->adapter(array(self::purchase($override)));
            $res = $adapter->reserve(array('country' => 'NG', 'product' => 'WHATSAPP', 'max_price' => '450'));
            $this->assertTrue($res['uncertain']);
            $this->assertSame('123456789', $res['reference']);
            $this->assertCount(1, $http->calls);
        }
    }

    public function testLongActivationIsNotExposedOrAutomaticallyRefunded()
    {
        $start = time();
        list($app, $user, $http) = $this->app(array(self::purchase(array(
            'createdAt' => gmdate('Y-m-d\TH:i:s\Z', $start),
            'expiredAt' => gmdate('Y-m-d\TH:i:s\Z', $start + 24 * 3600), 'otpLast' => self::sms(),
        ))));
        $purchase = $app->numberservice->reserve($user, self::input());
        $this->assertTrue($purchase['uncertain']);
        $this->assertSame('PROCESSING', $purchase['transaction']->status);
        $this->assertSame('', $purchase['number']->msisdn);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertCount(0, $app->rows('otp_messages'));
        $this->assertCount(1, $http->calls);
        $calls = $app->Provider_transaction_model->for_transaction($purchase['transaction']->id);
        $this->assertSame('123456789', $calls[0]->provider_reference);
    }

    public function testTheCapIsRoundedDownAndTheZeroCountryIdIsAccepted()
    {
        putenv('HEROSMS_RATE_TO_BASE=3');
        list($adapter, $http) = $this->adapter(array(self::purchase(array('country' => 0))));
        $res = $adapter->reserve(array('provider_country' => '0', 'product' => 'wa', 'max_price' => '1.00000000'));
        $this->assertTrue($res['ok']);
        $body = json_decode($http->calls[0]['data'], true);
        $this->assertSame(0, $body['country']);
        $this->assertSame(0.3333, $body['maxPrice']);
    }

    public function testNoKeyNoMappingOrNoExchangeRateFailsBeforeAnyRequest()
    {
        list($adapter, $http) = $this->adapter();
        $this->assertSame('BAD_MAPPING', $adapter->reserve(array('country' => 'XX', 'product' => 'wa', 'max_price' => '450'))['code']);
        $this->assertSame('NO_PRICE_CAP', $adapter->reserve(array('country' => 'NG', 'product' => 'wa', 'max_price' => '0'))['code']);
        putenv('HEROSMS_API_KEY');
        $this->assertSame('BAD_KEY', $adapter->reserve(array('country' => 'NG', 'product' => 'wa', 'max_price' => '450'))['code']);
        putenv('HEROSMS_API_KEY=unit-test-customer-key');
        putenv('HEROSMS_RATE_TO_BASE');
        $this->assertSame('NO_RATE', $adapter->reserve(array('country' => 'NG', 'product' => 'wa', 'max_price' => '450'))['code']);
        $this->assertCount(0, $http->calls);
    }

    public function testStoredCustomerKeyUsesAuthenticatedDecryptionAndRejectsCorruption()
    {
        $app = new IntegrationHarness();
        $app->seed_minimal();
        $app->library('EncryptionService');
        $encrypted = $app->encryptionservice->encrypt('stored-customer-key');
        putenv('HEROSMS_API_KEY');
        $http = new HeroSmsTestHttp(array(self::purchase()));
        $adapter = new HeroSmsAdapter($this->provider(array('api_key_encrypted' => $encrypted)), $http);
        $result = $adapter->reserve(array('country' => 'NG', 'product' => 'wa', 'max_price' => '450'));
        $this->assertTrue($result['ok']);
        $this->assertContains('Authorization: ApiKey stored-customer-key', $http->calls[0]['headers']);
        $broken = new HeroSmsAdapter($this->provider(array('api_key_encrypted' => 'not-an-authenticated-key')), $http);
        $this->assertNull($broken->credential_fingerprint());
        $this->assertSame('BAD_KEY', $broken->reserve(array('country' => 'NG', 'product' => 'wa', 'max_price' => '450'))['code']);
        $this->assertCount(1, $http->calls);
    }

    public function testCurrencyMustBeChosenAndPartnerOrHostileUrlsAreRefused()
    {
        putenv('HEROSMS_CURRENCY');
        try {
            new HeroSmsAdapter($this->provider(array('currency' => 'NGN')), new HeroSmsTestHttp(array()));
            $this->fail('an unknown account currency must not be guessed');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('currency', $e->getMessage());
        }
        foreach (array('http://hero-sms.com/api/v1', 'https://partners.hero-sms.com/dashboard/settings',
                       'https://hero-sms.com@evil.example/api/v1', 'https://hero-sms.com/api/v1?api_key=secret') as $url) {
            try {
                HeroSmsAdapter::normalize_base($url);
                $this->fail('unsafe or partner URL must not be accepted');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('customer API URL', $e->getMessage());
            }
        }
        $this->assertSame(HeroSmsAdapter::BASE_URL, HeroSmsAdapter::normalize_base('https://hero-sms.com/'));
    }

    public function testOfferSyncMapsCostsStockAndVendorSpecificCodes()
    {
        $offers = array('data' => array(
            'wa' => array('19' => array('prices' => array('default' => 0.12),
                'counts' => array('total' => 10, 'defaultPrice' => 3))),
            'tg' => array('19' => array('prices' => array('default' => 0.20),
                'counts' => array('total' => 0))),
        ));
        list($adapter, $http) = $this->adapter(array(self::response($offers)));
        $res = $adapter->products('NG');
        $this->assertTrue($res['ok']);
        $this->assertStringContainsString('/activations/offers/sms?countries=19', $http->calls[0]['url']);
        $rows = array();
        foreach ($res['products'] as $r) $rows[$r['service']] = $r;
        $this->assertSame('wa', $rows['WHATSAPP']['provider_product']);
        $this->assertSame('HEROSMS-WA', $rows['WHATSAPP']['catalogue_code']);
        $this->assertSame('19', $rows['WHATSAPP']['provider_country']);
        $this->assertSame('180.00000000', $rows['WHATSAPP']['cost']);
        $this->assertSame(10, $rows['WHATSAPP']['stock']);
        $this->assertSame(0, $rows['TELEGRAM']['stock']);
        $offers['meta'] = array('hasMore' => true);
        list($truncated,) = $this->adapter(array(self::response($offers)));
        $this->assertSame('BAD_RESPONSE', $truncated->products('NG')['code']);
    }

    public function testNumberSyncExplainsEmptyAndUnmappedOffers()
    {
        $unknown = array('data' => array(
            'zz' => array('19' => array('prices' => array('default' => 0.12), 'counts' => array('total' => 5))),
        ));
        list($app, , $http) = $this->app(array(self::response($unknown), self::response(array('data' => array()))));
        require_once self::$root.'/application/libraries/ProviderSyncService.php';
        $sync = new ProviderSyncService();
        $provider = $app->db->where('api_type', 'HEROSMS')->get('providers')->row();

        $result = $sync->sync_services($provider);
        $this->assertTrue($result['ok']);
        $this->assertSame(0, $result['total']);
        $this->assertArrayHasKey('warnings', $result);
        $message = implode(' ', $result['warnings']);
        $this->assertStringContainsString('No number offers were imported or updated', $message);
        $this->assertStringContainsString('no matching panel service', $message);
        $this->assertStringContainsString('ZZ', $message);
        $this->assertStringContainsString('no offers', strtolower($message));
        $this->assertCount(2, $http->calls);
        $log = $app->db->where('provider_id', $provider->id)->get('provider_sync_logs')->row();
        $this->assertStringContainsString('no matching panel service', $log->message);
    }

    public function testNumberSyncReportsPartialResultsWithoutMakingAnUnpricedOfferSellable()
    {
        $offers = array('data' => array(
            'wa' => array('19' => array('prices' => array('default' => 0.12), 'counts' => array('total' => 5))),
            'zz' => array('19' => array('prices' => array('default' => 0.30), 'counts' => array('total' => 3))),
        ));
        list($app, , $http) = $this->app(array(self::response($offers), self::response('', 500)));
        require_once self::$root.'/application/libraries/ProviderSyncService.php';
        $sync = new ProviderSyncService();
        $provider = $app->db->where('api_type', 'HEROSMS')->get('providers')->row();

        $result = $sync->sync_services($provider);
        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['inserted']);
        $message = implode(' ', $result['warnings']);
        $this->assertStringContainsString('no matching panel service', $message);
        $this->assertStringContainsString('GB:', $message);
        $row = $app->db->where('code', 'HEROSMS-WA')->get('number_products')->row();
        $this->assertNotNull($row);
        $this->assertNull($row->price);
        $this->assertSame(0, (int)$row->is_active);
    }

    public function testNumberSyncExplainsWhenNoCountriesAreActive()
    {
        list($app, , $http) = $this->app();
        $app->db->where('is_active', 1)->update('number_countries', array('is_active' => 0));
        require_once self::$root.'/application/libraries/ProviderSyncService.php';
        $sync = new ProviderSyncService();
        $provider = $app->db->where('api_type', 'HEROSMS')->get('providers')->row();

        $result = $sync->sync_services($provider);
        $this->assertTrue($result['ok']);
        $this->assertSame(0, $result['total']);
        $this->assertStringContainsString('No active number countries', implode(' ', $result['warnings']));
        $this->assertCount(0, $http->calls);
    }

    public function testNumberSyncWarnsWhenAConvertedCostIsUnavailable()
    {
        putenv('HEROSMS_RATE_TO_BASE');
        $offers = array('data' => array(
            'wa' => array('19' => array('prices' => array('default' => 0.12), 'counts' => array('total' => 5))),
        ));
        list($app, , $http) = $this->app(array(self::response($offers), self::response(array('data' => array()))));
        require_once self::$root.'/application/libraries/ProviderSyncService.php';
        $sync = new ProviderSyncService();
        $provider = $app->db->where('api_type', 'HEROSMS')->get('providers')->row();

        $result = $sync->sync_services($provider);
        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['inserted']);
        $this->assertStringContainsString('no converted cost', implode(' ', $result['warnings']));
        $row = $app->db->where('code', 'HEROSMS-WA')->get('number_products')->row();
        $this->assertNull($row->provider_cost);
        $this->assertNull($row->price);
        $this->assertSame(0, (int)$row->is_active);
    }

    public function testNumberSyncRetainsUnmatchedDetailsWhenAnotherCountryFails()
    {
        $unknown = array('data' => array(
            'zz' => array('19' => array('prices' => array('default' => 0.12), 'counts' => array('total' => 5))),
        ));
        list($app) = $this->app(array(self::response($unknown), self::response('', 500)));
        require_once self::$root.'/application/libraries/ProviderSyncService.php';
        $provider = $app->db->where('api_type', 'HEROSMS')->get('providers')->row();
        $result = (new ProviderSyncService())->sync_services($provider);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('no matching panel service', $result['error']);
        $this->assertStringContainsString('GB:', $result['error']);
        $log = $app->db->where('provider_id', $provider->id)->get('provider_sync_logs')->row();
        $this->assertSame('FAILED', $log->status);
        $this->assertSame($result['error'], $log->message);
    }

    public function testNumberSyncReportsInactiveServicesAndPreservesAnotherProvidersProduct()
    {
        $offers = array('data' => array(
            'wa' => array('19' => array('prices' => array('default' => 0.12), 'counts' => array('total' => 5))),
            'tg' => array('19' => array('prices' => array('default' => 0.20), 'counts' => array('total' => 4))),
        ));
        list($app) = $this->app(array(self::response($offers), self::response(array('data' => array()))));
        $app->db->where('code', 'TELEGRAM')->update('number_services', array('is_active' => 0));
        $country = $app->Number_country_model->find_by_code('NG');
        $service = $app->Number_service_model->find_by_code('WHATSAPP');
        $model = $app->Number_product_model;
        $this->assertSame('inserted', $model->upsert_from_provider(1, $country->id, $service->id, array(
            'provider_product' => 'wa', 'catalogue_code' => 'HEROSMS-WA', 'cost' => '100', 'stock' => 4,
        )));
        $other = $model->find_by_code($country->id, $service->id, 'HEROSMS-WA');
        $app->db->where('id', $other->id)->update('number_products', array('price' => '450', 'is_active' => 1));
        require_once self::$root.'/application/libraries/ProviderSyncService.php';
        $provider = $app->db->where('api_type', 'HEROSMS')->get('providers')->row();
        $result = (new ProviderSyncService())->sync_services($provider);

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['inserted']);
        $message = implode(' ', $result['warnings']);
        $this->assertStringContainsString('another provider', $message);
        $this->assertStringContainsString('inactive panel service', $message);
        $other = $model->find_by_id($other->id);
        $this->assertSame(1, (int)$other->provider_id);
        $this->assertSame('450', $other->price);
        $this->assertSame(1, (int)$other->is_active);
        $imported = $app->db->where('code', 'HEROSMS-TG')->get('number_products')->row();
        $this->assertNull($imported->price);
        $this->assertSame(0, (int)$imported->is_active);
    }

    public function testInboxPaginationPreservesVendorSmsIdsAndUtcDates()
    {
        list($adapter, $http) = $this->adapter(array(
            self::inbox(array(self::sms('11', '123456')), array('hasMore' => true)),
            self::inbox(array(self::sms('12', '654321')), array('hasMore' => false)),
        ));
        $res = $adapter->status('123456789');
        $this->assertTrue($res['ok']);
        $this->assertSame('RECEIVED', $res['state']);
        $this->assertCount(2, $res['messages']);
        $this->assertSame('11', $res['messages'][0]['id']);
        $this->assertSame('654321', $res['messages'][1]['code']);
        $this->assertSame('2026-12-01 12:30:00', $res['messages'][0]['received_at']);
        $this->assertStringContainsString('page=2', $http->calls[1]['url']);
    }

    public function testInvalidOrIncompleteOtpPagesNeverLookLikeAnEmptyInbox()
    {
        foreach (array(
            self::response(array('data' => array())),
            self::inbox(array(), array('hasMore' => 'false')),
            self::inbox(array(), array('hasMore' => false, 'total' => 1)),
            self::inbox(array(array('id' => 'malformed-sms')), array('hasMore' => false)),
        ) as $page) {
            list($adapter,) = $this->adapter(array($page));
            $this->assertSame('BAD_RESPONSE', $adapter->status('123456789')['code']);
        }
        list($adapter,) = $this->adapter(array_fill(0, 5, self::inbox(array(self::sms()), array('hasMore' => true))));
        $partial = $adapter->status('123456789');
        $this->assertTrue($partial['ok']);
        $this->assertTrue($partial['incomplete']);
        $this->assertSame('RECEIVED', $partial['state']);
    }

    public function testOtpPaginationUsesActualRowsAndNeverDiscardsEarlierDeliveryEvidence()
    {
        $pages = array();
        for ($page = 0; $page < 3; $page++) {
            $messages = array();
            for ($i = 0; $i < 10; $i++) $messages[] = self::sms('sms-'.($page * 10 + $i));
            $pages[] = self::inbox($messages, array('total' => 30));
        }
        list($adapter, $http) = $this->adapter($pages);
        $res = $adapter->status('123456789');
        $this->assertTrue($res['ok']);
        $this->assertCount(30, $res['messages']);
        $this->assertCount(3, $http->calls);

        $ten = array();
        for ($i = 0; $i < 10; $i++) $ten[] = self::sms('sms-'.$i);
        list($incomplete,) = $this->adapter(array(self::inbox($ten, array('hasMore' => true, 'total' => 30)),
            self::inbox($ten, array('hasMore' => false, 'total' => 30))));
        $partial = $incomplete->status('123456789');
        $this->assertTrue($partial['incomplete']);
        $this->assertSame('RECEIVED', $partial['state']);

        $missing = self::response(array('title' => 'NOT_FOUND', 'details' => 'not active'), 404);
        list($app, $user, $http) = $this->app(array(self::purchase(),
            self::inbox(array(self::sms()), array('hasMore' => true)), $missing, self::response('STATUS_CANCEL')));
        $purchase = $app->numberservice->reserve($user, self::input());
        $polled = $app->numberservice->poll($purchase['number']);
        $this->assertTrue($polled['incomplete']);
        $this->assertSame('SUCCESSFUL', $app->Service_transaction_model->find_by_id($purchase['transaction']->id)->status);
        $this->assertCount(1, $app->rows('otp_messages'));
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertCount(3, $http->calls, 'the later-page 404 must not trigger a terminal fallback');
    }

    public function testCompatibilityStatusDoesNotTreatWaitRetryAsAReceivedCode()
    {
        $missing = self::response(array('title' => 'NOT_FOUND', 'details' => 'not active'), 404);
        list($adapter, $http) = $this->adapter(array($missing, self::response('STATUS_WAIT_RETRY:123456')));
        $res = $adapter->status('123456789');
        $this->assertTrue($res['ok']);
        $this->assertSame('RESERVED', $res['state']);
        $this->assertSame(array(), $res['messages']);
        $this->assertTrue($http->calls[1]['options']['sensitive_query']);
        $this->assertFalse($http->calls[1]['options']['follow_redirects']);
    }

    public function testMalformedCompatibilityMessageCannotLookLikeAnEmptyInbox()
    {
        $missing = self::response(array('title' => 'NOT_FOUND', 'details' => 'not active'), 404);
        list($adapter,) = $this->adapter(array($missing, self::response(array('data' => array('id' => 'sms-only')))));
        $this->assertSame('BAD_RESPONSE', $adapter->status('123456789')['code']);
        list($adapter,) = $this->adapter(array($missing, self::response(array('verificationType' => 'sms',
            'data' => array('id' => '123', 'type' => 'sms', 'code' => '123456', 'text' => 'Code 123456')))));
        $res = $adapter->status('123456789');
        $this->assertSame('RECEIVED', $res['state']);
        $this->assertSame('123456', $res['messages'][0]['code']);
    }

    public function testProviderTimeoutIsPassedToTheSharedHttpClient()
    {
        list($adapter, $http) = $this->adapter(array(self::purchase(), self::response('ACCESS_BALANCE:1')),
            array('timeout_ms' => 32500));
        $this->assertTrue($adapter->reserve(array('country' => 'NG', 'product' => 'wa', 'max_price' => '450'))['ok']);
        $this->assertTrue($adapter->balance()['ok']);
        $this->assertSame(33, $http->calls[0]['options']['timeout']);
        $this->assertSame(33, $http->calls[1]['options']['timeout']);
    }

    public function testCompatibilityBalanceAndTerminalStatusUseRedactedQueries()
    {
        $missing = self::response(array('title' => 'NOT_FOUND', 'details' => 'not active'), 404);
        list($adapter, $http) = $this->adapter(array(self::response('ACCESS_BALANCE:12.34'), $missing, self::response('STATUS_CANCEL')));
        $balance = $adapter->balance();
        $this->assertSame('12.34000000', $balance['balance']);
        $this->assertSame('USD', $balance['currency']);
        $this->assertTrue($http->calls[0]['options']['sensitive_query']);
        $this->assertFalse($http->calls[0]['options']['follow_redirects']);
        $this->assertSame('EXPIRED', $adapter->status('123456789')['state']);
        $source = file_get_contents(self::$root.'/application/libraries/SecureHttpClient.php');
        $this->assertStringContainsString("'?[redacted]'", $source);
        $this->assertStringContainsString("\$sensitive_query ? 'Network request failed'", $source);
    }

    public function testAmbiguousPurchaseResponsesNeverBecomeAConfirmedRejection()
    {
        foreach (array(
            self::response('', 0), self::response('', 500), self::response('', 429),
            self::response('', 302), self::response('not json', 200),
            self::response(array('title' => 'SERVER_ERROR', 'details' => 'unknown'), 200),
            self::response('gateway failure', 422),
            self::response(array('data' => array(array('id' => 123)))),
        ) as $response) {
            list($adapter, $http) = $this->adapter(array($response));
            $res = $adapter->reserve(array('country' => 'NG', 'product' => 'wa', 'max_price' => '450'));
            $this->assertFalse($res['ok']);
            $this->assertTrue($res['uncertain']);
            $this->assertSame('RECONCILIATION_REQUIRED', $res['code']);
            $this->assertCount(1, $http->calls);
        }
    }

    public function testExplicitRejectionAndEarlyCancellationAreMapped()
    {
        list($adapter,) = $this->adapter(array(self::response(array('title' => 'NO_NUMBERS', 'details' => 'no stock'), 404)));
        $res = $adapter->reserve(array('country' => 'NG', 'product' => 'wa', 'max_price' => '450'));
        $this->assertFalse($res['ok']);
        $this->assertSame('NO_STOCK', $res['code']);
        $this->assertEmpty($res['uncertain'] ?? null);
        list($adapter, $http) = $this->adapter(array(self::response(array('title' => 'EARLY_CANCEL_DENIED', 'details' => 'wait'), 422)));
        $this->assertSame('EARLY_CANCEL', $adapter->cancel('123456789')['code']);
        $this->assertSame('DELETE', $http->calls[0]['method']);
        $this->assertSame(0, $http->calls[0]['options']['max_retries']);
    }

    public function testARealReservationChargesOncePollsAndStoresAnIdempotentSms()
    {
        list($app, $user, $http) = $this->app(array(self::purchase(), self::inbox(array(self::sms())), self::inbox(array(self::sms()))));
        $first = $app->numberservice->reserve($user, self::input());
        $this->assertTrue($first['ok']);
        $this->assertSame('PROCESSING', $first['transaction']->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $duplicate = $app->numberservice->reserve($user, self::input());
        $this->assertTrue($duplicate['duplicate']);
        $this->assertCount(1, $http->calls);
        $poll = $app->numberservice->poll($first['number'], 'CRON');
        $this->assertTrue($poll['ok']);
        $this->assertSame(1, $poll['new_messages']);
        $this->assertSame('RECEIVED', $poll['state']);
        $this->assertSame('SUCCESSFUL', $app->Service_transaction_model->find_by_id($first['transaction']->id)->status);
        $again = $app->numberservice->poll($poll['number'], 'CRON');
        $this->assertSame(0, $again['new_messages']);
        $this->assertCount(1, $app->rows('otp_messages'));
        $this->assertSame('sms-17', $app->rows('otp_messages')[0]['provider_message_id']);
        list($debits, $credits) = $app->ledger_is_balanced();
        $this->assertSame($debits, $credits);
    }

    public function testAnImmediateSmsIsSettledBeforeItIsShown()
    {
        list($app, $user,) = $this->app(array(self::purchase(array('otpLast' => self::sms()))));
        $res = $app->numberservice->reserve($user, self::input());
        $this->assertTrue($res['ok']);
        $this->assertSame('SUCCESSFUL', $res['transaction']->status);
        $this->assertSame('RECEIVED', $res['number']->status);
        $this->assertSame(1, (int)$res['number']->sms_count);
        $this->assertSame('HAS_CODE', $app->numberservice->cancel($res['number'])['code']);
    }

    public function testLegacyImmediateOtpListIsSettledAndMalformedCountsRequireReview()
    {
        $message = self::sms();
        list($app, $user,) = $this->app(array(self::purchase(array('otpList' => array($message), 'otpLast' => null))));
        $res = $app->numberservice->reserve($user, self::input());
        $this->assertSame('SUCCESSFUL', $res['transaction']->status);
        $this->assertSame('RECEIVED', $res['number']->status);
        $this->assertSame('471925', $res['number']->last_code);
        $this->assertSame('9550.00000000', $app->balance($user));
        foreach (array('invalid', -1, null) as $count) {
            list($adapter,) = $this->adapter(array(self::purchase(array('otpTotalCount' => $count))));
            $uncertain = $adapter->reserve(array('country' => 'NG', 'product' => 'wa', 'max_price' => '450'));
            $this->assertTrue($uncertain['uncertain']);
        }
        list($adapter,) = $this->adapter(array(self::active(array('otpLast' => null,
            'otpList' => array($message), 'otpTotalCount' => 1)), self::inbox()));
        $recovered = $adapter->lookup_active_activation('123456789', array('country' => '19', 'service' => 'wa'), gmdate('Y-m-d H:i:s'));
        $this->assertTrue($recovered['ok']);
        $this->assertSame('471925', $recovered['messages'][0]['code']);
    }

    public function testUnusableImmediateSmsRequiresReviewInsteadOfAnAutomaticRefund()
    {
        list($app, $user,) = $this->app(array(self::purchase(array('otpLast' => array('id' => 'bad')))));
        $res = $app->numberservice->reserve($user, self::input());
        $this->assertTrue($res['uncertain']);
        $this->assertSame('', $res['number']->msisdn);
        $this->assertSame('PROCESSING', $res['transaction']->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertSame('123456789', $app->Provider_transaction_model->for_transaction($res['transaction']->id)[0]->provider_reference);
    }

    public function testAConfirmedPurchaseRejectionRefundsTheCharge()
    {
        list($app, $user, $http) = $this->app(array(self::response(array('title' => 'NO_NUMBERS', 'details' => 'no stock'), 404)));
        $res = $app->numberservice->reserve($user, self::input());
        $this->assertFalse($res['ok']);
        $this->assertSame('10000.00000000', $app->balance($user));
        $this->assertSame('FAILED', $app->rows('service_transactions')[0]['status']);
        $this->assertEmpty($app->rows('virtual_numbers')[0]['extra']);
        $this->assertCount(1, $http->calls);
    }

    public function testAnUnknownPurchaseIsNeverRetriedOrAutomaticallyRefunded()
    {
        list($app, $user, $http) = $this->app(array(self::response(null, 0)));
        $res = $app->numberservice->reserve($user, self::input());
        $this->assertTrue($res['ok']);
        $this->assertTrue($res['uncertain']);
        $this->assertSame('PROCESSING', $res['transaction']->status);
        $this->assertTrue(json_decode($res['number']->extra, true)['reconciliation_required']);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertSame('NO_REFERENCE', $app->numberservice->cancel($res['number'])['code']);
        $this->assertSame('RECONCILIATION_REQUIRED', $app->numberservice->expire($res['number'])['code']);
        $again = $app->numberservice->reserve($user, self::input());
        $this->assertTrue($again['duplicate']);
        $this->assertTrue($again['uncertain']);
        $app->db->where('id', $res['transaction']->id)->update('service_transactions',
            array('created_at' => gmdate('Y-m-d H:i:s', time() - 172800)));
        $app->cronworkers->service_recovery();
        $this->assertSame('PROCESSING', $app->Service_transaction_model->find_by_id($res['transaction']->id)->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertCount(1, $http->calls, 'even the recovery worker must not buy again');
        $blocked = $app->transactionengine->transition($res['transaction']->id, 'REFUNDED', 'ADMIN');
        $this->assertSame('RECONCILIATION_REQUIRED', $blocked['code']);
        $manual = $app->transactionengine->transition($res['transaction']->id, 'REFUNDED', 'ADMIN', 'Vendor checked',
            array('number_manual_refund' => true, 'number_vendor_checked' => true,
                  'number_audit' => array('actor_id' => 1)));
        $this->assertTrue($manual['ok']);
        $this->assertSame('10000.00000000', $app->balance($user));
        $this->assertSame('numbers.refunded', $app->rows('audit_logs')[0]['action']);
    }

    public function testEarlyOrUnconfirmedCancelDoesNotRefundThenConfirmedCancelDoes()
    {
        $early = self::response(array('title' => 'EARLY_CANCEL_DENIED', 'details' => 'wait'), 422);
        list($app, $user, $http) = $this->app(array(self::purchase(), $early, self::response('', 0), self::response('', 204)));
        $purchase = $app->numberservice->reserve($user, self::input());
        $this->assertSame('EARLY_CANCEL', $app->numberservice->cancel($purchase['number'])['code']);
        $this->assertFalse($app->numberservice->cancel($purchase['number'])['ok']);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertSame('PROCESSING', $app->Service_transaction_model->find_by_id($purchase['transaction']->id)->status);
        $ok = $app->numberservice->cancel($purchase['number']);
        $this->assertTrue($ok['ok']);
        $this->assertSame('CANCELLED', $ok['state']);
        $this->assertSame('450.00000000', $ok['refunded']);
        $this->assertSame('10000.00000000', $app->balance($user));
        $this->assertSame('DELETE', $http->calls[3]['method']);
    }

    public function testExpiryWaitsForTheVendorAndGenericRecoveryCannotBypassIt()
    {
        $missing = self::response(array('title' => 'NOT_FOUND', 'details' => 'not active'), 404);
        list($app, $user, $http) = $this->app(array(
            self::purchase(), self::inbox(), self::response('', 500), $missing, self::response('STATUS_CANCEL'),
        ));
        $res = $app->numberservice->reserve($user, self::input());
        $app->db->where('id', $res['number']->id)->update('virtual_numbers', array('expires_at' => gmdate('Y-m-d H:i:s', time() - 60)));
        $app->db->where('id', $res['transaction']->id)->update('service_transactions', array('created_at' => gmdate('Y-m-d H:i:s', time() - 172800)));
        $app->cronworkers->numbers_status();
        $app->cronworkers->service_recovery();
        $this->assertSame('PROCESSING', $app->Service_transaction_model->find_by_id($res['transaction']->id)->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $app->cronworkers->numbers_status();
        $this->assertSame('FAILED', $app->Service_transaction_model->find_by_id($res['transaction']->id)->status);
        $this->assertSame('10000.00000000', $app->balance($user));
        $this->assertCount(5, $http->calls);
    }

    public function testFinishDoesNotRefundAndReportUsesCancellationNotReplacement()
    {
        list($app, $user, $http) = $this->app(array(self::purchase(), self::inbox(array(self::sms())), self::response('', 204)));
        $res = $app->numberservice->reserve($user, self::input());
        $poll = $app->numberservice->poll($res['number']);
        $done = $app->numberservice->release($poll['number']);
        $this->assertTrue($done['ok']);
        $this->assertSame('POST', $http->calls[2]['method']);
        $this->assertStringContainsString('/finish', $http->calls[2]['url']);
        $this->assertSame('9550.00000000', $app->balance($user));

        list($app, $user, $http) = $this->app(array(self::purchase(), self::response('', 204)));
        $res = $app->numberservice->reserve($user, self::input('hero:report'));
        $reported = $app->numberservice->ban($res['number']);
        $this->assertTrue($reported['ok']);
        $this->assertSame('CANCELLED', $reported['state']);
        $this->assertSame('DELETE', $http->calls[1]['method']);
        $this->assertStringNotContainsString('/replace', $http->calls[1]['url']);
        $this->assertSame('10000.00000000', $app->balance($user));
    }

    public function testSuccessfulDeliveryNeedsAnExplicitStaffRefund()
    {
        list($app, $user,) = $this->app(array(self::purchase(), self::inbox(array(self::sms()))));
        $res = $app->numberservice->reserve($user, self::input());
        $app->numberservice->poll($res['number']);
        $blocked = $app->transactionengine->transition($res['transaction']->id, 'FAILED', 'ADMIN');
        $this->assertSame('HAS_CODE', $blocked['code']);
        $goodwill = $app->transactionengine->transition($res['transaction']->id, 'REFUNDED', 'ADMIN', 'goodwill',
            array('number_manual_refund' => true, 'number_vendor_checked' => true,
                  'number_audit' => array('actor_id' => 1)));
        $this->assertTrue($goodwill['ok']);
        $this->assertSame('10000.00000000', $app->balance($user));
    }

    public function testCouponReducesTheAmountUsedForTheUpstreamPriceCap()
    {
        list($app, $user, $http) = $this->app(array(self::purchase()));
        $now = gmdate('Y-m-d H:i:s');
        $app->db->insert('coupons', array(
            'public_id' => 'CPN00000000000000000000123', 'code' => 'HERO10',
            'discount_type' => 'PERCENT', 'discount_value' => '10.00000000',
            'currency' => null, 'min_order_amount' => null, 'max_discount_amount' => null,
            'usage_limit' => null, 'usage_limit_per_user' => 1, 'times_used' => 0,
            'is_active' => 1, 'is_public' => 0, 'created_at' => $now, 'updated_at' => $now,
        ));
        $input = self::input();
        $input['coupon_code'] = 'HERO10';
        $res = $app->numberservice->reserve($user, $input);
        $this->assertTrue($res['ok']);
        $this->assertSame('405.00000000', $res['transaction']->amount);
        $this->assertSame(0.27, json_decode($http->calls[0]['data'], true)['maxPrice']);
    }

    public function testCatalogueSyncDoesNotOverwriteAnotherProviderOrAPrice()
    {
        list($app, $user,) = $this->app();
        $model = $app->Number_product_model;
        $country = $app->Number_country_model->find_by_code('NG');
        $service = $app->Number_service_model->find_by_code('WHATSAPP');
        $hero = $app->db->where('api_type', 'HEROSMS')->get('providers')->row();
        $row = array('provider_product' => 'wa', 'catalogue_code' => 'HEROSMS-WA',
            'provider_country' => '19', 'operator' => 'any', 'cost' => '180', 'stock' => 7, 'ttl_minutes' => 20);
        $this->assertSame('inserted', $model->upsert_from_provider($hero->id, $country->id, $service->id, $row));
        $imported = $model->find_by_code($country->id, $service->id, 'HEROSMS-WA');
        $this->assertNull($imported->price);
        $this->assertSame(0, (int)$imported->is_active);
        $this->assertSame('19', $imported->provider_country);
        $this->assertSame(20, (int)$imported->ttl_minutes);
        $app->db->where('id', $imported->id)->update('number_products', array('price' => '400.00000000', 'is_active' => 1));
        $row['cost'] = '200'; $row['stock'] = 5;
        $this->assertSame('updated', $model->upsert_from_provider($hero->id, $country->id, $service->id, $row));
        $updated = $model->find_by_id($imported->id);
        $this->assertSame('400.00000000', $updated->price);
        $this->assertSame(1, (int)$updated->is_active);
        $this->assertSame('unchanged', $model->upsert_from_provider(1, $country->id, $service->id, $row));
        $this->assertSame((int)$hero->id, (int)$model->find_by_id($imported->id)->provider_id);
    }

    public function testChangedOrMissingProviderCannotBeUsedToSettleTheOldPurchase()
    {
        list($app, $user, $http) = $this->app(array(self::purchase(), self::inbox(array(self::sms()))));
        $res = $app->numberservice->reserve($user, self::input());
        $metadata = json_decode($res['transaction']->metadata, true);
        $this->assertSame('HEROSMS', $metadata['provider_api_type']);
        $this->assertSame(64, strlen($metadata['provider_credential_fingerprint']));
        $this->assertStringNotContainsString('unit-test-customer-key', $res['transaction']->metadata);
        putenv('HEROSMS_API_KEY=different-customer-account');
        $this->assertSame('RECONCILIATION_REQUIRED', $app->numberservice->poll($res['number'])['code']);
        $this->assertSame('RECONCILIATION_REQUIRED', $app->numberservice->cancel($res['number'])['code']);
        $this->assertCount(1, $http->calls);
        $this->assertSame('9550.00000000', $app->balance($user));
        putenv('HEROSMS_API_KEY=unit-test-customer-key');
        $this->assertTrue($app->numberservice->poll($res['number'])['ok']);
        $this->assertCount(2, $http->calls);

        list($app, $user, $http) = $this->app(array(self::response('', 0)));
        $pending = $app->numberservice->reserve($user, self::input());
        $app->db->where('id', $pending['transaction']->id)->update('service_transactions', array('provider_id' => null));
        $blocked = $app->transactionengine->transition($pending['transaction']->id, 'FAILED', 'SYSTEM', 'Missing provider');
        $this->assertSame('RECONCILIATION_REQUIRED', $blocked['code']);
        $unreviewed = $app->transactionengine->transition($pending['transaction']->id, 'REFUNDED', 'ADMIN', '',
            array('number_manual_refund' => true, 'number_audit' => array('actor_id' => 1)));
        $this->assertSame('RECONCILIATION_REQUIRED', $unreviewed['code']);
        $reviewed = $app->transactionengine->transition($pending['transaction']->id, 'REFUNDED', 'ADMIN', 'Vendor account checked',
            array('number_manual_refund' => true, 'number_vendor_checked' => true,
                  'number_audit' => array('actor_id' => 1)));
        $this->assertTrue($reviewed['ok']);
        $this->assertSame('10000.00000000', $app->balance($user));
        $audit = $app->rows('audit_logs')[0];
        $this->assertSame(1, $audit['actor_id']);
        $this->assertTrue(json_decode($audit['after_json'], true)['vendor_checked']);
    }

    public function testLegacyUnboundNumberIsNeverPolledUsingAHeroSmsAccount()
    {
        list($app, $user, $http) = $this->app(array(self::purchase()));
        $res = $app->numberservice->reserve($user, self::input());
        $app->db->where('id', $res['transaction']->id)->update('service_transactions',
            array('metadata' => json_encode(array('country' => 'NG', 'service' => 'WHATSAPP'))));
        $this->assertSame('RECONCILIATION_REQUIRED', $app->numberservice->poll($res['number'])['code']);
        $this->assertSame('RECONCILIATION_REQUIRED', $app->numberservice->cancel($res['number'])['code']);
        $this->assertCount(1, $http->calls);
    }

    public function testProviderKeyAndCurrencyChangesAreBlockedDuringAnUnresolvedPurchase()
    {
        list($app, $user,) = $this->app(array(self::response('', 0)));
        $app->numberservice->reserve($user, self::input());
        require_once self::$root.'/application/libraries/ProviderSyncService.php';
        $sync = new ProviderSyncService();
        $provider = $app->db->where('api_type', 'HEROSMS')->get('providers')->row();
        $key = $sync->update_credentials($provider, array('api_url' => HeroSmsAdapter::BASE_URL,
            'api_key' => 'another-key', 'herosms_currency' => 'USD'));
        $this->assertFalse($key['ok']);
        $this->assertStringContainsString('unresolved', implode(' ', $key['errors']));
        $currency = $sync->update_credentials($provider, array('api_url' => HeroSmsAdapter::BASE_URL,
            'herosms_currency' => 'EUR'));
        $this->assertFalse($currency['ok']);
        $this->assertFalse($sync->delete_provider($provider)['ok']);
        $this->assertSame('USD', $app->Provider_model->find_by_id($provider->id)->currency);
    }

    public function testLiveDeliveredReservationBlocksCredentialChangesUntilVendorConfirmsClosure()
    {
        $missing = self::response(array('title' => 'NOT_FOUND', 'details' => 'not active'), 404);
        list($app, $user, $http) = $this->app(array(self::purchase(array('otpLast' => self::sms())),
            $missing, self::response('STATUS_CANCEL'), self::response('ACCESS_BALANCE:5')));
        $purchase = $app->numberservice->reserve($user, self::input());
        $this->assertSame('SUCCESSFUL', $purchase['transaction']->status);
        $this->assertSame('RECEIVED', $purchase['number']->status);
        require_once self::$root.'/application/libraries/ProviderSyncService.php';
        $sync = new ProviderSyncService();
        $provider = $app->Provider_model->find_by_id($purchase['transaction']->provider_id);
        $args = array('api_url' => HeroSmsAdapter::BASE_URL, 'api_key' => 'new-key', 'herosms_currency' => 'USD');
        $this->assertFalse($sync->update_credentials($provider, $args)['ok']);
        $this->assertFalse($sync->update_credentials($provider, array('api_url' => HeroSmsAdapter::BASE_URL,
            'herosms_currency' => 'EUR'))['ok']);
        $closed = $app->numberservice->poll($purchase['number']);
        $this->assertTrue($closed['ok']);
        $this->assertSame('COMPLETED', $closed['state']);
        $this->assertSame('SUCCESSFUL', $app->Service_transaction_model->find_by_id($purchase['transaction']->id)->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertTrue($sync->update_credentials($provider, $args)['ok']);
        $this->assertCount(4, $http->calls);
    }

    public function testAProviderChangeBeforeDispatchCannotUseTheStaleAccount()
    {
        foreach (array('key', 'currency', 'disabled') as $change) {
            list($app, $user, $http) = $this->app();
            $app->library('EncryptionService');
            putenv('HEROSMS_CURRENCY');
            if ($change === 'key') {
                putenv('HEROSMS_API_KEY');
                $app->db->where('api_type', 'HEROSMS')->update('providers', array(
                    'api_key_encrypted' => $app->encryptionservice->encrypt('old-stored-key')));
            } else {
                putenv('HEROSMS_API_KEY=unit-test-customer-key');
            }
            $real = $app->Provider_model;
            $app->Provider_model = new HeroSmsProviderRace($real, function ($id) use ($app, $change) {
                if ($change === 'key') {
                    $fields = array('api_key_encrypted' => $app->encryptionservice->encrypt('new-stored-key'));
                } elseif ($change === 'currency') {
                    $fields = array('currency' => 'EUR', 'retry_policy' => json_encode(array('herosms' => array('currency' => 'EUR'))));
                } else {
                    $fields = array('status' => 'INACTIVE');
                }
                $app->db->where('id', $id)->update('providers', $fields);
            });
            $result = $app->numberservice->reserve($user, self::input('hero:race:'.$change));
            $this->assertFalse($result['ok']);
            $this->assertSame('FAILED', $app->rows('service_transactions')[0]['status']);
            $this->assertSame('10000.00000000', $app->balance($user));
            $this->assertCount(0, $http->calls, 'a stale provider must not buy');
            $locks = array_filter($app->db->queries, function ($query) {
                return ($query['op'] ?? '') === 'raw' && strpos($query['sql'] ?? '', 'FROM providers WHERE id=? FOR UPDATE') !== false;
            });
            $this->assertCount(1, $locks);
        }
    }

    public function testNoDatabaseTransactionIsHeldDuringPurchaseOrInboxHttp()
    {
        list($app, $user, $http) = $this->app();
        $http->enqueue(function () use ($app) {
            $this->assertFalse($app->db->trans_active());
            return self::purchase();
        });
        $http->enqueue(function () use ($app) {
            $this->assertFalse($app->db->trans_active());
            return self::inbox();
        });
        $res = $app->numberservice->reserve($user, self::input());
        $this->assertTrue($res['ok']);
        $this->assertTrue($app->numberservice->poll($res['number'])['ok']);
        $this->assertCount(2, $http->calls);
    }

    public function testNumberChargePreparationUnwindsNestedCiTransactions()
    {
        list($app, $user, $http) = $this->app(array(), true);
        $app->Service_transaction_model = new HeroSmsFailProcessingModel($app->Service_transaction_model);
        $res = $app->numberservice->reserve($user, self::input('hero:ci-depth:processing'));
        $this->assertFalse($res['ok']);
        $this->assertSame('PROCESSING_FAILED', $res['code']);
        $this->assertFalse($app->db->trans_active());
        $this->assertSame('10000.00000000', $app->balance($user));
        $this->assertCount(0, $http->calls);

        list($app, $user, $http) = $this->app(array(), true);
        $app->ledgerservice = new HeroSmsNestedThrowLedger($app->ledgerservice, $app->db);
        $res = $app->numberservice->reserve($user, self::input('hero:ci-depth:ledger'));
        $this->assertTrue($res['uncertain']);
        $this->assertFalse($app->db->trans_active());
        $this->assertSame('10000.00000000', $app->balance($user));
        $this->assertCount(0, $http->calls);
    }

    public function testFailedChargeLinkRollsBackWithoutDispatching()
    {
        foreach (array(false, true) as $throws) {
            list($app, $user, $http) = $this->app();
            $app->Service_transaction_model = new HeroSmsFailChargeLinkModel($app->Service_transaction_model, $throws);
            $result = $app->numberservice->reserve($user, self::input('hero:charge-link:'.(int)$throws));
            $this->assertCount(0, $http->calls);
            $this->assertSame('10000.00000000', $app->balance($user));
            $debits = array_filter($app->rows('wallet_transactions'), function ($row) {
                return $row['type'] === 'ORDER_CHARGE';
            });
            $this->assertCount(0, $debits, 'the ledger debit rolls back with the failed link');
            if (!$throws) {
                $this->assertFalse($result['ok']);
                $this->assertSame('FAILED', $app->rows('service_transactions')[0]['status']);
            } else {
                $this->assertTrue($result['uncertain']);
                $this->assertSame('PENDING', $result['transaction']->status);
            }
        }
    }

    public function testRecoveredUnlinkedLegacyDebitIsRefundedAtItsPinnedRate()
    {
        list($app, $unused_user, $http) = $this->app(array(self::response('', 0)));
        $app->db->insert('currencies', array('code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$',
            'exchange_rate' => '0.00064516', 'is_base' => 0, 'is_active' => 1, 'updated_at' => gmdate('Y-m-d H:i:s')));
        $user = $app->register('hero_fx', 'hero-fx@example.test');
        $wallet = $app->db->where('user_id', $user->id)->get('wallets')->row();
        $app->Wallet_model->choose_currency($user->id, 'USD', $user->id);
        $app->ledgerservice->adjust($wallet->id, '10', 'CREDIT', 'TestFunding', $user->id, 'hero:fx:fund');
        $purchase = $app->numberservice->reserve($user, self::input('hero:fx:purchase'));
        $this->assertTrue($purchase['uncertain']);
        $this->assertSame('9.70967800', $app->balance($user));
        $app->db->where('id', $purchase['transaction']->id)->update('service_transactions', array('wallet_transaction_id' => null));
        $app->db->where('code', 'USD')->update('currencies', array('exchange_rate' => '0.00090000'));
        $refund = $app->transactionengine->transition($purchase['transaction']->id, 'REFUNDED', 'ADMIN', 'Vendor checked',
            array('number_manual_refund' => true, 'number_vendor_checked' => true,
                'number_audit' => array('actor_id' => 1)));
        $this->assertTrue($refund['ok']);
        $this->assertSame('10.00000000', $app->balance($user));
        $this->assertNotNull($refund['transaction']->wallet_transaction_id);
        $notices = array_values(array_filter($app->rows('notifications'), function ($row) {
            return ($row['type'] ?? '') === 'purchase.refunded';
        }));
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('₦450.00', $notices[0]['body']);
        $this->assertCount(1, $http->calls);
    }

    public function testLegacyPendingDebitCannotBeClosedWithoutRefundAndRecoveryReversesIt()
    {
        foreach (array(false, true) as $linked) {
            list($app, $user, $http) = $this->app(array(self::response('', 0)));
            $purchase = $app->numberservice->reserve($user, self::input());
            $this->assertTrue($purchase['uncertain']);
            $tx = $purchase['transaction'];
            // Recreate the old crash window: a PENDING row with a committed
            // debit, optionally missing the debit link, before provider dispatch.
            $fields = array('status' => 'PENDING', 'provider_reference' => null,
                'created_at' => gmdate('Y-m-d H:i:s', time() - 7200));
            if (!$linked) $fields['wallet_transaction_id'] = null;
            $app->db->where('id', $tx->id)->update('service_transactions', $fields);
            $app->db->where('id', $purchase['number']->id)->update('virtual_numbers', array(
                'provider_order_id' => null, 'extra' => null));

            $closed = $app->transactionengine->transition($tx->id, 'FAILED', 'SYSTEM',
                'Pre-charge failure', array('refund' => false));
            $this->assertFalse($closed['ok'], 'a debit cannot be stranded by refund=false');
            $this->assertSame('PENDING', $app->Service_transaction_model->find_by_id($tx->id)->status);
            $this->assertSame('9550.00000000', $app->balance($user));

            $recovery = $app->cronworkers->service_recovery();
            $fresh = $app->Service_transaction_model->find_by_id($tx->id);
            $this->assertSame(1, $recovery['processed']);
            $this->assertSame('FAILED', $fresh->status);
            $this->assertNotNull($fresh->wallet_transaction_id);
            $this->assertSame('450.00000000', $fresh->refunded_amount);
            $this->assertSame('10000.00000000', $app->balance($user));
            $this->assertCount(1, $http->calls, 'recovery does not buy or poll a number');
        }
    }

    public function testAmbiguousLegacyPendingDebitsRemainOpenForStaffReview()
    {
        list($app, $user,) = $this->app(array(self::response('', 0)));
        $purchase = $app->numberservice->reserve($user, self::input());
        $tx = $purchase['transaction'];
        $app->db->where('id', $tx->id)->update('service_transactions', array(
            'status' => 'PENDING', 'wallet_transaction_id' => null, 'provider_reference' => null,
            'created_at' => gmdate('Y-m-d H:i:s', time() - 7200)));
        $app->db->where('id', $purchase['number']->id)->update('virtual_numbers', array('extra' => null));
        $debits = array_values(array_filter($app->rows('wallet_transactions'), function ($row) {
            return $row['type'] === 'ORDER_CHARGE';
        }));
        $second = $debits[0];
        unset($second['id']);
        $second['public_id'] = marvy_public_id();
        $second['idempotency_key'] = 'legacy:ambiguous:second';
        $app->db->insert('wallet_transactions', $second);

        $no_refund = $app->transactionengine->transition($tx->id, 'FAILED', 'SYSTEM', 'Abandoned', array('refund' => false));
        $refund = $app->transactionengine->transition($tx->id, 'FAILED', 'SYSTEM', 'Abandoned');
        $this->assertSame('RECONCILIATION_REQUIRED', $no_refund['code']);
        $this->assertSame('RECONCILIATION_REQUIRED', $refund['code']);
        $this->assertSame(1, $app->cronworkers->service_recovery()['failed']);
        $this->assertSame('PENDING', $app->Service_transaction_model->find_by_id($tx->id)->status);
        $this->assertSame('9550.00000000', $app->balance($user));
    }

    public function testFailedProcessingTransitionRollsBackTheDebitWithoutDispatching()
    {
        list($app, $user, $http) = $this->app();
        $app->Service_transaction_model = new HeroSmsFailProcessingModel($app->Service_transaction_model);
        $result = $app->numberservice->reserve($user, self::input());
        $this->assertFalse($result['ok']);
        $this->assertSame('PROCESSING_FAILED', $result['code']);
        $this->assertCount(0, $http->calls);
        $this->assertSame('FAILED', $app->rows('service_transactions')[0]['status']);
        $this->assertSame('10000.00000000', $app->balance($user));
        $this->assertCount(0, array_filter($app->rows('wallet_transactions'), function ($row) {
            return $row['type'] === 'ORDER_CHARGE' || $row['type'] === 'REFUND';
        }), 'the failed preparation rolls back the debit instead of refunding an unlinked charge');
    }

    public function testFailedDispatchMarkerRefundsWithoutSendingAPurchase()
    {
        foreach (array(false, true) as $throws) {
            list($app, $user, $http) = $this->app();
            $app->Virtual_number_model = new HeroSmsFailDispatchMarkerModel($app->Virtual_number_model, $throws);
            $result = $app->numberservice->reserve($user, self::input('hero:dispatch-failure:'.(int)$throws));
            $this->assertFalse($result['ok']);
            $this->assertCount(0, $http->calls);
            $this->assertSame('FAILED', $app->rows('service_transactions')[0]['status']);
            $this->assertSame('10000.00000000', $app->balance($user));
        }
    }

    public function testCredentialUpdateAndDeletionAreBlockedWhilePurchaseIsInFlight()
    {
        list($app, $user, $http) = $this->app();
        // Even an unpinned catalogue row can use the default provider.
        $app->db->where('code', 'NG-WHATSAPP')->update('number_products', array('provider_id' => null));
        require_once self::$root.'/application/libraries/ProviderSyncService.php';
        $sync = new ProviderSyncService();
        $key_change = $delete = null;
        $http->enqueue(function () use ($app, $sync, &$key_change, &$delete) {
            $provider = $app->db->where('api_type', 'HEROSMS')->get('providers')->row();
            $key_change = $sync->update_credentials($provider, array('api_url' => HeroSmsAdapter::BASE_URL,
                'api_key' => 'different-key', 'herosms_currency' => 'USD'));
            $delete = $sync->delete_provider($provider);
            return self::purchase();
        });
        $purchase = $app->numberservice->reserve($user, self::input());
        $this->assertTrue($purchase['ok']);
        $this->assertFalse($key_change['ok']);
        $this->assertFalse($delete['ok']);
        $this->assertNotNull($app->Provider_model->find_by_id($purchase['transaction']->provider_id));
        $this->assertCount(1, $http->calls);
    }

    public function testClaimInsertFailuresAreContainedAndRestoreDatabaseDebugMode()
    {
        $app = new IntegrationHarness();
        $app->seed_minimal();
        $app->model('Number_activation_claim_model');
        foreach (array('return_false', 'throw') as $mode) {
            $db = new HeroSmsDuplicateClaimDb($mode);
            $model = new Number_activation_claim_model();
            $model->db = $db;
            $this->assertFalse($model->claim('HEROSMS', '123456789', 1));
            $this->assertTrue($db->db_debug);
        }
    }

    public function testMigrationCanResumeAfterPartialDdlFailure()
    {
        $app = new IntegrationHarness();
        $app->seed_minimal(); // loads the migration classes
        $migration = new Migration_Number_activation_claims();
        $migration->db = new HeroSmsMigrationDb();
        $migration->db->fail_index = 'idx_stx_domain_ref';
        try {
            $migration->up();
            $this->fail('the simulated second index failure must be reported');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('transaction references', $e->getMessage());
        }
        $this->assertTrue(isset($migration->db->indexes['idx_vnum_provider_order']));
        $this->assertFalse(isset($migration->db->indexes['idx_stx_domain_ref']));
        $migration->up();
        $migration->up();
        $this->assertCount(2, $migration->db->indexes);
        $this->assertSame(1, $migration->db->added['idx_vnum_provider_order']);
        $this->assertSame(1, $migration->db->added['idx_stx_domain_ref']);
        $migration->down();
        $migration->down();
        $this->assertCount(0, $migration->db->indexes);
    }

    public function testPaddedLegacyNumberTransactionAndLogReferencesPreventReassignment()
    {
        foreach (array('number', 'transaction', 'log') as $source) {
            list($app, $user,) = $this->app(array(self::purchase(), self::purchase()));
            $first = $app->numberservice->reserve($user, self::input('legacy:'.$source.':first'));
            $app->db->where('service_transaction_id', $first['transaction']->id)->delete('number_activation_claims');
            $app->db->where('id', $first['number']->id)->update('virtual_numbers', array(
                'provider_order_id' => $source === 'number' ? '000123456789' : null));
            $app->db->where('id', $first['transaction']->id)->update('service_transactions', array(
                'provider_reference' => $source === 'transaction' ? '000123456789' : null));
            $app->db->where('service_transaction_id', $first['transaction']->id)->update('provider_transactions', array(
                'provider_reference' => $source === 'log' ? '000123456789' : null));
            $second = $app->numberservice->reserve($user, self::input('legacy:'.$source.':second'));
            $this->assertTrue($second['uncertain'], $source.' must prevent reassignment');
            $this->assertSame('', $second['number']->msisdn);
            $this->assertCount(0, $app->rows('number_activation_claims'));
        }
    }

    public function testManualRefundAndItsAuditEitherCommitTogetherOrRollBack()
    {
        list($app, $user,) = $this->app(array(self::response('', 0)));
        $pending = $app->numberservice->reserve($user, self::input());
        $app->Audit_log_model = new HeroSmsBrokenAudit();
        $result = $app->transactionengine->transition($pending['transaction']->id, 'REFUNDED', 'ADMIN', 'Reviewed',
            array('number_manual_refund' => true, 'number_vendor_checked' => true,
                  'number_audit' => array('actor_id' => 1)));
        $this->assertSame('DB_ERROR', $result['code']);
        $this->assertSame('PROCESSING', $app->Service_transaction_model->find_by_id($pending['transaction']->id)->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertCount(0, $app->rows('audit_logs'));
        list($debits, $credits) = $app->ledger_is_balanced();
        $this->assertSame($debits, $credits);
    }

    public function testOtpStorageFailureKeepsTheSaleSettledAndPollingCanRecover()
    {
        list($app, $user, $http) = $this->app(array(self::purchase(), self::inbox(array(self::sms())),
            self::inbox(array(self::sms()))));
        $res = $app->numberservice->reserve($user, self::input());
        $app->Otp_message_model = new HeroSmsFailOnceOtpModel($app->Otp_message_model);
        $first = $app->numberservice->poll($res['number']);
        $this->assertSame('OTP_SAVE_FAILED', $first['code']);
        $this->assertSame('SUCCESSFUL', $app->Service_transaction_model->find_by_id($res['transaction']->id)->status);
        $this->assertCount(0, $app->rows('otp_messages'));
        $this->assertSame('HAS_CODE', $app->numberservice->cancel($res['number'])['code']);
        $this->assertSame('9550.00000000', $app->balance($user));
        $retry = $app->numberservice->poll($app->Virtual_number_model->find_by_id($res['number']->id));
        $this->assertTrue($retry['ok']);
        $this->assertSame('RECEIVED', $retry['number']->status);
        $this->assertSame(1, (int)$retry['number']->sms_count);
        $this->assertCount(1, $app->rows('otp_messages'));
    }

    public function testConcurrentCancellationCannotRefundAnAlreadyObservedMessage()
    {
        list($app, $user, $http) = $this->app(array(self::purchase()));
        $res = $app->numberservice->reserve($user, self::input());
        $polled = null;
        $http->enqueue(function () use ($app, $res, &$polled) {
            $polled = $app->numberservice->poll($res['number']);
            return self::response('', 204);
        });
        $http->enqueue(self::inbox(array(self::sms())));
        $cancel = $app->numberservice->cancel($res['number']);
        $this->assertTrue($polled['ok']);
        $this->assertSame('HAS_CODE', $cancel['code']);
        $this->assertSame('SUCCESSFUL', $app->Service_transaction_model->find_by_id($res['transaction']->id)->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertCount(1, $app->rows('otp_messages'));
    }

    public function testConcurrentCancellationCannotRaceAnInFlightInboxCheck()
    {
        list($app, $user, $http) = $this->app(array(self::purchase()));
        $res = $app->numberservice->reserve($user, self::input());
        $cancel = null;
        $http->enqueue(function () use ($app, $res, &$cancel) {
            $cancel = $app->numberservice->cancel($res['number']);
            return self::inbox(array(self::sms()));
        });
        $poll = $app->numberservice->poll($res['number']);
        $this->assertSame('RECONCILIATION_REQUIRED', $cancel['code']);
        $this->assertTrue($poll['ok']);
        $this->assertSame('SUCCESSFUL', $app->Service_transaction_model->find_by_id($res['transaction']->id)->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertCount(1, $app->rows('otp_messages'));
        $this->assertCount(2, $http->calls, 'the concurrent cancel must not reach the vendor');
    }

    public function testConfirmedCancelCannotRefundWhileANewerInboxCheckIsInFlight()
    {
        list($app, $user, $http) = $this->app(array(self::purchase()));
        $res = $app->numberservice->reserve($user, self::input());
        $cancel_settlement = null;
        $http->enqueue(function () use ($app, $res, &$cancel_settlement) {
            // Simulate an earlier DELETE returning 204 while the later poll is
            // still in its HTTP call. Both transitions must use the same lock.
            $settle = new ReflectionMethod('NumberService', 'settle_unfulfilled');
            $settle->setAccessible(true);
            $cancel_settlement = $settle->invoke($app->numberservice, $res['transaction'],
                $res['number'], 'CANCELLED', 'CUSTOMER', 'Cancelled before a code arrived');
            return self::inbox(array(self::sms()));
        });
        $poll = $app->numberservice->poll($res['number']);
        $this->assertFalse($cancel_settlement['ok']);
        $this->assertSame('REFUND_FAILED', $cancel_settlement['code']);
        $this->assertTrue($poll['ok']);
        $this->assertSame('SUCCESSFUL', $app->Service_transaction_model->find_by_id($res['transaction']->id)->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertCount(1, $app->rows('otp_messages'));
    }

    public function testLatePurchaseResponseCannotAttachAfterAStaffRefund()
    {
        list($app, $user, $http) = $this->app();
        $manual = null;
        $http->enqueue(function () use ($app, &$manual) {
            $tx = $app->rows('service_transactions')[0];
            $manual = $app->transactionengine->transition($tx['id'], 'REFUNDED', 'ADMIN', 'Vendor reviewed',
                array('number_manual_refund' => true, 'number_vendor_checked' => true,
                      'number_audit' => array('actor_id' => 1)));
            return self::purchase();
        });
        $result = $app->numberservice->reserve($user, self::input());
        $this->assertTrue($manual['ok']);
        $this->assertTrue($result['uncertain']);
        $this->assertSame('REFUNDED', $result['transaction']->status);
        $this->assertSame('REFUNDED', $result['number']->status);
        $this->assertSame('', $result['number']->msisdn);
        $this->assertSame('10000.00000000', $app->balance($user));
    }

    public function testConfirmedCancelRollsBackIfReservationStateCannotBeSaved()
    {
        $not_active = self::response(array('title' => 'NOT_FOUND', 'details' => 'not active'), 404);
        list($app, $user, $http) = $this->app(array(self::purchase(), self::response('', 204),
            $not_active, self::response('STATUS_CANCEL')));
        $res = $app->numberservice->reserve($user, self::input());
        $app->Virtual_number_model = new HeroSmsFailOnceNumberModel($app->Virtual_number_model);
        $first = $app->numberservice->cancel($res['number']);
        $this->assertSame('REFUND_FAILED', $first['code']);
        $this->assertSame('PROCESSING', $app->Service_transaction_model->find_by_id($res['transaction']->id)->status);
        $this->assertSame('RESERVED', $app->Virtual_number_model->find_by_id($res['number']->id)->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $retry = $app->numberservice->poll($app->Virtual_number_model->find_by_id($res['number']->id));
        $this->assertTrue($retry['ok']);
        $this->assertSame('EXPIRED', $retry['number']->status);
        $this->assertSame('10000.00000000', $app->balance($user));
    }

    public function testInboxMarkerFailurePreventsTheVendorCheck()
    {
        list($app, $user, $http) = $this->app(array(self::purchase(), self::inbox()));
        $res = $app->numberservice->reserve($user, self::input());
        $app->Virtual_number_model = new HeroSmsFailInboxMarkerModel($app->Virtual_number_model);
        $this->assertSame('DB_ERROR', $app->numberservice->poll($res['number'])['code']);
        $this->assertCount(1, $http->calls, 'the check must not start without a durable marker');
        $this->assertSame('PROCESSING', $app->Service_transaction_model->find_by_id($res['transaction']->id)->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertTrue($app->numberservice->poll($res['number'])['ok']);
        $number = $app->Virtual_number_model->find_by_id($res['number']->id);
        $this->assertEmpty($number->extra, 'a complete empty check releases the transient marker');
    }

    public function testInboxChecksSerializeAndAStaleCheckRemainsUnderReview()
    {
        list($app, $user, $http) = $this->app(array(self::purchase()));
        $res = $app->numberservice->reserve($user, self::input());
        $nested = null; $refund = null;
        $http->enqueue(function () use ($app, $res, &$nested, &$refund) {
            $nested = $app->numberservice->poll($res['number']);
            $refund = $app->transactionengine->transition($res['transaction']->id, 'REFUNDED', 'CRON');
            return self::inbox();
        });
        $this->assertTrue($app->numberservice->poll($res['number'])['ok']);
        $this->assertSame('CHECK_IN_PROGRESS', $nested['code']);
        $this->assertSame('RECONCILIATION_REQUIRED', $refund['code']);
        $this->assertCount(2, $http->calls);
        $app->db->where('id', $res['number']->id)->update('virtual_numbers', array('extra' => json_encode(array(
            'inbox_unconfirmed' => true, 'inbox_check_token' => 'old-token', 'inbox_check_started' => time() - 121))));
        $http->enqueue(self::inbox());
        $this->assertSame('RECONCILIATION_REQUIRED', $app->numberservice->poll($res['number'])['code']);
        $number = $app->Virtual_number_model->find_by_id($res['number']->id);
        $extra = json_decode($number->extra, true);
        $this->assertTrue($extra['inbox_unconfirmed']);
        $this->assertFalse(isset($extra['inbox_check_token']));
        $this->assertSame('9550.00000000', $app->balance($user));
        $http->enqueue(self::inbox(array(self::sms())));
        $this->assertTrue($app->numberservice->poll($number)['ok']);
        $this->assertSame('SUCCESSFUL', $app->Service_transaction_model->find_by_id($res['transaction']->id)->status);
    }

    public function testImmediateSmsBlocksRefundIfSettlementFails()
    {
        list($app, $user, $http) = $this->app(array(self::purchase(array('otpLast' => self::sms())),
            self::inbox(array(self::sms()))));
        $app->transactionengine = new HeroSmsFailOnceSettlementEngine($app->transactionengine);
        $purchase = $app->numberservice->reserve($user, self::input());
        $this->assertSame('PROCESSING', $purchase['transaction']->status);
        $this->assertTrue(json_decode($purchase['number']->extra, true)['inbox_unconfirmed']);
        $this->assertSame('RECONCILIATION_REQUIRED', $app->numberservice->cancel($purchase['number'])['code']);
        $this->assertCount(0, $app->rows('otp_messages'));
        $this->assertTrue($app->numberservice->poll($purchase['number'])['ok']);
        $this->assertSame('SUCCESSFUL', $app->Service_transaction_model->find_by_id($purchase['transaction']->id)->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertCount(2, $http->calls);
    }

    public function testUnusableInboxRequiresReviewEvenIfLaterStatusSaysCancelled()
    {
        $missing = self::response(array('title' => 'NOT_FOUND', 'details' => 'not active'), 404);
        list($app, $user, $http) = $this->app(array(self::purchase(),
            self::inbox(array(array('id' => 'bad'))), $missing, self::response('STATUS_CANCEL')));
        $purchase = $app->numberservice->reserve($user, self::input());
        $this->assertSame('BAD_RESPONSE', $app->numberservice->poll($purchase['number'])['code']);
        $number = $app->Virtual_number_model->find_by_id($purchase['number']->id);
        $this->assertTrue(json_decode($number->extra, true)['inbox_unconfirmed']);
        $this->assertSame('RECONCILIATION_REQUIRED', $app->numberservice->cancel($number)['code']);
        $this->assertSame('RECONCILIATION_REQUIRED', $app->numberservice->release($number)['code']);
        $this->assertSame('RECONCILIATION_REQUIRED', $app->numberservice->ban($number)['code']);
        $this->assertSame('RECONCILIATION_REQUIRED',
            $app->transactionengine->transition($purchase['transaction']->id, 'REFUNDED', 'CRON')['code']);
        $this->assertSame('RECONCILIATION_REQUIRED', $app->numberservice->poll($number)['code']);
        $this->assertSame('PROCESSING', $app->Service_transaction_model->find_by_id($purchase['transaction']->id)->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertCount(4, $http->calls);
        $manual = $app->transactionengine->transition($purchase['transaction']->id, 'REFUNDED', 'ADMIN',
            'Verified no delivery', array('number_manual_refund' => true, 'number_vendor_checked' => true,
                'number_audit' => array('actor_id' => $user->id)));
        $this->assertTrue($manual['ok']);
        $this->assertSame('10000.00000000', $app->balance($user));
    }

    public function testInboxReviewCanRecoverAnObservedCodeWithoutARefund()
    {
        list($app, $user,) = $this->app(array(self::purchase(),
            self::inbox(array(array('id' => 'bad'))), self::inbox(array(self::sms()))));
        $purchase = $app->numberservice->reserve($user, self::input());
        $this->assertSame('BAD_RESPONSE', $app->numberservice->poll($purchase['number'])['code']);
        $number = $app->Virtual_number_model->find_by_id($purchase['number']->id);
        $res = $app->numberservice->poll($number);
        $this->assertTrue($res['ok']);
        $this->assertSame('SUCCESSFUL', $app->Service_transaction_model->find_by_id($purchase['transaction']->id)->status);
        $this->assertSame('471925', $res['number']->last_code);
        $this->assertEmpty($res['number']->extra);
        $this->assertSame('9550.00000000', $app->balance($user));
    }

    public function testPartialInboxPaginationCannotCauseAnExpiryRefund()
    {
        list($app, $user, $http) = $this->app(array(self::purchase(),
            self::inbox(array(self::sms()), array('hasMore' => true)), self::response('', 500)));
        $res = $app->numberservice->reserve($user, self::input());
        $app->db->where('id', $res['number']->id)->update('virtual_numbers',
            array('expires_at' => gmdate('Y-m-d H:i:s', time() - 60)));
        $app->cronworkers->numbers_status();
        $this->assertSame('SUCCESSFUL', $app->Service_transaction_model->find_by_id($res['transaction']->id)->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertCount(1, $app->rows('otp_messages'));
        $this->assertCount(3, $http->calls, 'no DELETE may be sent on an incomplete poll');
    }

    public function testUnresolvedNumbersDoNotStarveTheGenericRecoveryQueue()
    {
        list($app, $user,) = $this->app(array(self::response('', 0), self::response('', 0), self::response('', 0)));
        $numbers = array();
        for ($i = 0; $i < 3; $i++) {
            $res = $app->numberservice->reserve($user, self::input('hero:stuck:'.$i));
            $numbers[] = $res['transaction']->id;
            $app->db->where('id', $res['transaction']->id)->update('service_transactions',
                array('created_at' => gmdate('Y-m-d H:i:s', time() - 172800)));
        }
        $vtu = $app->transactionengine->execute($user, array('service_domain' => 'VTU', 'service_type' => 'DATA',
            'amount' => '100', 'dispatch' => function () { return array('ok' => true, 'status' => 'PROCESSING'); }));
        $app->db->where('id', $vtu['transaction']->id)->update('service_transactions',
            array('created_at' => gmdate('Y-m-d H:i:s', time() - 10800)));
        $summary = $app->cronworkers->service_recovery(1);
        $this->assertSame(1, $summary['refunded']);
        $this->assertSame('FAILED', $app->Service_transaction_model->find_by_id($vtu['transaction']->id)->status);
        foreach ($numbers as $id) $this->assertSame('PROCESSING', $app->Service_transaction_model->find_by_id($id)->status);
    }

    public function testTheBoundedNumberWorkerRotatesThroughLiveRows()
    {
        list($app, $user, $http) = $this->app(array(self::purchase(), self::purchase(array('id' => 123456790)),
            self::inbox(), self::inbox()));
        $a = $app->numberservice->reserve($user, self::input('hero:a'));
        $b = $app->numberservice->reserve($user, self::input('hero:b'));
        $app->db->where('id', $a['number']->id)->update('virtual_numbers',
            array('updated_at' => gmdate('Y-m-d H:i:s', time() - 120)));
        $app->db->where('id', $b['number']->id)->update('virtual_numbers',
            array('updated_at' => gmdate('Y-m-d H:i:s', time() - 60)));
        $app->cronworkers->numbers_status(1);
        $app->cronworkers->numbers_status(1);
        $this->assertStringContainsString('/123456789/otp', $http->calls[2]['url']);
        $this->assertStringContainsString('/123456790/otp', $http->calls[3]['url']);
    }

    public function testFiveSimExpiryStillWaitsForAConfirmedVendorOutcome()
    {
        $fixture = function ($name) { return self::response(file_get_contents(self::$root.'/tests/fixtures/fivesim/'.$name.'.json')); };
        list($app, $user, $http) = $this->app(array($fixture('buy_activation'), $fixture('check_waiting'),
            self::response('', 500), $fixture('check_timeout')));
        putenv('FIVESIM_API_KEY=five-test-key');
        $app->db->where('api_type', 'HEROSMS')->update('providers', array('api_type' => 'FIVESIM',
            'api_url' => 'https://5sim.net/v1', 'retry_policy' => null));
        $app->db->where('code', 'NG-WHATSAPP')->update('number_products', array('provider_product' => 'whatsapp'));
        $res = $app->numberservice->reserve($user, self::input());
        $this->assertTrue($res['ok']);
        $app->cronworkers->numbers_status();
        $this->assertSame('PROCESSING', $app->Service_transaction_model->find_by_id($res['transaction']->id)->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertStringContainsString('/user/cancel/', $http->calls[2]['url']);
        $app->cronworkers->numbers_status();
        $this->assertSame('FAILED', $app->Service_transaction_model->find_by_id($res['transaction']->id)->status);
        $this->assertSame('10000.00000000', $app->balance($user));
    }

    public function testFiveSimLiveOrSmsBearingCancelResponsesCannotTriggerARefund()
    {
        $fixture = function ($name) { return self::response(file_get_contents(self::$root.'/tests/fixtures/fivesim/'.$name.'.json')); };
        list($app, $user, $http) = $this->app(array($fixture('buy_activation'), $fixture('check_waiting'), $fixture('check_received')));
        putenv('FIVESIM_API_KEY=five-test-key');
        $app->db->where('api_type', 'HEROSMS')->update('providers', array('api_type' => 'FIVESIM',
            'api_url' => 'https://5sim.net/v1', 'retry_policy' => null));
        $app->db->where('code', 'NG-WHATSAPP')->update('number_products', array('provider_product' => 'whatsapp'));
        $res = $app->numberservice->reserve($user, self::input());
        $this->assertSame('UNCONFIRMED', $app->numberservice->cancel($res['number'])['code']);
        $this->assertSame('HAS_CODE', $app->numberservice->cancel($res['number'])['code']);
        $this->assertSame('SUCCESSFUL', $app->Service_transaction_model->find_by_id($res['transaction']->id)->status);
        $this->assertSame('9550.00000000', $app->balance($user));
        $this->assertCount(1, $app->rows('otp_messages'));
    }

    public function testStaffCanAttachAnIndependentlyVerifiedActivationAndContinuePolling()
    {
        $first_page = self::response(array('data' => array(), 'meta' => array('hasMore' => true)));
        list($app, $user, $http) = $this->app(array(self::response('', 0), $first_page,
            self::active(), self::inbox(), self::inbox(array(self::sms()))));
        $purchase = $app->numberservice->reserve($user, self::input());
        $this->assertTrue($purchase['uncertain']);
        $attached = $app->numberservice->reconcile_herosms($purchase['transaction']->id, '000123456789', self::review());
        $this->assertTrue($attached['ok']);
        $this->assertSame('123456789', $attached['number']->provider_order_id);
        $this->assertSame('+2348012345678', $attached['number']->msisdn);
        $this->assertSame('PROCESSING', $app->Service_transaction_model->find_by_id($purchase['transaction']->id)->status);
        $this->assertSame('123456789', $app->Service_transaction_model->find_by_id($purchase['transaction']->id)->provider_reference);
        $this->assertCount(1, $app->rows('number_activation_claims'));
        $this->assertSame('numbers.herosms_attached', $app->rows('audit_logs')[0]['action']);
        $this->assertStringContainsString('page=2', $http->calls[2]['url']);
        $this->assertStringContainsString('search=123456789', $http->calls[2]['url']);
        $poll = $app->numberservice->poll($attached['number']);
        $this->assertTrue($poll['ok']);
        $this->assertSame('SUCCESSFUL', $app->Service_transaction_model->find_by_id($purchase['transaction']->id)->status);
        $this->assertSame('471925', $poll['number']->last_code);
        $this->assertSame('9550.00000000', $app->balance($user));
    }

    public function testRecoveryWithSmsCommitsClaimSettlementAndAuditTogether()
    {
        $message = self::sms();
        list($app, $user,) = $this->app(array(self::response('', 0),
            self::active(array('otpLast' => $message, 'otpTotalCount' => 1)), self::inbox(array($message))));
        $purchase = $app->numberservice->reserve($user, self::input());
        $attached = $app->numberservice->reconcile_herosms($purchase['transaction']->id, '123456789', self::review());
        $this->assertTrue($attached['ok']);
        $this->assertSame('SUCCESSFUL', $app->Service_transaction_model->find_by_id($purchase['transaction']->id)->status);
        $this->assertSame('RECEIVED', $attached['number']->status);
        $this->assertSame('471925', $attached['number']->last_code);
        $this->assertCount(1, $app->rows('otp_messages'));
        $this->assertCount(1, $app->rows('number_activation_claims'));
        $this->assertCount(1, $app->rows('audit_logs'));
        $this->assertSame('9550.00000000', $app->balance($user));
    }

    public function testFailedRecoveryAuditRollsBackTheClaimNumberAndSms()
    {
        list($app, $user,) = $this->app(array(self::response('', 0), self::active(), self::inbox(array(self::sms()))));
        $purchase = $app->numberservice->reserve($user, self::input());
        $app->Audit_log_model = new HeroSmsBrokenAudit();
        $result = $app->numberservice->reconcile_herosms($purchase['transaction']->id, '123456789', self::review());
        $this->assertSame('DB_ERROR', $result['code']);
        $this->assertSame('PROCESSING', $app->Service_transaction_model->find_by_id($purchase['transaction']->id)->status);
        $this->assertSame('', $app->Virtual_number_model->find_by_id($purchase['number']->id)->msisdn);
        $this->assertCount(0, $app->rows('number_activation_claims'));
        $this->assertCount(0, $app->rows('otp_messages'));
        $this->assertSame('9550.00000000', $app->balance($user));
    }

    public function testActivationCanNeverBeAssignedToTwoCustomers()
    {
        list($app, $user,) = $this->app(array(self::purchase(), self::response('', 0),
            self::active(), self::inbox()));
        $first = $app->numberservice->reserve($user, self::input('hero:owner'));
        $second_user = $app->register('other_hero_customer', 'other-hero@example.test');
        $app->credit($second_user, '1000');
        $second = $app->numberservice->reserve($second_user, self::input('hero:other'));
        $attached = $app->numberservice->reconcile_herosms($second['transaction']->id, '000123456789', self::review());
        $this->assertSame('CONFLICT', $attached['code']);
        $this->assertSame('+2348012345678', $first['number']->msisdn);
        $this->assertSame('', $app->Virtual_number_model->find_by_id($second['number']->id)->msisdn);
        $this->assertCount(1, $app->rows('number_activation_claims'));
        $this->assertCount(0, $app->rows('audit_logs'));
    }

    public function testDuplicatePurchaseResponseIsHeldForReviewNotExposedAgain()
    {
        list($app, $user,) = $this->app(array(self::purchase(), self::purchase()));
        $one = $app->numberservice->reserve($user, self::input('hero:one'));
        $two = $app->numberservice->reserve($user, self::input('hero:two'));
        $this->assertFalse($one['uncertain']);
        $this->assertTrue($two['uncertain']);
        $this->assertSame('PROCESSING', $two['transaction']->status);
        $this->assertSame('', $two['number']->msisdn);
        $this->assertSame(null, $two['transaction']->provider_reference);
        $this->assertCount(1, $app->rows('number_activation_claims'));
        $calls = $app->Provider_transaction_model->for_transaction($two['transaction']->id);
        $this->assertSame('123456789', $calls[0]->provider_reference);
    }

    public function testRecoveryRequiresStaffConfirmationOriginalCredentialAndSnapshot()
    {
        list($app, $user, $http) = $this->app(array(self::response('', 0)));
        $purchase = $app->numberservice->reserve($user, self::input());
        $tx_id = $purchase['transaction']->id;
        $this->assertSame('REVIEW_REQUIRED', $app->numberservice->reconcile_herosms($tx_id, '123456789', array())['code']);
        $this->assertSame('BAD_REFERENCE', $app->numberservice->reconcile_herosms($tx_id, '../123', self::review())['code']);
        putenv('HEROSMS_API_KEY=some-other-account');
        $this->assertSame('RECONCILIATION_REQUIRED', $app->numberservice->reconcile_herosms($tx_id, '123456789', self::review())['code']);
        putenv('HEROSMS_API_KEY=unit-test-customer-key');
        $meta = json_decode($purchase['transaction']->metadata, true);
        unset($meta['herosms_country']);
        $app->db->where('id', $tx_id)->update('service_transactions', array('metadata' => json_encode($meta)));
        $this->assertSame('NOT_ELIGIBLE', $app->numberservice->reconcile_herosms($tx_id, '123456789', self::review())['code']);
        $this->assertCount(1, $http->calls);
        $this->assertSame('9550.00000000', $app->balance($user));
    }

    public function testRecoveryRejectsMismatchedOrExpiredActivations()
    {
        $start = time();
        foreach (array(
            array('country' => 38), array('service' => 'tg'), array('verificationType' => 'voice'),
            array('subtype' => 2), array('subtype' => null), array('phone' => 'no-number'),
            array('createdAt' => gmdate('Y-m-d\TH:i:s\Z', $start - 3600)),
            array('expiredAt' => gmdate('Y-m-d\TH:i:s\Z', $start - 1)),
            array('createdAt' => gmdate('Y-m-d\TH:i:s\Z', $start),
                  'expiredAt' => gmdate('Y-m-d\TH:i:s\Z', $start + 24 * 3600)),
        ) as $override) {
            list($adapter, $http) = $this->adapter(array(self::active($override)));
            $result = $adapter->lookup_active_activation('123456789', array('country' => '19', 'service' => 'wa'), gmdate('Y-m-d H:i:s'));
            $this->assertSame('ACTIVATION_MISMATCH', $result['code']);
            $this->assertCount(1, $http->calls);
        }
    }

    public function testRecoveryCannotAttachAfterConcurrentStaffRefund()
    {
        list($app, $user, $http) = $this->app(array(self::response('', 0)));
        $purchase = $app->numberservice->reserve($user, self::input());
        $refund = null;
        $http->enqueue(function () use ($app, $purchase, &$refund) {
            $refund = $app->transactionengine->transition($purchase['transaction']->id, 'REFUNDED', 'ADMIN', 'Vendor checked',
                array('number_manual_refund' => true, 'number_vendor_checked' => true,
                      'number_audit' => array('actor_id' => 1)));
            return self::active();
        });
        $http->enqueue(self::inbox());
        $res = $app->numberservice->reconcile_herosms($purchase['transaction']->id, '123456789', self::review());
        $this->assertTrue($refund['ok']);
        $this->assertSame('CONFLICT', $res['code']);
        $this->assertSame('REFUNDED', $app->Virtual_number_model->find_by_id($purchase['number']->id)->status);
        $this->assertCount(0, $app->rows('number_activation_claims'));
        $this->assertSame('10000.00000000', $app->balance($user));
    }

    public function testPinnedDisabledProviderDoesNotFallThroughToAnotherVendor()
    {
        list($app, $user, $http) = $this->app();
        $app->db->where('api_type', 'HEROSMS')->update('providers', array('status' => 'INACTIVE'));
        $res = $app->numberservice->reserve($user, self::input());
        $this->assertSame('NO_PROVIDER', $res['code']);
        $this->assertSame('10000.00000000', $app->balance($user));
        $this->assertCount(0, $http->calls);
    }
}

class HeroSmsDuplicateClaimDb
{
    public $db_debug = true;
    private $mode;
    public function __construct($mode) { $this->mode = $mode; }
    public function where($key, $value) { return $this; }
    public function get($table) { return new FakeDbResult(array()); }
    public function insert($table, array $data) {
        if ($this->mode === 'throw') throw new RuntimeException('duplicate');
        return false;
    }
}

class HeroSmsMigrationDb
{
    public $indexes = array();
    public $added = array();
    public $fail_index;
    public function query($sql, $binds = array()) {
        if (strpos($sql, 'SELECT COUNT(*) AS n FROM information_schema.STATISTICS') === 0) {
            return new FakeDbResult(array((object)array('n' => isset($this->indexes[$binds[1]]) ? 1 : 0)));
        }
        if (preg_match('/^ALTER TABLE (\\w+) ADD INDEX (\\w+)/', $sql, $m)) {
            if ($this->fail_index === $m[2]) { $this->fail_index = null; return false; }
            if (isset($this->indexes[$m[2]])) throw new RuntimeException('duplicate index');
            $this->indexes[$m[2]] = $m[1];
            $this->added[$m[2]] = ($this->added[$m[2]] ?? 0) + 1;
        } elseif (preg_match('/^ALTER TABLE \\w+ DROP INDEX (\\w+)/', $sql, $m)) {
            unset($this->indexes[$m[1]]);
        }
        return true;
    }
}

class HeroSmsProviderRace
{
    private $real;
    private $before_lock;
    public function __construct($real, $before_lock) { $this->real = $real; $this->before_lock = $before_lock; }
    public function find_for_update($id) {
        if ($this->before_lock) {
            $callback = $this->before_lock;
            $this->before_lock = null;
            $callback($id);
        }
        return $this->real->find_for_update($id);
    }
    public function __call($method, $args) { return call_user_func_array(array($this->real, $method), $args); }
}

class HeroSmsBrokenAudit
{
    public function record(...$args) { return false; }
}

/** Simulate CI3's nesting: only the outermost commit or rollback reaches the driver. */
class HeroSmsCiDepthFakeDb extends FakeDb
{
    private $depth = 0;
    public function trans_begin() {
        if ($this->depth === 0 && !parent::trans_begin()) return false;
        $this->depth++;
        return true;
    }
    public function trans_start() { return $this->trans_begin(); }
    public function trans_active() { return $this->depth > 0; }
    public function trans_commit() {
        if ($this->depth === 0) return false;
        if ($this->depth > 1) { $this->depth--; return true; }
        if (!parent::trans_commit()) return false;
        $this->depth = 0;
        return true;
    }
    public function trans_rollback() {
        if ($this->depth === 0) return false;
        if ($this->depth > 1) { $this->depth--; return true; }
        if (!parent::trans_rollback()) return false;
        $this->depth = 0;
        return true;
    }
    public function trans_complete() {
        if (!$this->trans_status()) { $this->trans_rollback(); return false; }
        return $this->trans_commit();
    }
}

class HeroSmsNestedThrowLedger
{
    private $real;
    private $db;
    public function __construct($real, $db) { $this->real = $real; $this->db = $db; }
    public function charge($wallet_id, ...$args) {
        $this->db->trans_start();
        $this->db->where('id', $wallet_id)->update('wallets', array('balance' => '0.00000000'));
        throw new RuntimeException('simulated exception inside the nested ledger transaction');
    }
    public function __call($method, $args) { return call_user_func_array(array($this->real, $method), $args); }
}

class HeroSmsFailChargeLinkModel
{
    private $real;
    private $throws;
    public function __construct($real, $throws) { $this->real = $real; $this->throws = $throws; }
    public function update_fields($id, array $fields) {
        if (isset($fields['wallet_transaction_id'])) {
            if ($this->throws) throw new RuntimeException('simulated charge link failure');
            return false;
        }
        return $this->real->update_fields($id, $fields);
    }
    public function __call($method, $args) { return call_user_func_array(array($this->real, $method), $args); }
}

class HeroSmsFailProcessingModel
{
    private $real;
    private $fail = true;
    public function __construct($real) { $this->real = $real; }
    public function transition($id, $from, array $fields) {
        if ($this->fail && ($fields['status'] ?? '') === 'PROCESSING') {
            $this->fail = false;
            return false;
        }
        return $this->real->transition($id, $from, $fields);
    }
    public function __call($method, $args) { return call_user_func_array(array($this->real, $method), $args); }
}

class HeroSmsFailDispatchMarkerModel
{
    private $real;
    private $throws;
    public function __construct($real, $throws) { $this->real = $real; $this->throws = $throws; }
    public function update_for_transaction($id, array $fields) {
        $extra = json_decode((string)($fields['extra'] ?? ''), true);
        if (is_array($extra) && !empty($extra['reconciliation_required'])) {
            if ($this->throws) throw new RuntimeException('simulated dispatch marker failure');
            return false;
        }
        return $this->real->update_for_transaction($id, $fields);
    }
    public function __call($method, $args) { return call_user_func_array(array($this->real, $method), $args); }
}

class HeroSmsFailInboxMarkerModel
{
    private $real;
    private $fail = true;
    public function __construct($real) { $this->real = $real; }
    public function update_fields($id, array $fields) {
        $extra = json_decode((string)($fields['extra'] ?? ''), true);
        if ($this->fail && is_array($extra) && !empty($extra['inbox_check_token'])) {
            $this->fail = false;
            return false;
        }
        return $this->real->update_fields($id, $fields);
    }
    public function __call($method, $args) { return call_user_func_array(array($this->real, $method), $args); }
}

class HeroSmsFailOnceSettlementEngine
{
    private $real;
    private $fail = true;
    public function __construct($real) { $this->real = $real; }
    public function transition($id, $status, ...$args) {
        if ($this->fail && $status === 'SUCCESSFUL') {
            $this->fail = false;
            return array('ok' => false, 'code' => 'DB_ERROR');
        }
        return $this->real->transition($id, $status, ...$args);
    }
    public function __call($method, $args) { return call_user_func_array(array($this->real, $method), $args); }
}

class HeroSmsFailOnceNumberModel
{
    private $real;
    private $fail = true;
    public function __construct($real) { $this->real = $real; }
    public function update_fields($id, array $fields) {
        if ($this->fail && ($fields['status'] ?? '') === 'CANCELLED') {
            $this->fail = false;
            throw new RuntimeException('simulated reservation update failure');
        }
        return $this->real->update_fields($id, $fields);
    }
    public function __call($method, $args) { return call_user_func_array(array($this->real, $method), $args); }
}

class HeroSmsFailOnceOtpModel
{
    private $real;
    private $fail = true;
    public function __construct($real) { $this->real = $real; }
    public function record($id, array $sms) {
        if ($this->fail) { $this->fail = false; throw new RuntimeException('simulated write failure'); }
        return $this->real->record($id, $sms);
    }
    public function count_for_number($id) { return $this->real->count_for_number($id); }
}

/** Strict scripted transport. Any unexpected network call fails the test. */
class HeroSmsTestHttp
{
    public $calls = array();
    private $script;
    public function __construct(array $script) { $this->script = $script; }
    public function enqueue($response) { $this->script[] = $response; }
    public function get($url, $headers = array(), $options = array())
    {
        return $this->request('GET', $url, null, $headers, $options);
    }
    public function request($method, $url, $data = null, $headers = array(), $options = array())
    {
        $this->calls[] = compact('method', 'url', 'data', 'headers', 'options');
        if (!$this->script) throw new RuntimeException('Unscripted provider HTTP call');
        $next = array_shift($this->script);
        if ($next instanceof Throwable) throw $next;
        if (is_callable($next)) return $next();
        return $next;
    }
}
