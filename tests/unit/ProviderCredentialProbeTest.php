<?php
use PHPUnit\Framework\TestCase;

/**
 * "Credentials saved, but the connection test failed: Invalid API secret key."
 *
 * An operator rotated their StandardVTU key, the save succeeded and the probe
 * came back with a rejection — plus advice to "check the key", which was the
 * one thing that was not wrong. Two real causes hid behind that message:
 *
 *  1. The paste. Vendor dashboards show the *header* (`Authorization: Token …`),
 *     the docs show `Bearer …`, and a copied line often keeps a quote or a
 *     trailing newline. Every one of those was sent verbatim.
 *  2. The API version. StandardVTU documents `/api` in every example and
 *     `/api/v1` in its switcher; a key issued for one is refused by the other
 *     with exactly that sentence.
 *
 * These tests drive the real ProviderSyncService against scripted HTTP: the
 * key normalisation, the version probe that pins the one that answers, and the
 * rule that a timeout must never be retried three times.
 */
class ProviderCredentialProbeTest extends TestCase
{
    private static $root;

    public static function setUpBeforeClass(): void
    {
        self::$root = dirname(dirname(__DIR__));
        if (!defined('BASEPATH')) define('BASEPATH', self::$root.'/system/');
        if (!defined('APPPATH')) define('APPPATH', self::$root.'/application/');
        if (!class_exists('CI_Model')) eval('#[AllowDynamicProperties] class CI_Model { public $db; }');
        if (!function_exists('get_instance')) {
            eval('function &get_instance(){ return $GLOBALS["__fake_ci"]; }');
        }
        if (!function_exists('log_message')) eval('function log_message($l,$m){}');
        require_once self::$root.'/application/helpers/marvy_helper.php';
        require_once self::$root.'/application/libraries/Provider_manager.php';
        require_once self::$root.'/application/libraries/ProviderSyncService.php';
        require_once self::$root.'/application/libraries/StandardVtuNgAdapter.php';
        require_once self::$root.'/application/libraries/BestdataAdapter.php';
    }

    protected function setUp(): void
    {
        ProbeFakeCI::reset();
    }

    /* ------------------------- what a paste looks like ------------------- */

    /**
     * A real key never contains whitespace, quotes or an "Authorization"
     * prefix, so stripping them is lossless — and it is what makes a correct
     * key work after it was pasted from the vendor's own docs.
     */
    public function testThePastedSecretIsReducedToTheSecret()
    {
        $key = 'sk_live_9f8a7b6c5d4e3f2a1b0c';
        $pastes = array(
            $key,
            ' '.$key."\n",
            '"'.$key.'"',
            "'".$key."'",
            'Authorization: Token '.$key,
            'authorization:token '.$key,
            'Token '.$key,
            'token='.$key,
            'Bearer '.$key,
            'API-KEY: '.$key,
            '<'.$key.'>',
            "sk_live_9f8a7b6c\n5d4e3f2a1b0c",
        );
        foreach ($pastes as $paste) {
            $this->assertSame($key, provider_api_key($paste), 'normalising '.$paste);
        }
    }

    /** A JSON credential blob still yields its secret; nothing else is invented. */
    public function testAJsonBlobYieldsItsSecretAndEmptyStaysEmpty()
    {
        $this->assertSame('live_key', provider_api_key('{"api_key":"live_key","public_key":"PK_1"}'));
        $this->assertSame('', provider_api_key(''));
        $this->assertSame('', provider_api_key(null));
        $this->assertSame('', provider_api_key('   '));
    }

    /** The adapter must send the bare secret, never the pasted header. */
    public function testTheAdapterSendsTheBareSecretInTheHeader()
    {
        $http = new ProbeRoutedHttp(array('/api/balance' => array(
            'code' => 200,
            'body' => array('status' => 'success', 'data' => array('wallet_balance' => 4200, 'currency' => 'NGN')),
        )));
        $provider = $this->standardvtu_provider('Authorization: Token sk_live_abc123');
        $adapter = new StandardVtuNgAdapter($provider, $http);
        $adapter->balance();

        $this->assertSame('Authorization: Token sk_live_abc123', trim(explode("\n", $http->calls[0]['headers'][0])[0]),
            'the header must carry the secret once, with no second prefix');
        $this->assertContains('Authorization: Token sk_live_abc123', $http->calls[0]['headers']);
    }

    /**
     * What gets stored is the secret, not the paste — otherwise the row keeps
     * a key that only works because a reader cleaned it up, and every other
     * reader (a CLI, a new adapter) meets the header again.
     */
    public function testSavingCredentialsStoresTheBareSecret()
    {
        require_once self::$root.'/application/libraries/ProviderSyncService.php';
        $method = new ReflectionMethod('ProviderSyncService', 'credential_payload');
        $method->setAccessible(true);
        $service = (new ReflectionClass('ProviderSyncService'))->newInstanceWithoutConstructor();

        $this->assertSame('sk_live_abc123', $method->invoke($service, array(
            'api_type' => 'STANDARDVTU_NG', 'api_key' => 'Authorization: Token sk_live_abc123',
        )));
        $this->assertSame('sk_live_abc123', $method->invoke($service, array(
            'api_type' => 'BESTDATA', 'api_key' => "  'sk_live_abc123'\r\n",
        )));

        // A multi-field vendor keeps its halves, each normalised.
        $vtpass = json_decode($method->invoke($service, array(
            'api_type' => 'VTPASS', 'api_key' => 'Authorization: Token abc',
            'public_key' => 'PK_1', 'secret_key' => 'SK_1',
        )), true);
        $this->assertSame('abc', $vtpass['api_key']);
        $this->assertSame('PK_1', $vtpass['public_key']);
        $this->assertSame('SK_1', $vtpass['secret_key']);
    }

    /* --------------------------- the version probe ----------------------- */

    /**
     * The reported failure, end to end: the key is rejected on `/api` and
     * accepted on `/api/v1`. The probe must find that out, pin it, and say so —
     * instead of blaming the key.
     */
    public function testAKeyForAnotherApiVersionIsPinnedInsteadOfBlamed()
    {
        $http = new ProbeRoutedHttp(array(
            '/api/balance'    => array('code' => 401, 'body' => array(
                'status' => 'error', 'message' => 'Invalid API secret key.')),
            '/api/v1/balance' => array('code' => 200, 'body' => array(
                'status' => 'success', 'data' => array('wallet_balance' => 18500.5, 'currency' => 'NGN'))),
        ));
        $provider = $this->standardvtu_provider('sk_live_abc123');
        $ci = new ProbeFakeCI($http, $provider);

        $service = new ProviderSyncService();
        $res = $service->test_connection($provider);

        $this->assertTrue($res['ok'], $res['error'] ?? 'probe failed');
        $this->assertSame('18500.5', $res['balance']);
        $this->assertSame('v1', $res['api_version']);
        $this->assertSame('https://standardvtu.com.ng/api/v1', $res['endpoint']);
        $this->assertStringContainsString('works on /api/v1', $res['note']);
        $this->assertSame('Invalid API secret key.', $res['versions_tried']['api']);

        // Pinned, so purchases use the version that answered as well.
        $pinned = null;
        foreach ($ci->Provider_model->updates as $update) {
            if (array_key_exists('retry_policy', $update)) $pinned = json_decode($update['retry_policy'], true);
        }
        $this->assertSame('v1', $pinned['standardvtu_ng']['api_version'] ?? null);
        $this->assertSame('ONLINE', $ci->Provider_model->health[0]['status']);
        $this->assertSame('provider.api_version_pinned', $ci->Audit_log_model->rows[0]['action']);
        $this->assertArrayNotHasKey('api_key', $ci->Audit_log_model->rows[0]['after'],
            'the key itself is never written to the audit log');
    }

    /** A pinned row that fails also tries the other documented versions. */
    public function testAPinnedRowStillTriesTheOtherVersions()
    {
        $http = new ProbeRoutedHttp(array(
            '/api/v2/balance' => array('code' => 401, 'body' => array(
                'status' => 'error', 'message' => 'Invalid API secret key.')),
            '/api/balance'    => array('code' => 200, 'body' => array(
                'status' => 'success', 'data' => array('wallet_balance' => 10, 'currency' => 'NGN'))),
        ));
        $provider = $this->standardvtu_provider('sk_live_abc123',
            array('standardvtu_ng' => array('api_version' => 'v2')));
        $ci = new ProbeFakeCI($http, $provider);

        $res = (new ProviderSyncService())->test_connection($provider);

        $this->assertTrue($res['ok'], $res['error'] ?? 'probe failed');
        $this->assertSame('', $res['api_version'], 'the documented /api answered');
        $this->assertSame('10', $res['balance']);
    }

    /**
     * When the key really is wrong, say what was tried — and keep the vendor's
     * own words, because they are what the vendor's support desk asks for.
     */
    public function testAKeyRejectedOnEveryVersionReportsEachAttempt()
    {
        $rejection = array('code' => 401, 'body' => array(
            'status' => 'error', 'message' => 'Invalid API secret key.'));
        $http = new ProbeRoutedHttp(array(
            '/api/balance'    => $rejection,
            '/api/v1/balance' => $rejection,
            '/api/v2/balance' => $rejection,
        ));
        $provider = $this->standardvtu_provider('sk_live_wrong');
        $ci = new ProbeFakeCI($http, $provider);

        $res = (new ProviderSyncService())->test_connection($provider);

        $this->assertFalse($res['ok']);
        $this->assertSame('Invalid API secret key.', $res['error']);
        $this->assertSame(array('api', 'v1', 'v2'), array_keys($res['versions_tried']));
        $this->assertSame(3, count($http->calls), 'each documented version asked once');
        $this->assertSame('OFFLINE', $ci->Provider_model->health[0]['status']);
        $this->assertSame(array(), array_filter($ci->Provider_model->updates, function ($u) {
            return array_key_exists('retry_policy', $u);
        }), 'nothing is pinned when nothing answered');
    }

    /** A timeout is not an auth failure: three more calls would help nobody. */
    public function testATimeoutIsNotRetriedAcrossVersions()
    {
        $http = new ProbeRoutedHttp(array('/api/balance' => array('code' => 0, 'body' => '{}')));
        $provider = $this->standardvtu_provider('sk_live_abc123');
        new ProbeFakeCI($http, $provider);

        $res = (new ProviderSyncService())->test_connection($provider);

        $this->assertFalse($res['ok']);
        $this->assertCount(1, $http->calls, 'an unreachable vendor is asked once');
        $this->assertArrayNotHasKey('versions_tried', $res);
    }

    /* ------------------------------- helpers ----------------------------- */

    private function standardvtu_provider($key, array $policy = null)
    {
        return (object)array(
            'id' => 7,
            'public_id' => 'PROV0000000000000000000077',
            'name' => 'StandardVTU',
            'api_type' => 'STANDARDVTU_NG',
            'api_url' => 'https://standardvtu.com.ng/api',
            'api_key_encrypted' => $key,
            'retry_policy' => $policy === null ? null : json_encode($policy),
            'status' => 'ACTIVE',
            'currency' => 'NGN',
            'timeout_ms' => 15000,
        );
    }
}

/** Scripted HTTP: first matching path wins, everything else 404s. */
class ProbeRoutedHttp
{
    public $calls = array();
    private $routes;

    public function __construct(array $routes) { $this->routes = $routes; }

    public function get($url, $headers = array(), $options = array())
    {
        return $this->reply($url, $headers, null);
    }

    public function post($url, $data = null, $headers = array(), $options = array())
    {
        return $this->reply($url, $headers, $data);
    }

    private function reply($url, $headers, $data)
    {
        $path = (string)parse_url($url, PHP_URL_PATH);
        $this->calls[] = array('url' => $url, 'path' => $path, 'headers' => $headers, 'data' => $data);
        $route = isset($this->routes[$path]) ? $this->routes[$path]
            : array('code' => 404, 'body' => array('status' => 'error', 'message' => 'not found'));
        return array(
            'http_code' => $route['code'],
            'body'      => is_array($route['body']) ? json_encode($route['body']) : (string)$route['body'],
            'error'     => null,
        );
    }
}

class ProbeFakeCI
{
    public static $instance;
    public $load, $db, $input, $Provider_model, $Provider_service_model;
    public $provider_manager, $encryptionservice, $securehttpclient, $Audit_log_model, $authservice;
    private $http;

    public static function reset() { self::$instance = null; }

    public function __construct($http, $provider)
    {
        $this->http = $http;
        self::$instance = $this;
        $GLOBALS['__fake_ci'] = $this;
        $this->load = new ProbeFakeLoader($this);
        $this->db = new ProbeFakeDb();
        $this->input = new class {
            public function ip_address() { return '127.0.0.1'; }
            public function user_agent() { return 'phpunit'; }
        };
        $this->Provider_model = new ProbeProviderModel($provider);
        $this->Provider_service_model = new stdClass();
        $this->encryptionservice = new class {
            /** Store-as-is, exactly like the encrypted column after open(). */
            public function open($v) { return $v; }
        };
        $this->Audit_log_model = new ProbeAuditLog();
        $this->authservice = null;
        $this->securehttpclient = $http;
        $this->provider_manager = new ProbeManager($http);
    }

    public function request_id() { return 'REQ-TEST'; }
}

class ProbeFakeLoader
{
    private $ci;
    public function __construct($ci) { $this->ci = $ci; }
    public function library($n = '', $p = null, $o = null)
    {
        if (is_array($n)) {
            foreach ($n as $one) $this->library($one);
            return $this;
        }
        return $this;
    }
    public function model($n = '', $a = null, $d = false)
    {
        if (is_array($n)) {
            foreach ($n as $one) $this->model($one);
            return $this;
        }
        // Provider_model is the one the service reads back after a write.
        if (strcasecmp((string)$n, 'Audit_log_model') === 0 && !isset($this->ci->Audit_log_model)) {
            $this->ci->Audit_log_model = new ProbeAuditLog();
        }
        return $this;
    }
    public function helper($n = '') { return $this; }
}

class ProbeFakeDb
{
    public function trans_start() {}
    public function trans_complete() {}
}

class ProbeProviderModel
{
    public $health = array(), $updates = array();
    private $provider;

    public function __construct($provider) { $this->provider = $provider; }

    public function find_by_id($id) { return $this->provider; }
    public function find_by_public_id($public_id) { return $this->provider; }

    public function record_health($id, $status, $ms, $error = null)
    {
        $this->health[] = array('status' => $status, 'ms' => $ms, 'error' => $error);
    }

    public function update_provider($id, array $data)
    {
        $this->updates[] = $data;
        foreach ($data as $key => $value) {
            if (property_exists($this->provider, $key)) $this->provider->$key = $value;
        }
    }
}

class ProbeAuditLog
{
    public $rows = array();
    public function record($actor, $action, $table, $row_id, $before, $after, $ip, $ua, $request_id)
    {
        $this->rows[] = array('action' => $action, 'table' => $table, 'row_id' => $row_id,
            'before' => $before, 'after' => $after);
    }
}

class ProbeManager
{
    private $http;
    public function __construct($http) { $this->http = $http; }

    public function adapter($provider, $family = 'VTU')
    {
        $type = strtoupper((string)($provider->api_type ?? ''));
        if ($type === 'STANDARDVTU_NG') return new StandardVtuNgAdapter($provider, $this->http);
        if ($type === 'BESTDATA') return new BestdataAdapter($provider, $this->http);
        throw new RuntimeException('No probe adapter for '.$type);
    }
}
