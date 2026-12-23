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
        $this->assertSame(array('synced_services' => 2, 'panel_services' => 2, 'orders' => 1),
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
        $this->assertSame(array('synced_services' => 0, 'panel_services' => 0, 'orders' => 0), $res['counts']);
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

        $view = file_get_contents(self::$root.'/application/views/admin/providers/detail.php');
        $this->assertStringContainsString('will also be permanently deleted', $view);
        $this->assertStringNotContainsString('sellable but unlinked', $view);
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
