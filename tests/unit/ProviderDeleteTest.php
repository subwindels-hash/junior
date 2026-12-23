<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/_support/FakeDb.php';
require_once dirname(__DIR__).'/_support/IntegrationHarness.php';

/**
 * Deleting a provider removes the provider and all services belonging to it
 * atomically — leaving no orphaned services and never touching another
 * provider's services or historical orders.
 */
class ProviderDeleteTest extends TestCase
{
    private static $root;

    public static function setUpBeforeClass(): void
    {
        self::$root = dirname(dirname(__DIR__));
        if (!defined('BASEPATH')) define('BASEPATH', self::$root.'/system/');
        if (!class_exists('CI_Model')) eval('#[AllowDynamicProperties] class CI_Model { public $db; }');
        if (!function_exists('get_instance')) eval('function &get_instance(){ return $GLOBALS["__fake_ci"]; }');
        if (!function_exists('log_message')) eval('function log_message($l,$m){}');
        require_once self::$root.'/application/core/MY_Model.php';
        require_once self::$root.'/application/helpers/marvy_helper.php';
    }

    private function app($failing_delete = false)
    {
        $app = new IntegrationHarness();
        if ($failing_delete) $app->db = new ProviderDeleteFailDb(IntegrationHarness::ddl());
        $app->seed_minimal();
        $app->model(array('User_model', 'Provider_model', 'Provider_service_model'));
        require_once self::$root.'/application/libraries/ProviderSyncService.php';
        $app->real_providersync = new ProviderSyncService();
        return $app;
    }

    /** A provider with a synced catalogue, two imported panel services, and an order linked to provider_id. */
    private function world($app, $order_on_own_service = false)
    {
        $user = $app->register('buyer', 'buyer@x.test');
        $now = gmdate('Y-m-d H:i:s');

        $app->db->insert('providers', array(
            'public_id' => 'PRV000000000000000000000DEL',
            'name' => 'Doomed Panel', 'api_type' => 'STANDARDSMM',
            'api_url' => 'https://doomed.example/api', 'status' => 'ACTIVE',
            'api_key_encrypted' => 'encrypted-by-test',
            'rate_multiplier' => '1.00000000', 'markup' => '0.00000000',
            'currency' => 'USD', 'timeout_ms' => 15000,
            'sync_interval_minutes' => 60, 'health_status' => 'UNKNOWN',
            'created_at' => $now, 'updated_at' => $now,
        ));
        $provider = $app->db->where('public_id', 'PRV000000000000000000000DEL')->get('providers')->row();

        foreach (array('201', '202') as $sid) {
            $app->db->insert('provider_services', array(
                'provider_id' => $provider->id, 'provider_service_id' => $sid,
                'name' => 'Service '.$sid, 'category' => 'Instagram',
                'rate' => '1.00000000', 'min_quantity' => 100, 'max_quantity' => 10000,
                'service_type' => 'DEFAULT', 'cancel_supported' => 0, 'refill_supported' => 0,
                'dripfeed_supported' => 0, 'last_synced_at' => $now,
            ));
        }

        $own_service_ids = array();
        foreach (array(true, false) as $auto) {
            $app->db->insert('services', array(
                'public_id' => 'SVC'.str_pad(($auto ? 'AUTO' : 'HAND'), 23, '0'),
                'name' => 'Imported '.($auto ? 'auto' : 'hand'),
                'slug' => 'imported-'.($auto ? 'auto' : 'hand'),
                'category_id' => 1, 'service_type' => 'DEFAULT',
                'rate' => '2.00000000', 'provider_rate' => '1.00000000',
                'provider_id' => $provider->id,
                'provider_service_id' => $auto ? '201' : '202',
                'auto_price_sync' => $auto ? 1 : 0,
                'min_quantity' => 100, 'max_quantity' => 10000, 'increment_step' => 1,
                'status' => 'ACTIVE', 'created_at' => $now, 'updated_at' => $now,
            ));
            $own_service_ids[] = (int)$app->db->insert_id();
        }

        $app->db->insert('service_prices', array(
            'service_id' => $own_service_ids[0], 'price_group_id' => 1, 'rate' => '1.80000000',
        ));
        $app->db->insert('service_favorites', array(
            'user_id' => $user->id, 'service_id' => $own_service_ids[0], 'created_at' => $now,
        ));

        $app->db->insert('orders', array(
            'public_id' => 'ORD0000000000000000000DEL1', 'user_id' => $user->id,
            'service_id' => $order_on_own_service ? $own_service_ids[0] : 1,
            'provider_id' => $provider->id, 'status' => 'PROCESSING',
            'quantity' => 100, 'charge' => '2.00000000', 'rate_at_order' => '2.00000000',
            'provider_charge' => '1.00000000', 'refunded_amount' => '0.00000000',
            'currency' => 'NGN', 'link' => 'https://x.test/a', 'source' => 'WEB',
            'created_at' => $now,
        ));

        return array($provider, $user, $own_service_ids);
    }

    public function testDeleteRemovesProviderMirrorsAndLinkedPanelServicesWithoutTouchingOtherProviders()
    {
        $app = $this->app();
        $other_services_before = array_values(array_filter($app->rows('services'),
            function ($s) { return (int)$s['provider_id'] === 1; }));
        $this->assertNotEmpty($other_services_before, 'seed_minimal must provide another provider with services');

        list($provider, , $own_service_ids) = $this->world($app, false);

        $res = $app->real_providersync->delete_provider($provider);
        $this->assertNotEmpty($res['ok'], $res['error'] ?? '');
        $this->assertSame(array('synced_services' => 2, 'panel_services' => 2, 'catalogue_products' => 0, 'orders' => 1),
            $res['counts'], 'the counts the confirmation and audit rely on');

        // Provider, synced mirrors, linked panel services and their child rows are all gone.
        $this->assertSame(array(),
            array_filter($app->rows('providers'),
                function ($p) { return $p['public_id'] === 'PRV000000000000000000000DEL'; }));
        $this->assertSame(array(),
            array_filter($app->rows('provider_services'),
                function ($s) use ($provider) { return (int)$s['provider_id'] === (int)$provider->id; }));
        $this->assertSame(array(),
            array_filter($app->rows('services'),
                function ($s) use ($provider) { return (int)$s['provider_id'] === (int)$provider->id; }));
        $this->assertSame(array(),
            array_filter($app->rows('services'),
                function ($s) use ($own_service_ids) { return in_array((int)$s['id'], $own_service_ids, true); }));
        $this->assertSame(array(),
            array_filter($app->rows('service_prices'),
                function ($r) use ($own_service_ids) { return in_array((int)$r['service_id'], $own_service_ids, true); }));
        $this->assertSame(array(),
            array_filter($app->rows('service_favorites'),
                function ($r) use ($own_service_ids) { return in_array((int)$r['service_id'], $own_service_ids, true); }));

        // Other provider and its services remain untouched.
        $this->assertNotNull($app->Provider_model->find_by_id(1));
        $other_services_after = array_values(array_filter($app->rows('services'),
            function ($s) { return (int)$s['provider_id'] === 1; }));
        $this->assertSame($other_services_before, $other_services_after,
            'deleting one provider must never delete another provider\'s services');

        // Historical order survives with only its provider link cleared.
        $orders = $app->rows('orders');
        $this->assertCount(1, $orders);
        $this->assertNull($orders[0]['provider_id']);
        $this->assertSame('PROCESSING', $orders[0]['status']);
    }

    public function testDeleteProviderWithNoServicesSucceeds()
    {
        $app = $this->app();
        $now = gmdate('Y-m-d H:i:s');
        $app->db->insert('providers', array(
            'public_id' => 'PRV0000000000000000000EMPTY',
            'name' => 'Empty Panel', 'api_type' => 'STANDARDSMM',
            'api_url' => 'https://empty.example/api', 'status' => 'ACTIVE',
            'api_key_encrypted' => 'encrypted-by-test',
            'rate_multiplier' => '1.00000000', 'markup' => '0.00000000',
            'currency' => 'USD', 'timeout_ms' => 15000,
            'sync_interval_minutes' => 60, 'health_status' => 'UNKNOWN',
            'created_at' => $now, 'updated_at' => $now,
        ));
        $provider = $app->db->where('public_id', 'PRV0000000000000000000EMPTY')->get('providers')->row();

        $res = $app->real_providersync->delete_provider($provider);
        $this->assertTrue($res['ok']);
        $this->assertSame(array('synced_services' => 0, 'panel_services' => 0, 'catalogue_products' => 0, 'orders' => 0), $res['counts']);
        $this->assertNull($app->Provider_model->find_by_id($provider->id));
    }

    public function testDeleteRefusesWhenHistoricalOrdersReferenceProvidersOwnServices()
    {
        $app = $this->app();
        list($provider, , $own_service_ids) = $this->world($app, true);

        $res = $app->real_providersync->delete_provider($provider);
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('order history', $res['error']);

        // Provider, all linked services, mirrors, child rows and order remain intact.
        $this->assertNotNull($app->Provider_model->find_by_id($provider->id));
        $this->assertCount(2, array_filter($app->rows('services'),
            function ($s) use ($own_service_ids) { return in_array((int)$s['id'], $own_service_ids, true); }));
        $this->assertCount(2, array_filter($app->rows('provider_services'),
            function ($s) use ($provider) { return (int)$s['provider_id'] === (int)$provider->id; }));
        $this->assertCount(1, $app->rows('orders'));
        $this->assertSame((int)$provider->id, (int)$app->rows('orders')[0]['provider_id']);
    }

    public function testDeleteFailureRollsBackProviderServicesAndMirrorsAtomically()
    {
        foreach (array('provider_sync_logs', 'services', 'providers') as $target_table) {
            foreach (array('return_false', 'throw') as $mode) {
                $app = $this->app(true);
                list($provider, , $own_service_ids) = $this->world($app, false);
                $app->db->fail_table = $target_table;
                $app->db->failure = $mode;

                $res = $app->real_providersync->delete_provider($provider);
                $this->assertFalse($res['ok'], "expected failure on {$target_table} ({$mode})");

                // Everything is rolled back together: provider, synced mirrors, panel services, children, order link.
                $this->assertNotNull($app->Provider_model->find_by_id($provider->id));
                $this->assertCount(2, array_filter($app->rows('provider_services'),
                    function ($row) use ($provider) { return (int)$row['provider_id'] === (int)$provider->id; }));
                $this->assertCount(2, array_filter($app->rows('services'),
                    function ($row) use ($provider) { return (int)$row['provider_id'] === (int)$provider->id; }));
                $this->assertCount(1, array_filter($app->rows('service_prices'),
                    function ($row) use ($own_service_ids) { return in_array((int)$row['service_id'], $own_service_ids, true); }));
                $this->assertSame((int)$provider->id, (int)$app->rows('orders')[0]['provider_id']);

                // Once the transient failure clears, deletion completes atomically.
                $this->assertTrue($app->real_providersync->delete_provider($provider)['ok']);
                $this->assertNull($app->Provider_model->find_by_id($provider->id));
                $this->assertSame(array(), array_filter($app->rows('services'),
                    function ($row) use ($provider) { return (int)$row['provider_id'] === (int)$provider->id; }));
            }
        }
    }

    public function testDeleteRefusesAnUnknownProvider()
    {
        $app = $this->app();
        $res = $app->real_providersync->delete_provider(null);
        $this->assertEmpty($res['ok']);
        $this->assertSame('Unknown provider.', $res['error']);
    }

    public function testTheRouteControllerAndViewReflectAtomicServiceDeletion()
    {
        $routes = file_get_contents(self::$root.'/application/config/routes.php');
        $this->assertStringContainsString(
            "\$route['admin/providers/(:any)/delete'] = 'admin/providers/delete/\$1';", $routes,
            'the delete route must exist before the public-id catch-all');

        $src = file_get_contents(self::$root.'/application/controllers/admin/Providers.php');
        $this->assertStringContainsString("guard_post('providers.manage')", $src,
            'the delete must be POST-only behind providers.manage');
        $this->assertStringContainsString("'provider.deleted'", $src,
            'the delete must be audited');
        $this->assertStringContainsString('were\').\' deleted.\'', $src);
        $this->assertStringNotContainsString('kept and unlinked', $src);
        $this->assertStringContainsString("'identity_products', 'giftcard_products'", $src);

        $view = file_get_contents(self::$root.'/application/views/admin/providers/detail.php');
        $this->assertStringContainsString('will also be permanently deleted', $view);
        $this->assertStringNotContainsString('sellable but unlinked', $view);
        $this->assertStringContainsString('linked_catalogue_products', $view);

        $svc_view = file_get_contents(self::$root.'/application/views/admin/services/index.php');
        $this->assertStringContainsString('empty($service->provider_id) && !empty($service->provider_service_id)', $svc_view);
        $this->assertStringContainsString('>Orphaned<', $svc_view);
        $this->assertStringContainsString('id="bulk-services-delete-form"', $svc_view);
        $this->assertStringContainsString('admin/services/bulk-delete', $svc_view);
        $this->assertStringContainsString('data-check-all=".service-check"', $svc_view);
        $this->assertStringContainsString('name="service_ids[]"', $svc_view);
        $this->assertStringContainsString('form="bulk-services-delete-form"', $svc_view);

        $svc_ctrl = file_get_contents(self::$root.'/application/controllers/admin/Services.php');
        $this->assertStringContainsString('public function bulk_delete()', $svc_ctrl);
        $this->assertStringContainsString("guard('services.manage')", $svc_ctrl);
        $this->assertStringContainsString("array_slice(array_values(\$ids), 0, 100)", $svc_ctrl);
    }

    public function testDeleteRemovesNonSmmCatalogueProductsOwnedByProviderAndKeepsManualProducts()
    {
        $app = $this->app();
        list($provider) = $this->world($app, false);
        $now = gmdate('Y-m-d H:i:s');

        $app->db->insert('vtu_products', array(
            'public_id' => 'VTP000000000000000000DEL1', 'network_id' => 1, 'service_type' => 'AIRTIME',
            'code' => 'mtn-del', 'provider_id' => $provider->id, 'provider_code' => 'mtn-del',
            'name' => 'Provider MTN', 'price' => '100.00', 'provider_cost' => '95.00',
            'is_active' => 1, 'sorting' => 0, 'created_at' => $now, 'updated_at' => $now,
        ));
        $app->db->insert('vtu_products', array(
            'public_id' => 'VTP000000000000000000KEEP', 'network_id' => 1, 'service_type' => 'AIRTIME',
            'code' => 'airtel-keep', 'provider_id' => null, 'provider_code' => 'airtel-keep',
            'name' => 'Manual Airtel', 'price' => '100.00', 'provider_cost' => '95.00',
            'is_active' => 1, 'sorting' => 0, 'created_at' => $now, 'updated_at' => $now,
        ));
        $app->db->insert('number_products', array(
            'public_id' => 'NMP000000000000000000DEL1', 'country_id' => 1, 'service_id' => 1,
            'code' => 'US-DEL', 'provider_id' => $provider->id, 'provider_product' => 'sms-del',
            'price' => '2.00', 'provider_cost' => '1.00', 'ttl_minutes' => 15,
            'is_active' => 1, 'sorting' => 0, 'created_at' => $now, 'updated_at' => $now,
        ));
        $app->db->insert('identity_products', array(
            'public_id' => 'IDP000000000000000000DEL1', 'code' => 'nin-del', 'name' => 'NIN Del',
            'id_type' => 'NIN', 'lookup_field' => 'IDENTIFIER', 'provider_id' => $provider->id,
            'provider_code' => 'kyc/nin', 'price' => '2.00', 'provider_cost' => '1.00',
            'is_active' => 1, 'sorting' => 0, 'created_at' => $now, 'updated_at' => $now,
        ));
        $app->db->insert('giftcard_products', array(
            'public_id' => 'GCP000000000000000000DEL1', 'brand_id' => 1, 'provider_id' => $provider->id,
            'code' => 'AMAZON-US-DEL', 'name' => 'Amazon Del', 'country_code' => 'US',
            'denomination_type' => 'FIXED', 'recipient_currency' => 'USD', 'face_value' => '10.00',
            'price' => '11.00', 'provider_cost' => '9.00', 'max_quantity' => 5,
            'is_active' => 1, 'sorting' => 0, 'created_at' => $now, 'updated_at' => $now,
        ));

        $res = $app->real_providersync->delete_provider($provider);
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertSame(4, $res['counts']['catalogue_products']);

        foreach (array('vtu_products', 'number_products', 'identity_products', 'giftcard_products') as $table) {
            $owned = array_filter($app->rows($table), function ($r) use ($provider) {
                return isset($r['provider_id']) && (int)$r['provider_id'] === (int)$provider->id;
            });
            $this->assertSame(array(), $owned, "{$table} row owned by deleted provider must be gone");
        }
        $kept = array_filter($app->rows('vtu_products'), function ($r) {
            return $r['public_id'] === 'VTP000000000000000000KEEP';
        });
        $this->assertCount(1, $kept, 'manual/seeded products with provider_id NULL must survive');
    }

    public function testDeleteCatalogueProductFailureRollsBackAtomically()
    {
        $app = $this->app(true);
        list($provider) = $this->world($app, false);
        $now = gmdate('Y-m-d H:i:s');
        $app->db->insert('vtu_products', array(
            'public_id' => 'VTP000000000000000000ROLL', 'network_id' => 1, 'service_type' => 'AIRTIME',
            'code' => 'mtn-roll', 'provider_id' => $provider->id, 'provider_code' => 'mtn-roll',
            'name' => 'Rollback MTN', 'price' => '100.00', 'provider_cost' => '95.00',
            'is_active' => 1, 'sorting' => 0, 'created_at' => $now, 'updated_at' => $now,
        ));
        $app->db->fail_table = 'vtu_products';
        $app->db->failure = 'return_false';

        $res = $app->real_providersync->delete_provider($provider);
        $this->assertFalse($res['ok']);
        $this->assertNotNull($app->Provider_model->find_by_id($provider->id));
        $this->assertCount(1, $app->rows('vtu_products'));
    }

    public function testSmmServiceAdminDeleteAcceptsObjectAndStringAndEnforcesHistoryGuards()
    {
        $app = $this->app();
        list(, $user, $own_service_ids) = $this->world($app, false);
        $app->db->insert('user_service_prices', array(
            'user_id' => $user->id, 'service_id' => $own_service_ids[0], 'rate' => '1.50000000',
        ));
        require_once self::$root.'/application/libraries/SmmServiceAdminService.php';
        $admin_svc = new SmmServiceAdminService();

        // Passing a service object (matching Admin/Services::delete()) deletes service + children and returns row.
        $svc_obj = $app->db->where('id', $own_service_ids[0])->get('services')->row();
        $res = $admin_svc->delete($svc_obj);
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertSame((int)$own_service_ids[0], (int)$res['service']->id);
        $this->assertNull($app->db->where('id', $own_service_ids[0])->get('services')->row());
        $this->assertSame(0, $app->db->where('service_id', $own_service_ids[0])->count_all_results('service_prices'));
        $this->assertSame(0, $app->db->where('service_id', $own_service_ids[0])->count_all_results('user_service_prices'));
        $this->assertSame(0, $app->db->where('service_id', $own_service_ids[0])->count_all_results('service_favorites'));

        // Passing a public_id string also works.
        $svc2 = $app->db->where('id', $own_service_ids[1])->get('services')->row();
        $res2 = $admin_svc->delete($svc2->public_id);
        $this->assertTrue($res2['ok'], $res2['error'] ?? '');
        $this->assertNull($app->db->where('id', $own_service_ids[1])->get('services')->row());

        // Service with order history (id 1 from world()) must be refused.
        $svc_with_order = $app->db->where('id', 1)->get('services')->row();
        $refused = $admin_svc->delete($svc_with_order);
        $this->assertFalse($refused['ok']);
        $this->assertStringContainsString('order history', $refused['error']);
        $this->assertNotNull($app->db->where('id', 1)->get('services')->row());

        // Service with dripfeed_orders history must be refused.
        $now = gmdate('Y-m-d H:i:s');
        $app->db->insert('services', array(
            'public_id' => 'SVCDRPF000000000000000001', 'name' => 'Drip Svc', 'slug' => 'drip-svc',
            'category_id' => 1, 'service_type' => 'DEFAULT', 'rate' => '1.00000000',
            'provider_rate' => '0.50000000', 'min_quantity' => 10, 'max_quantity' => 100,
            'increment_step' => 1, 'status' => 'ACTIVE', 'created_at' => $now, 'updated_at' => $now,
        ));
        $drip_id = (int)$app->db->insert_id();
        $app->db->insert('dripfeed_orders', array(
            'public_id' => 'DRP0000000000000000000001', 'user_id' => $user->id, 'service_id' => $drip_id,
            'link' => 'https://x.test/d', 'total_quantity' => 20, 'quantity_per_run' => 10,
            'runs' => 2, 'runs_completed' => 0, 'interval_minutes' => 10,
            'charge' => '2.00000000', 'currency' => 'NGN', 'status' => 'ACTIVE',
            'created_at' => $now, 'updated_at' => $now,
        ));
        $refused_drip = $admin_svc->delete($app->db->where('id', $drip_id)->get('services')->row());
        $this->assertFalse($refused_drip['ok']);
        $this->assertStringContainsString('drip-feed history', $refused_drip['error']);
    }

    public function testMigration067CleansOrphanedImportedServicesAndCascadesAllProviderFks()
    {
        $app = $this->app();
        list(, $user) = $this->world($app, false);
        $now = gmdate('Y-m-d H:i:s');

        // 1. Orphaned imported service with no history -> deleted along with child rows.
        $app->db->insert('services', array(
            'public_id' => 'SVCORPHDEL000000000000001', 'name' => 'Orphan Delete', 'slug' => 'orphan-delete',
            'category_id' => 1, 'service_type' => 'DEFAULT', 'rate' => '2.00000000', 'provider_rate' => '1.00000000',
            'provider_id' => null, 'provider_service_id' => '991', 'auto_price_sync' => 1,
            'min_quantity' => 10, 'max_quantity' => 100, 'increment_step' => 1, 'status' => 'ACTIVE',
            'created_at' => $now, 'updated_at' => $now,
        ));
        $orphan_del_id = (int)$app->db->insert_id();
        $app->db->insert('service_prices', array('service_id' => $orphan_del_id, 'price_group_id' => 1, 'rate' => '1.50000000'));
        $app->db->insert('user_service_prices', array('user_id' => $user->id, 'service_id' => $orphan_del_id, 'rate' => '1.20000000'));
        $app->db->insert('service_favorites', array('user_id' => $user->id, 'service_id' => $orphan_del_id, 'created_at' => $now));

        // 2. Orphaned imported service with order history -> kept but deactivated.
        $app->db->insert('services', array(
            'public_id' => 'SVCORPHHIST00000000000001', 'name' => 'Orphan Hist', 'slug' => 'orphan-hist',
            'category_id' => 1, 'service_type' => 'DEFAULT', 'rate' => '2.00000000', 'provider_rate' => '1.00000000',
            'provider_id' => null, 'provider_service_id' => '992', 'auto_price_sync' => 1,
            'min_quantity' => 10, 'max_quantity' => 100, 'increment_step' => 1, 'status' => 'ACTIVE',
            'created_at' => $now, 'updated_at' => $now,
        ));
        $orphan_hist_id = (int)$app->db->insert_id();
        $app->db->insert('orders', array(
            'public_id' => 'ORDORPH000000000000000001', 'user_id' => $user->id, 'service_id' => $orphan_hist_id,
            'provider_id' => null, 'status' => 'COMPLETED', 'quantity' => 10, 'charge' => '1.00000000',
            'rate_at_order' => '1.00000000', 'provider_charge' => '0.50000000', 'refunded_amount' => '0.00000000',
            'currency' => 'NGN', 'link' => 'https://x.test/o', 'source' => 'WEB', 'created_at' => $now,
        ));

        // 3. Genuine manual service (both provider_id and provider_service_id NULL) -> untouched.
        $app->db->insert('services', array(
            'public_id' => 'SVCMANUAL0000000000000001', 'name' => 'Manual Keep', 'slug' => 'manual-keep',
            'category_id' => 1, 'service_type' => 'DEFAULT', 'rate' => '2.00000000', 'provider_rate' => '1.00000000',
            'provider_id' => null, 'provider_service_id' => null, 'auto_price_sync' => 0,
            'min_quantity' => 10, 'max_quantity' => 100, 'increment_step' => 1, 'status' => 'ACTIVE',
            'created_at' => $now, 'updated_at' => $now,
        ));
        $manual_id = (int)$app->db->insert_id();

        // 4. Orphaned non-SMM catalogue rows across all 4 domains.
        //    - number_products: unused orphan deleted; referenced orphan deactivated.
        $app->db->insert('number_products', array(
            'public_id' => 'NMPORPHDEL000000000000001', 'country_id' => 1, 'service_id' => 1,
            'code' => 'US-ORPH-DEL', 'provider_id' => null, 'provider_country' => 'usa',
            'provider_product' => 'wa', 'price' => '2.00', 'provider_cost' => '1.00', 'ttl_minutes' => 15,
            'is_active' => 1, 'sorting' => 0, 'created_at' => $now, 'updated_at' => $now,
        ));
        $n_del_id = (int)$app->db->insert_id();
        $app->db->insert('number_products', array(
            'public_id' => 'NMPORPHHIST00000000000001', 'country_id' => 1, 'service_id' => 1,
            'code' => 'GB-ORPH-HIST', 'provider_id' => null, 'provider_country' => 'england',
            'provider_product' => 'tg', 'price' => '2.00', 'provider_cost' => '1.00', 'ttl_minutes' => 15,
            'is_active' => 1, 'sorting' => 0, 'created_at' => $now, 'updated_at' => $now,
        ));
        $n_hist_id = (int)$app->db->insert_id();
        $app->db->insert('service_transactions', array(
            'public_id' => 'STXN000000000000000000001', 'user_id' => $user->id, 'provider_id' => null,
            'service_domain' => 'NUMBER', 'service_type' => 'OTP', 'amount' => '2.00', 'currency' => 'NGN',
            'status' => 'SUCCESSFUL', 'created_at' => $now, 'updated_at' => $now,
        ));
        $stx_n = (int)$app->db->insert_id();
        $app->db->insert('virtual_numbers', array(
            'service_transaction_id' => $stx_n, 'product_id' => $n_hist_id,
            'msisdn' => '+440000000000', 'status' => 'RECEIVED', 'reserved_at' => $now,
            'expires_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ));

        //    - giftcard_products: unused orphan deleted.
        $app->db->insert('giftcard_products', array(
            'public_id' => 'GCPORPHDEL000000000000001', 'brand_id' => 1, 'provider_id' => null,
            'code' => 'GC-ORPH-DEL', 'name' => 'GC Orphan', 'country_code' => 'US',
            'provider_product_id' => '555', 'denomination_type' => 'FIXED', 'recipient_currency' => 'USD',
            'face_value' => '10.00', 'price' => '11.00', 'provider_cost' => '9.00', 'max_quantity' => 5,
            'is_active' => 1, 'sorting' => 0, 'created_at' => $now, 'updated_at' => $now,
        ));
        $gc_del_id = (int)$app->db->insert_id();

        //    - vtu_products: unused non-starter orphan deleted; starter MTN-1GB kept.
        $app->db->insert('vtu_products', array(
            'public_id' => 'VTPORPHDEL000000000000001', 'network_id' => 1, 'service_type' => 'DATA',
            'code' => 'VENDOR-DATA-ORPH', 'provider_id' => null, 'provider_code' => 'vendor-1gb',
            'name' => 'Vendor Orphan Data', 'price' => '500.00', 'provider_cost' => '450.00',
            'is_active' => 1, 'sorting' => 0, 'created_at' => $now, 'updated_at' => $now,
        ));
        $v_del_id = (int)$app->db->insert_id();
        $app->db->insert('vtu_products', array(
            'public_id' => 'VTPSEEDKEEP00000000000001', 'network_id' => 1, 'service_type' => 'DATA',
            'code' => 'MTN-1GB', 'provider_id' => null, 'provider_code' => 'mtn-1gb',
            'name' => 'MTN 1GB', 'price' => '700.00', 'provider_cost' => '700.00',
            'is_active' => 1, 'sorting' => 0, 'created_at' => $now, 'updated_at' => $now,
        ));
        $v_seed_id = (int)$app->db->insert_id();

        //    - identity_products: non-starter orphan deleted; starter NIN_BASIC kept.
        $app->db->insert('identity_products', array(
            'public_id' => 'IDPORPHDEL000000000000001', 'code' => 'VENDOR_KYC_OLD', 'name' => 'Vendor KYC',
            'id_type' => 'NIN', 'lookup_field' => 'IDENTIFIER', 'provider_id' => null,
            'provider_code' => 'kyc/old', 'price' => '2.00', 'provider_cost' => '1.00',
            'is_active' => 1, 'sorting' => 0, 'created_at' => $now, 'updated_at' => $now,
        ));
        $i_del_id = (int)$app->db->insert_id();
        $app->db->insert('identity_products', array(
            'public_id' => 'IDPSEEDKEEP00000000000001', 'code' => 'NIN_BASIC', 'name' => 'NIN Basic',
            'id_type' => 'NIN', 'lookup_field' => 'IDENTIFIER', 'provider_id' => null,
            'provider_code' => 'kyc/nin', 'price' => '2.00', 'provider_cost' => '1.00',
            'is_active' => 0, 'sorting' => 0, 'created_at' => $now, 'updated_at' => $now,
        ));
        $i_seed_id = (int)$app->db->insert_id();

        if (!class_exists('CI_Migration')) eval('class CI_Migration { public $db; }');
        require_once self::$root.'/application/migrations/067_provider_services_cascade.php';
        $mig = new Migration_Provider_services_cascade();
        $mig->db = $app->db;
        $mig->up();

        $this->assertNull($app->db->where('id', $orphan_del_id)->get('services')->row());
        $this->assertSame(0, $app->db->where('service_id', $orphan_del_id)->count_all_results('service_prices'));
        $this->assertSame(0, $app->db->where('service_id', $orphan_del_id)->count_all_results('user_service_prices'));
        $this->assertSame(0, $app->db->where('service_id', $orphan_del_id)->count_all_results('service_favorites'));

        $hist_after = $app->db->where('id', $orphan_hist_id)->get('services')->row();
        $this->assertNotNull($hist_after);
        $this->assertSame('INACTIVE', $hist_after->status);
        $this->assertSame(0, (int)$hist_after->auto_price_sync);

        $manual_after = $app->db->where('id', $manual_id)->get('services')->row();
        $this->assertNotNull($manual_after);
        $this->assertSame('ACTIVE', $manual_after->status);

        $this->assertNull($app->db->where('id', $n_del_id)->get('number_products')->row());
        $n_hist_after = $app->db->where('id', $n_hist_id)->get('number_products')->row();
        $this->assertNotNull($n_hist_after);
        $this->assertSame(0, (int)$n_hist_after->is_active);
        $this->assertNull($app->db->where('id', $gc_del_id)->get('giftcard_products')->row());
        $this->assertNull($app->db->where('id', $v_del_id)->get('vtu_products')->row());
        $this->assertNotNull($app->db->where('id', $v_seed_id)->get('vtu_products')->row());
        $this->assertNull($app->db->where('id', $i_del_id)->get('identity_products')->row());
        $this->assertNotNull($app->db->where('id', $i_seed_id)->get('identity_products')->row());

        // Verify migration 067 seed list matches CatalogueService and upgrade SQL.
        require_once self::$root.'/application/libraries/CatalogueService.php';
        $upgrade = file_get_contents(self::$root.'/database/upgrade-067-provider-services-cascade.sql');
        $this->assertSame(CatalogueService::seeded_vtu_codes(), Migration_Provider_services_cascade::seeded_vtu_codes());
        foreach (Migration_Provider_services_cascade::seeded_vtu_codes() as $scode) {
            $this->assertStringContainsString("''{$scode}''", $upgrade);
        }

        // Verify migration statements and SQL artifacts switch all 5 FKs to ON DELETE CASCADE.
        $stmts = implode("\n", Migration_Provider_services_cascade::statements());
        $prod = file_get_contents(self::$root.'/database/marvysocials.sql');
        foreach (array('fk_svc_provider', 'fk_vprod_provider', 'fk_nprod_provider', 'fk_idprod_provider', 'fk_gcprod_provider') as $fk) {
            $needle = "ADD CONSTRAINT {$fk} FOREIGN KEY (provider_id) REFERENCES providers(id) ON DELETE CASCADE";
            $this->assertStringContainsString($needle, $stmts);
            $this->assertStringContainsString($needle, $upgrade);
            $this->assertStringContainsString($needle, $prod);
        }
    }
}

/** Fail a delete on the configured table so rollback is proven end-to-end. */
class ProviderDeleteFailDb extends FakeDb
{
    public $fail_table = 'provider_sync_logs';
    public $failure = null;

    public function delete($table)
    {
        $result = parent::delete($table);
        if ($table === $this->fail_table && $this->failure) {
            $mode = $this->failure;
            $this->failure = null;
            if ($mode === 'throw') throw new RuntimeException('simulated delete failure on '.$table);
            return false;
        }
        return $result;
    }
}
