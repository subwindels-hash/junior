<?php
use PHPUnit\Framework\TestCase;

/**
 * End-to-end checks for the StandardVTU service expansion:
 * seed/migration 066 data integrity, MockVtuAdapter extended capabilities,
 * VtuService pricing/validation/phone fallback, CatalogueService fee-range
 * rules, and customer/admin UI wiring.
 */
class StandardVtuServicesTest extends TestCase
{
    private static $root;

    public static function setUpBeforeClass(): void
    {
        self::$root = dirname(dirname(__DIR__));
        if (!defined('BASEPATH')) define('BASEPATH', self::$root.'/system/');
        if (!defined('APPPATH')) define('APPPATH', self::$root.'/application/');
        if (!class_exists('CI_Model')) eval('class CI_Model {}');
        if (!function_exists('get_instance')) {
            eval('function &get_instance() { return $GLOBALS["__fake_ci"]; }');
        }
        if (!function_exists('log_message')) eval('function log_message($l, $m) {}');
        if (!function_exists('marvy_public_id')) {
            require_once self::$root.'/application/helpers/marvy_helper.php';
        }
        require_once self::$root.'/application/libraries/Seeder.php';
        require_once self::$root.'/application/seeds/Core_seeder.php';
        require_once self::$root.'/application/libraries/StandardVtuNgTools.php';
        require_once self::$root.'/application/libraries/VtuProviderInterface.php';
        require_once self::$root.'/application/libraries/MockVtuAdapter.php';
    }

    public function testStandardVtuCatalogueSeedIsConsistentAndInactive()
    {
        $networks = Core_seeder::standardvtu_networks();
        $products = Core_seeder::standardvtu_products();

        $codes = array();
        foreach ($networks as $n) {
            $this->assertCount(4, $n);
            $codes[$n[0]] = $n[2];
        }
        $this->assertSame(count($networks), count($codes), 'duplicate network codes');
        foreach (array('IBEDC', 'KEDCO', 'NABTEB', 'MTN-RPIN', 'MTN-DPIN', 'BULK-SMS', 'SVT-IG', 'BET9JA', 'VCARD-USD', 'VCARD-NGN') as $req) {
            $this->assertArrayHasKey($req, $codes, "missing network {$req}");
        }

        $seen = array();
        foreach ($products as $p) {
            $this->assertArrayHasKey($p['network'], $codes, "unknown network {$p['network']}");
            $this->assertSame($codes[$p['network']], $p['service_type'], "type mismatch on {$p['code']}");
            $k = $p['service_type'].':'.$p['code'];
            $this->assertArrayNotHasKey($k, $seen, "duplicate product {$k}");
            $seen[$k] = true;
            if (array_key_exists('price', $p) && $p['price'] !== null) {
                $this->assertMatchesRegularExpression('/^\d+\.\d{8}$/', $p['price']);
            }
        }

        $mig = file_get_contents(self::$root.'/application/migrations/066_standardvtu_services.php');
        $this->assertStringContainsString("'is_active'        => 0", $mig);
        $this->assertStringContainsString("'is_active'       => 0", $mig);

        $sql = file_get_contents(self::$root.'/database/upgrade-066-standardvtu-services.sql');
        $this->assertStringContainsString('MIN(version) IN (65,66)', $sql);
        $this->assertStringContainsString('UPDATE migrations SET version=66 WHERE version=65', $sql);
        $this->assertStringNotContainsString(', 1, ', $sql, 'upgrade 066 must not auto-activate rows');
    }

    public function testMockVtuAdapterSupportsAllSixExtendedServices()
    {
        $mock = new MockVtuAdapter((object)array('id' => 1, 'api_type' => 'MOCK'));

        $rpin = $mock->recharge_pin(array('network_code' => 'MTN-RPIN', 'amount' => 100, 'quantity' => 2, 'reference' => 'R1'));
        $this->assertTrue($rpin['ok']);
        $this->assertSame('SUCCESSFUL', $rpin['status'] ?? 'SUCCESSFUL');
        $this->assertCount(2, $rpin['detail']['extra']['pins']);

        $dpin = $mock->data_pin(array('network_code' => 'GLO-DPIN', 'plan_code' => 'glo-1gb', 'quantity' => 2, 'reference' => 'D1'));
        $this->assertTrue($dpin['ok']);
        $this->assertCount(2, $dpin['detail']['extra']['pins']);

        $sms = $mock->bulk_sms(array('sender_name' => 'TEST', 'recipients' => '08031230001', 'message' => 'Hi', 'reference' => 'S1'));
        $this->assertTrue($sms['ok']);
        $this->assertSame('SUCCESSFUL', $sms['status'] ?? 'SUCCESSFUL');

        $smm = $mock->smm(array('network_code' => 'SVT-IG', 'variation_code' => 'followers', 'link' => 'https://instagram.com/a', 'quantity' => 100, 'reference' => 'M1'));
        $this->assertTrue($smm['ok']);
        $this->assertSame('SUCCESSFUL', $smm['status'] ?? 'SUCCESSFUL');

        $bet = $mock->betting(array('network_code' => 'BET9JA', 'customer_id' => 'U1', 'amount' => '1000', 'reference' => 'B1'));
        $this->assertTrue($bet['ok']);
        $this->assertSame('SUCCESSFUL', $bet['status'] ?? 'SUCCESSFUL');

        $card = $mock->virtual_card(array('card_type' => 'virtual', 'card_holder' => 'Ada', 'initial_funding' => '5000', 'reference' => 'C1'));
        $this->assertTrue($card['ok']);
        $this->assertNotEmpty($card['detail']['extra']['card_ref']);
        $this->assertNotEmpty($card['detail']['extra']['masked_pan']);

        $edu = $mock->education(array('exam_code' => 'WAEC', 'quantity' => 2, 'reference' => 'E1'));
        $this->assertTrue($edu['ok']);
        $this->assertCount(2, $edu['detail']['extra']['pins']);
    }

    public function testVtuServiceExtendedPricingAndEducationPhoneFallback()
    {
        if (!class_exists('Provider_manager')) {
            eval('class Provider_manager { const FAMILY_VTU = "VTU"; public static function supported_types($f) { return array("MOCK"); } }');
        }
        require_once self::$root.'/application/libraries/VtuService.php';
        $captured = array();

        $networks = array(
            'WAEC'      => (object)array('id' => 1, 'code' => 'WAEC',      'name' => 'WAEC',             'service_type' => 'EXAM_PIN',     'is_active' => 1, 'provider_id' => 1),
            'MTN-RPIN'  => (object)array('id' => 2, 'code' => 'MTN-RPIN',  'name' => 'MTN Recharge PIN', 'service_type' => 'RECHARGE_PIN', 'is_active' => 1, 'provider_id' => 1),
            'MTN-DPIN'  => (object)array('id' => 3, 'code' => 'MTN-DPIN',  'name' => 'MTN Data PIN',     'service_type' => 'DATA_PIN',     'is_active' => 1, 'provider_id' => 1),
            'BULK-SMS'  => (object)array('id' => 4, 'code' => 'BULK-SMS',  'name' => 'Bulk SMS',         'service_type' => 'BULK_SMS',     'is_active' => 1, 'provider_id' => 1),
            'SVT-IG'    => (object)array('id' => 5, 'code' => 'SVT-IG',    'name' => 'Instagram',        'service_type' => 'SMM',          'is_active' => 1, 'provider_id' => 1),
            'BET9JA'    => (object)array('id' => 6, 'code' => 'BET9JA',    'name' => 'Bet9ja',           'service_type' => 'BETTING',      'is_active' => 1, 'provider_id' => 1),
            'VCARD-USD' => (object)array('id' => 7, 'code' => 'VCARD-USD', 'name' => 'USD Card',         'service_type' => 'VIRTUAL_CARD', 'is_active' => 1, 'provider_id' => 1),
        );
        $products = array(
            'WAEC:WAEC-PIN'        => (object)array('id' => 1, 'network_id' => 1, 'service_type' => 'EXAM_PIN',     'code' => 'WAEC-PIN',      'provider_code' => 'waec',     'price' => '3500.00000000', 'provider_cost' => '3200.00000000', 'face_value' => '3500.00000000', 'min_amount' => null, 'max_amount' => null, 'is_active' => 1),
            'RECHARGE_PIN:MTN-100' => (object)array('id' => 2, 'network_id' => 2, 'service_type' => 'RECHARGE_PIN', 'code' => 'MTN-100',       'provider_code' => '100',      'price' => '105.00000000',  'provider_cost' => '98.00000000',   'face_value' => '100.00000000',  'min_amount' => null, 'max_amount' => null, 'is_active' => 1),
            'DATA_PIN:MTN-1G'      => (object)array('id' => 3, 'network_id' => 3, 'service_type' => 'DATA_PIN',     'code' => 'MTN-1G',        'provider_code' => 'mtn-1gb',  'price' => '700.00000000',  'provider_cost' => '650.00000000',  'face_value' => '700.00000000',  'min_amount' => null, 'max_amount' => null, 'is_active' => 1),
            'BULK_SMS:SMS'         => (object)array('id' => 4, 'network_id' => 4, 'service_type' => 'BULK_SMS',     'code' => 'SMS',           'provider_code' => 'bulk_sms', 'price' => '6.00000000',    'provider_cost' => null,            'face_value' => null,            'min_amount' => null, 'max_amount' => null, 'is_active' => 1),
            'SMM:IG-FOL'           => (object)array('id' => 5, 'network_id' => 5, 'service_type' => 'SMM',          'code' => 'IG-FOL',        'provider_code' => 'followers','price' => '2000.00000000', 'provider_cost' => null,            'face_value' => null,            'min_amount' => null, 'max_amount' => null, 'is_active' => 1),
            'BETTING:BET'          => (object)array('id' => 6, 'network_id' => 6, 'service_type' => 'BETTING',      'code' => 'BET',           'provider_code' => 'bet9ja',   'price' => '100.00000000',  'provider_cost' => '0.00000000',    'face_value' => null,            'min_amount' => '100.00000000',  'max_amount' => '100000.00000000', 'is_active' => 1),
            'VIRTUAL_CARD:VC'      => (object)array('id' => 7, 'network_id' => 7, 'service_type' => 'VIRTUAL_CARD', 'code' => 'VC',            'provider_code' => 'virtual',  'price' => '1000.00000000', 'provider_cost' => '0.00000000',    'face_value' => null,            'min_amount' => '2000.00000000', 'max_amount' => '200000.00000000', 'is_active' => 1),
        );

        $provider = (object)array('id' => 1, 'api_type' => 'MOCK', 'status' => 'ACTIVE');
        $adapter = new MockVtuAdapter($provider);

        $prev_ci = $GLOBALS['__fake_ci'] ?? null;
        $GLOBALS['__fake_ci'] = (object)array(
            'load' => new class { public function model($m) {} public function library($l) {} },
            'Vtu_network_model' => new class($networks) {
                private $rows; public function __construct($r) { $this->rows = $r; }
                public function find_by_code($c) { return $this->rows[strtoupper($c)] ?? null; }
            },
            'Vtu_product_model' => new class($products) {
                private $rows; public function __construct($r) { $this->rows = $r; }
                public function find_by_code($nid, $type, $code) {
                    foreach ($this->rows as $p) {
                        if ((int)$p->network_id === (int)$nid && $p->service_type === $type && strtoupper($p->code) === strtoupper($code)) return $p;
                    }
                    return null;
                }
                public function active_for($nid, $type) {
                    $out = array();
                    foreach ($this->rows as $p) if ((int)$p->network_id === (int)$nid && $p->service_type === $type) $out[] = $p;
                    return $out;
                }
            },
            'Vtu_transaction_model' => new class($captured) {
                public $captured; public function __construct(&$c) { $this->captured = &$c; }
                public function create($row) { $this->captured['detail'] = $row; return 1; }
                public function for_transaction($id) { return (object)array('id' => 1, 'extra' => $this->captured['detail']['extra'] ?? null); }
                public function update_for_transaction($tx_id, $d) { $this->captured['update'] = $d; return true; }
            },
            'Provider_model' => new class($provider) {
                private $p; public function __construct($p) { $this->p = $p; }
                public function find_by_id($id) { return $this->p; }
                public function find_by($w) { return array($this->p); }
            },
            'Provider_transaction_model' => new class { public function record($r) {} },
            'provider_manager' => new class($adapter) {
                private $a; public function __construct($a) { $this->a = $a; }
                public function adapter($p, $f) { return $this->a; }
            },
            'transactionengine' => new class($captured) {
                public $captured; public function __construct(&$c) { $this->captured = &$c; }
                public function execute($user, $params) {
                    $this->captured['params'] = $params;
                    ($params['detail'])(1);
                    $dispatch = ($params['dispatch'])((object)array('id' => 1, 'public_id' => 'TX1'));
                    $this->captured['dispatch'] = $dispatch;
                    return array('ok' => !empty($dispatch['ok']), 'status' => $dispatch['status'] ?? 'SUCCESSFUL', 'tx' => (object)array('id' => 1, 'public_id' => 'TX1'));
                }
            },
        );

        $svc = new VtuService();
        $user = (object)array('id' => 10, 'phone' => '08039998888');

        $this->assertTrue($svc->education($user, array('network' => 'WAEC', 'product' => 'WAEC-PIN', 'quantity' => 2))['ok']);
        $this->assertSame('08039998888', $captured['detail']['recipient']);
        $this->assertSame('7000.00000000', $captured['params']['amount']);
        $this->assertSame('6400.00000000', $captured['params']['provider_cost']);

        $this->assertTrue($svc->recharge_pin($user, array('network' => 'MTN-RPIN', 'product' => 'MTN-100', 'quantity' => 3))['ok']);
        $this->assertSame('315.00000000', $captured['params']['amount']);
        $this->assertSame('294.00000000', $captured['params']['provider_cost']);

        $this->assertTrue($svc->data_pin($user, array('network' => 'MTN-DPIN', 'product' => 'MTN-1G', 'quantity' => 2, 'business_name' => 'Biz'))['ok']);
        $this->assertSame('1400.00000000', $captured['params']['amount']);
        $this->assertSame('1300.00000000', $captured['params']['provider_cost']);

        $this->assertTrue($svc->bulk_sms($user, array('network' => 'BULK-SMS', 'sender_name' => 'PANEL', 'recipients' => '08031111111,08032222222', 'message' => str_repeat('x', 161)))['ok']);
        $this->assertSame('24.00000000', $captured['params']['amount']); // 2 recipients * 2 pages * 6.00
        $this->assertNull($captured['params']['provider_cost']);

        $this->assertTrue($svc->smm($user, array('network' => 'SVT-IG', 'product' => 'IG-FOL', 'link' => 'https://instagram.com/demo', 'quantity' => 250))['ok']);
        $this->assertSame('500.00000000', $captured['params']['amount']); // 2000 * 250 / 1000
        $this->assertNull($captured['params']['provider_cost']);

        $this->assertTrue($svc->betting($user, array('network' => 'BET9JA', 'customer_id' => 'PLAYER1', 'amount' => '1500'))['ok']);
        $this->assertSame('1600.00000000', $captured['params']['amount']); // 1500 + 100 surcharge
        $this->assertSame('1500.00000000', $captured['params']['provider_cost']);

        $this->assertTrue($svc->virtual_card($user, array('network' => 'VCARD-USD', 'card_holder' => 'Ada Okafor', 'initial_funding' => '5000'))['ok']);
        $this->assertSame('6000.00000000', $captured['params']['amount']); // 5000 + 1000 creation fee
        $this->assertSame('5000.00000000', $captured['params']['provider_cost']);

        // Client-supplied invalid bounds rejected cleanly.
        $this->assertFalse($svc->betting($user, array('network' => 'BET9JA', 'customer_id' => 'PLAYER1', 'amount' => '50'))['ok']);
        $this->assertFalse($svc->virtual_card($user, array('network' => 'VCARD-USD', 'card_holder' => 'Ada Okafor', 'initial_funding' => '500'))['ok']);
        $this->assertFalse($svc->smm($user, array('network' => 'SVT-IG', 'product' => 'IG-FOL', 'link' => 'javascript:alert(1)', 'quantity' => 100))['ok']);
        $GLOBALS['__fake_ci'] = $prev_ci;
    }

    public function testViewsAndNavExposeAllServicesSafely()
    {
        $cable = file_get_contents(self::$root.'/application/views/dashboard/vtu/cable.php');
        $this->assertStringContainsString('verify-smartcard-btn', $cable);
        $this->assertStringContainsString('/dashboard/vtu/verify', $cable);

        $elec = file_get_contents(self::$root.'/application/views/dashboard/vtu/electricity.php');
        $this->assertStringContainsString('verify-meter-btn', $elec);
        $this->assertStringContainsString('/dashboard/vtu/verify', $elec);

        $edu = file_get_contents(self::$root.'/application/views/dashboard/vtu/education.php');
        $this->assertStringContainsString('name="phone"', $edu);

        foreach (array('recharge_pin', 'data_pin', 'bulk_sms', 'smm', 'betting', 'virtual_card') as $view) {
            $html = file_get_contents(self::$root.'/application/views/dashboard/vtu/'.$view.'.php');
            $this->assertStringContainsString('get_csrf_token_name()', $html, $view);
            $this->assertStringContainsString('name="form_token"', $html, $view);
            $this->assertStringContainsString('name="coupon_code"', $html, $view);
        }

        $ctx = file_get_contents(self::$root.'/application/views/layouts/_app_context.php');
        $this->assertStringContainsString("'admin/standardvtu'", $ctx);
        $this->assertStringContainsString("!== 'SUPER_ADMIN'", $ctx);

        // The tools page tells the operator what a sync imports and links to
        // the screen where the imported rows are priced and switched on.
        $tools = file_get_contents(self::$root.'/application/views/admin/standardvtu/index.php');
        $this->assertStringContainsString('What "Sync services" imports', $tools);
        $this->assertStringContainsString("admin/catalogue/vtu", $tools);
        $this->assertStringContainsString('variable-amount row', $tools);
    }

    /**
     * One service matrix: the order forms and the catalogue sync read the same
     * lists, so a service cannot exist in one and be missing from the other.
     */
    public function testTheServiceMatrixDrivesBothTheFormsAndTheCatalogue()
    {
        $catalogue = array();
        foreach (StandardVtuNgTools::catalogue_networks() as $n) {
            $this->assertTrue(!empty($n['variable']), $n['code'].' has no price list');
            $this->assertNotEmpty($n['service_type']);
            $catalogue[$n['code']] = $n['service_type'];
        }

        foreach (StandardVtuNgTools::networks() as $word => $label) {
            $this->assertArrayHasKey(strtoupper($word).'-RPIN', $catalogue);
            $this->assertArrayHasKey(strtoupper($word).'-DPIN', $catalogue);
        }
        foreach (StandardVtuNgTools::bookmakers() as $word => $label) {
            $this->assertArrayHasKey(strtoupper($word), $catalogue);
            $this->assertSame('BETTING', $catalogue[strtoupper($word)]);
        }
        foreach (StandardVtuNgTools::smm_platforms() as $word => $p) {
            $this->assertArrayHasKey($p[0], $catalogue);
            $this->assertSame('SMM', $catalogue[$p[0]]);
        }
        foreach (StandardVtuNgTools::card_types() as $word => $c) {
            $this->assertArrayHasKey($c[0], $catalogue);
            $this->assertSame('VIRTUAL_CARD', $catalogue[$c[0]]);
        }
        foreach (StandardVtuNgTools::exam_types() as $word => $label) {
            $this->assertArrayHasKey(strtoupper($word), $catalogue);
            $this->assertSame('EXAM_PIN', $catalogue[strtoupper($word)]);
        }

        // The seed list the installer and migration 066 use is derived from it.
        $seeded = array();
        foreach (Core_seeder::standardvtu_networks() as $n) $seeded[$n[0]] = $n[2];
        foreach ($catalogue as $code => $type) {
            $this->assertArrayHasKey($code, $seeded, $code.' is sold but never seeded');
            $this->assertSame($type, $seeded[$code]);
        }
    }
}
