<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/_support/FakeDb.php';
require_once dirname(__DIR__).'/_support/IntegrationHarness.php';

/**
 * Physical marketplace orders use the same wallet/escrow engine as digital
 * orders, but cannot enter it without an owned address, an active base-currency
 * method and a complete physical product row.
 */
class PhysicalShippingTest extends TestCase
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

    private function app($balance = '50000')
    {
        $app = new IntegrationHarness();
        $app->seed_minimal();
        $buyer = $app->register('shipbuyer', 'shipbuyer@x.test');
        $app->credit($buyer, $balance);
        $app->library(array('LedgerService', 'TransactionEngine', 'MarketplaceService',
                            'CartService', 'ShopCheckoutService', 'ShopShippingService'));
        $app->model(array('Service_transaction_model', 'Marketplace_order_model',
                          'Marketplace_listing_model', 'Physical_product_model',
                          'Shipping_address_model', 'Shipping_method_model',
                          'Shop_order_shipment_model', 'Wallet_model', 'Setting_model'));

        $now = gmdate('Y-m-d H:i:s');
        $app->db->insert('shipping_methods', array(
            'public_id' => 'SHP'.str_pad((string)random_int(1, 999999), 23, '0', STR_PAD_LEFT),
            'name' => 'Standard', 'carrier' => 'Acme', 'price' => '250.00000000',
            'currency' => 'NGN', 'estimated_days_min' => 2, 'estimated_days_max' => 5,
            'is_active' => 1, 'sorting' => 0, 'created_at' => $now, 'updated_at' => $now,
        ));
        $method = $app->db->where('id', $app->db->insert_id())->get('shipping_methods')->row();
        $app->db->insert('shipping_addresses', array(
            'public_id' => 'SAD'.str_pad((string)random_int(1, 999999), 23, '0', STR_PAD_LEFT),
            'user_id' => $buyer->id, 'full_name' => 'Ship Buyer', 'phone' => '08000000000',
            'line1' => '1 Test Street', 'line2' => null, 'city' => 'Abuja', 'state' => 'FCT',
            'postal_code' => '900001', 'country_code' => 'NG', 'is_default' => 1, 'is_saved' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ));
        $address = $app->db->where('id', $app->db->insert_id())->get('shipping_addresses')->row();
        $app->__physical_checkout = array('address' => $address, 'method' => $method);
        return array($app, $buyer);
    }

    private function listing($app, $title = 'Physical mug', $price = '1000.00000000', $currency = 'NGN')
    {
        $now = gmdate('Y-m-d H:i:s');
        $app->db->insert('marketplace_listings', array(
            'public_id' => 'MPS'.str_pad((string)random_int(1, 999999), 23, '0', STR_PAD_LEFT),
            'category' => 'DIGITAL_GOODS', 'title' => $title,
            'description' => 'A physical product with complete package details.',
            'product_type' => 'PHYSICAL', 'price' => $price, 'currency' => $currency,
            'promo_price' => null, 'is_featured' => 0, 'image' => null, 'stock' => 5,
            'delivery_days' => 3, 'status' => 'ACTIVE', 'created_at' => $now, 'updated_at' => $now,
        ));
        $listing = $app->db->where('id', $app->db->insert_id())->get('marketplace_listings')->row();
        $app->db->insert('physical_products', array(
            'public_id' => 'PPS'.str_pad((string)random_int(1, 999999), 23, '0', STR_PAD_LEFT),
            'listing_id' => $listing->id, 'sku' => 'SKU-'.random_int(1, 999999),
            'weight_grams' => 350, 'length_cm' => '12.00', 'width_cm' => '10.00',
            'height_cm' => '10.00', 'requires_shipping' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ));
        return $listing;
    }

    private function seedUsd($app)
    {
        $app->db->insert('currencies', array(
            'code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$',
            'exchange_rate' => '0.00064516', 'is_base' => 0, 'is_active' => 1,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ));
        if (class_exists('Currency_model')) Currency_model::forget();
    }

    private function purchase_input($app, $listing, $buyer, $extra = array())
    {
        return array_merge(array(
            'listing' => $listing->public_id, 'quantity' => 1,
            'shipping_address_id' => $app->__physical_checkout['address']->id,
            'shipping_method_id' => $app->__physical_checkout['method']->id,
        ), $extra);
    }

    private function order($app, $purchase)
    {
        return $app->db->where('public_id', $purchase['order']->public_id)
            ->get('marketplace_orders')->row();
    }

    public function testPhysicalProductTypeIsAuthoritativeAndLockedAcrossExistingOrders()
    {
        list($app, $buyer) = $this->app();
        $staff = $app->register('shipping_staff', 'shipping-staff@example.test', 'Str0ng!pass1', 'ADMIN');
        $input = array('title'=>'Physical catalogue item','category'=>'DIGITAL_GOODS',
            'description'=>'A real physical product for delivery.', 'price'=>'1000', 'currency'=>'NGN',
            'stock'=>'5', 'delivery_days'=>3, 'product_type'=>'PHYSICAL', 'sku'=>'PRODUCT-SKU-1',
            'weight_grams'=>'350', 'length_cm'=>'12.5');
        $created = $app->marketplaceservice->save_listing($staff, $input);
        $this->assertTrue($created['ok'], $created['error'] ?? '');
        $listing = $created['listing'];
        $this->assertSame('PHYSICAL', $listing->product_type);
        $physical = $app->Physical_product_model->for_listing($listing->id);
        $this->assertSame('PRODUCT-SKU-1', $physical->sku);
        $this->assertSame(1, (int)$physical->requires_shipping);
        $this->assertSame('12.50', $physical->length_cm);
        $input['title'] = 'Updated physical catalogue item';
        $edited = $app->marketplaceservice->save_listing($staff, $input, $listing->public_id);
        $this->assertTrue($edited['ok'], $edited['error'] ?? '');
        $this->assertSame('PHYSICAL', $edited['listing']->product_type);
        $input['product_type'] = 'DIGITAL';
        $locked = $app->marketplaceservice->save_listing($staff, $input, $listing->public_id);
        $this->assertSame('TYPE_LOCKED', $locked['code']);
        $purchase = $app->marketplaceservice->purchase($buyer, $this->purchase_input($app, $listing, $buyer));
        $this->assertTrue($purchase['ok'], $purchase['error'] ?? '');
        $shipment = $app->Shop_order_shipment_model->for_order($purchase['order']->id);
        $this->assertNotNull($shipment);
        $this->assertSame('1 Test Street', $shipment->destination->line1);
        $locked = $app->marketplaceservice->save_listing($staff, $input, $listing->public_id);
        $this->assertSame('TYPE_LOCKED', $locked['code']);
        $this->assertSame('PHYSICAL', $app->Marketplace_listing_model->find_id($listing->id)->product_type);
        $this->assertNotNull($app->Shop_order_shipment_model->for_order($purchase['order']->id));
    }

    public function testNewPhysicalListingCanBePausedAndOnlyModerationChangesAvailability()
    {
        list($app, $buyer) = $this->app();
        $staff = $app->register('catalog_staff', 'catalog-staff@example.test', 'Str0ng!pass1', 'ADMIN');
        $input = array('title'=>'Paused physical item', 'category'=>'DIGITAL_GOODS',
            'description'=>'A physical product saved before publishing.', 'price'=>'1000', 'currency'=>'NGN',
            'stock'=>'5', 'delivery_days'=>3, 'product_type'=>'PHYSICAL', 'sku'=>'PAUSED-ITEM',
            'initial_status'=>'PAUSED');
        $created = $app->marketplaceservice->save_listing($staff, $input);
        $this->assertTrue($created['ok'], $created['error'] ?? '');
        $listing = $created['listing'];
        $this->assertSame('PAUSED', $listing->status);
        $this->assertSame(null, $listing->approved_at);
        $this->assertSame(null, $listing->approved_by);
        $before = $app->balance($buyer);
        $this->assertFalse($app->marketplaceservice->purchase($buyer, $this->purchase_input($app, $listing, $buyer))['ok']);
        $this->assertSame($before, $app->balance($buyer));
        $input['initial_status'] = 'ACTIVE';
        $edited = $app->marketplaceservice->save_listing($staff, $input, $listing->public_id);
        $this->assertTrue($edited['ok'], $edited['error'] ?? '');
        $this->assertSame('PAUSED', $edited['listing']->status);
        $published = $app->marketplaceservice->moderate_listing($listing->public_id, 'ACTIVE', $staff->id);
        $this->assertTrue($published['ok']);
        $this->assertSame('ACTIVE', $published['listing']->status);
        $this->assertTrue($app->marketplaceservice->purchase($buyer, $this->purchase_input($app, $listing, $buyer))['ok']);
        $input['sku'] = 'INVALID-STATUS';
        $input['initial_status'] = 'REJECTED';
        $this->assertSame('BAD_STATUS', $app->marketplaceservice->save_listing($staff, $input)['code']);
        $input['initial_status'] = array('ACTIVE');
        $this->assertSame('BAD_STATUS', $app->marketplaceservice->save_listing($staff, $input)['code']);
    }

    public function testPhysicalListingRequiresValidUniqueSkuAndRollsBackOnInsertFailure()
    {
        list($app, $buyer) = $this->app();
        $staff = $app->register('physical_admin', 'physical-admin@example.test', 'Str0ng!pass1', 'ADMIN');
        $input = array('title'=>'A physical listing', 'category'=>'DIGITAL_GOODS', 'description'=>'Test physical item',
            'price'=>'1000', 'currency'=>'NGN', 'stock'=>'5', 'delivery_days'=>3, 'product_type'=>'PHYSICAL');
        $before = count($app->rows('marketplace_listings'));
        $bad = $app->marketplaceservice->save_listing($staff, $input);
        $this->assertSame('BAD_PHYSICAL_DETAILS', $bad['code']);
        $this->assertSame($before, count($app->rows('marketplace_listings')));
        $input['sku'] = 'UNIQUE-TEST-SKU'; $input['length_cm'] = '-5';
        $bad = $app->marketplaceservice->save_listing($staff, $input);
        $this->assertSame('BAD_PHYSICAL_DETAILS', $bad['code']);
        $input['length_cm'] = '5.25';
        $created = $app->marketplaceservice->save_listing($staff, $input);
        $this->assertTrue($created['ok'], $created['error'] ?? '');
        $duplicate = $app->marketplaceservice->save_listing($staff, $input);
        $this->assertSame('SKU_IN_USE', $duplicate['code']);
        $this->assertSame($before + 1, count($app->rows('marketplace_listings')));
        $model = new class extends Physical_product_model {
            public function create(array $data) { return false; }
        };
        $model->db = $app->db;
        $app->Physical_product_model = $model;
        $input['sku'] = 'DIFFERENT-SKU';
        $failed = $app->marketplaceservice->save_listing($staff, $input);
        $this->assertSame('PHYSICAL_SAVE_FAILED', $failed['code']);
        $this->assertSame($before + 1, count($app->rows('marketplace_listings')));
    }

    public function testLegacyNonShippingPhysicalListingCannotCreateNewUnshippedOrder()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app);
        $app->db->where('listing_id', $listing->id)->update('physical_products', array('requires_shipping'=>0));
        $before = $app->balance($buyer);
        $direct = $app->marketplaceservice->purchase($buyer, $this->purchase_input($app, $listing, $buyer));
        $this->assertSame('PHYSICAL_DETAILS_REQUIRED', $direct['code']);
        $this->assertSame($before, $app->balance($buyer));
        $this->assertCount(0, $app->rows('marketplace_orders'));
        $this->assertTrue($app->cartservice->add($buyer->id, $listing->public_id, 1)['ok']);
        $this->assertFalse($app->shopcheckoutservice->checkout($buyer, array())['ok']);
        $this->assertSame($before, $app->balance($buyer));
        $physical = $app->Physical_product_model->for_listing($listing->id);
        $this->assertSame(0, (int)$physical->requires_shipping);
    }

    public function testPhysicalListingControlsAndCustomerBadgesAreWired()
    {
        $controller = file_get_contents(self::$root.'/application/controllers/admin/Marketplace.php');
        $form = file_get_contents(self::$root.'/application/views/admin/marketplace/listing_form.php');
        $catalogue = file_get_contents(self::$root.'/application/views/public/shop/index.php');
        $product = file_get_contents(self::$root.'/application/views/public/shop/product.php');
        $this->assertStringContainsString("require_perm('marketplace.manage')", $controller);
        $this->assertStringContainsString('Physical product saved with its shipping details', $controller);
        $this->assertStringContainsString('physical-create-fields', $form);
        $this->assertStringContainsString('Physical Product (shipped)', $form);
        $this->assertStringContainsString('Product type is locked', $form);
        $this->assertStringContainsString("product_type === 'PHYSICAL'", $catalogue);
        $this->assertStringContainsString('Physical product', $product);
    }

    public function testPhysicalPurchaseRequiresServerValidatedContext()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app);
        $before = $app->balance($buyer);

        $missing = $app->marketplaceservice->purchase($buyer, array(
            'listing' => $listing->public_id, 'quantity' => 1,
        ));
        $this->assertFalse($missing['ok']);
        $this->assertSame('SHIPPING_REQUIRED', $missing['code']);
        $this->assertSame($before, $app->balance($buyer));

        $tampered = $app->marketplaceservice->purchase($buyer, $this->purchase_input(
            $app, $listing, $buyer, array('shipping_method_id' => 999999)
        ));
        $this->assertFalse($tampered['ok']);
        $this->assertSame('BAD_SHIPPING_METHOD', $tampered['code']);
        $this->assertSame($before, $app->balance($buyer));

        $posted_false = $app->marketplaceservice->purchase($buyer, $this->purchase_input(
            $app, $listing, $buyer, array('shipping_charge' => false)
        ));
        $this->assertTrue($posted_false['ok'], $posted_false['error'] ?? '');
        $this->assertSame('1250.00000000', (string)$posted_false['order']->gross_amount);
    }

    public function testShippingSnapshotSurvivesSavedAddressChangesAndFailsClosedWhenCorrupt()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app);
        $result = $app->marketplaceservice->purchase($buyer, $this->purchase_input($app, $listing, $buyer));
        $this->assertTrue($result['ok'], $result['error'] ?? '');
        $order = $this->order($app, $result);
        $stored = $app->rows('shop_order_shipments')[0];
        $this->assertStringNotContainsString('1 Test Street', $stored['address_snapshot_encrypted']);
        $app->db->where('id', $app->__physical_checkout['address']->id)->update('shipping_addresses', array(
            'line1'=>'Different destination', 'phone'=>'08011111111'));
        $shipment = $app->Shop_order_shipment_model->for_order($order->id);
        $this->assertSame('1 Test Street', $shipment->destination->line1);
        $this->assertSame('08000000000', $shipment->destination->phone);
        $this->assertFalse($shipment->destination_legacy);
        $app->db->where('id', $stored['id'])->update('shop_order_shipments', array('address_snapshot_encrypted'=>'corrupted'));
        $shipment = $app->Shop_order_shipment_model->for_order($order->id);
        $this->assertTrue($shipment->destination_invalid);
        $this->assertNull($shipment->destination);
        $app->db->where('id', $stored['id'])->update('shop_order_shipments', array('address_snapshot_encrypted'=>null));
        $shipment = $app->Shop_order_shipment_model->for_order($order->id);
        $this->assertTrue($shipment->destination_legacy);
        $this->assertSame('Different destination', $shipment->destination->line1);
    }

    public function testAddressBookVersioningAndOwnerIsolationPreserveShipments()
    {
        list($app, $buyer) = $this->app();
        $other = $app->register('address_other', 'address-other@example.test');
        $listing = $this->listing($app);
        $result = $app->marketplaceservice->purchase($buyer, $this->purchase_input($app, $listing, $buyer));
        $this->assertTrue($result['ok']);
        $order = $this->order($app, $result);
        $old = $app->__physical_checkout['address'];
        $app->library('ShippingAddressService');
        $fields = array('full_name'=>'New Recipient', 'phone'=>'+234 801 234 5678', 'line1'=>'3 New Road',
            'line2'=>'Flat 2', 'city'=>'Abuja', 'state'=>'FCT', 'postal_code'=>'900001', 'country_code'=>'NG');
        $this->assertFalse($app->shippingaddressservice->save($other->id, $fields, $old->public_id)['ok']);
        $this->assertFalse($app->shippingaddressservice->remove($other->id, $old->public_id)['ok']);
        $this->assertFalse($app->shippingaddressservice->make_default($other->id, $old->public_id)['ok']);
        $changed = $app->shippingaddressservice->save($buyer->id, $fields, $old->public_id);
        $this->assertTrue($changed['ok']);
        $this->assertNull($app->Shipping_address_model->find_public_for_user($old->public_id, $buyer->id));
        $this->assertNull($app->Shipping_address_model->find_for_user($old->id, $buyer->id));
        $new = $app->Shipping_address_model->default_for_user($buyer->id);
        $this->assertSame('3 New Road', $new->line1);
        $this->assertSame('1 Test Street', $app->Shop_order_shipment_model->for_order($order->id)->destination->line1);
        $fields['line1'] = '9 Other Road';
        $second = $app->shippingaddressservice->save($buyer->id, $fields);
        $this->assertTrue($second['ok']);
        $added = $app->db->where('id', $second['id'])->get('shipping_addresses')->row();
        $this->assertTrue($app->shippingaddressservice->make_default($buyer->id, $added->public_id)['ok']);
        $this->assertSame((int)$added->id, (int)$app->Shipping_address_model->default_for_user($buyer->id)->id);
        $this->assertTrue($app->shippingaddressservice->remove($buyer->id, $added->public_id)['ok']);
        $this->assertNull($app->Shipping_address_model->find_public_for_user($added->public_id, $buyer->id));
        $this->assertNull($app->Shipping_address_model->default_for_user($buyer->id));
        $this->assertSame('1 Test Street', $app->Shop_order_shipment_model->for_order($order->id)->destination->line1);
        $fields['phone'] = 'bad';
        $this->assertFalse($app->shippingaddressservice->save($buyer->id, $fields)['ok']);
        $this->assertCount(1, $app->Shipping_address_model->for_user($buyer->id));
    }

    public function testMissingShippingMethodsStillAllowsAddressPreparationButNeverCharges()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app);
        $this->assertTrue($app->cartservice->add($buyer->id, $listing->public_id, 1)['ok']);
        $app->db->where('id', $app->__physical_checkout['address']->id)->update('shipping_addresses', array('is_saved'=>2));
        $app->db->where('id', $app->__physical_checkout['method']->id)->update('shipping_methods', array('is_active'=>0));
        $this->assertCount(0, $app->Shipping_address_model->for_user($buyer->id));
        $display = $app->shopcheckoutservice->quote($buyer->id, array(), true);
        $this->assertTrue($display['ok']);
        $this->assertTrue($display['view']['shipping_unavailable']);
        $this->assertNull($display['view']['shipping_method']);
        $normal = $app->shopcheckoutservice->quote($buyer->id);
        $this->assertFalse($normal['ok']);
        $this->assertSame('NO_SHIPPING_METHOD', $normal['code']);
        $before = $app->balance($buyer);
        $this->assertFalse($app->shopcheckoutservice->checkout($buyer, array())['ok']);
        $this->assertSame($before, $app->balance($buyer));
        $this->assertCount(0, $app->rows('marketplace_orders'));
        $app->library('ShippingAddressService');
        $input = array('full_name'=>'New Buyer','phone'=>'08012345678','line1'=>'7 Home Road',
            'city'=>'Abuja','state'=>'FCT','country_code'=>'NG');
        $saved = $app->shippingaddressservice->save($buyer->id, $input);
        $this->assertTrue($saved['ok']);
        $this->assertCount(1, $app->Shipping_address_model->for_user($buyer->id));
        $this->assertSame($before, $app->balance($buyer));
        $this->assertCount(0, $app->rows('payment_transactions'));
        $app->db->where('id', $app->__physical_checkout['method']->id)->update('shipping_methods', array('is_active'=>1));
        $address = $app->db->where('id', $saved['id'])->get('shipping_addresses')->row();
        $purchase = $app->shopcheckoutservice->checkout($buyer, array('shipping_address_id'=>$address->public_id,
            'shipping_method'=>$app->__physical_checkout['method']->public_id, 'idempotency_key'=>'save-before-method-test'));
        $this->assertTrue($purchase['ok'], $purchase['error'] ?? '');
        $shipment = $app->Shop_order_shipment_model->for_order($purchase['orders'][0]->id);
        $this->assertSame('7 Home Road', $shipment->destination->line1);
    }

    public function testDigitalOnlyCheckoutDoesNotNeedShippingMethodOrAddress()
    {
        list($app, $buyer) = $this->app();
        $app->db->where('id', $app->__physical_checkout['method']->id)->update('shipping_methods', array('is_active'=>0));
        $now = gmdate('Y-m-d H:i:s');
        $app->db->insert('marketplace_listings', array('public_id'=>'DIG00000000000000000000001',
            'category'=>'DIGITAL_GOODS','title'=>'Digital guide','description'=>'Digital item',
            'product_type'=>'DIGITAL','price'=>'1000.00000000','currency'=>'NGN','promo_price'=>null,
            'stock'=>5,'delivery_days'=>1,'status'=>'ACTIVE','created_at'=>$now,'updated_at'=>$now));
        $this->assertTrue($app->cartservice->add($buyer->id, 'DIG00000000000000000000001', 1)['ok']);
        $quote = $app->shopcheckoutservice->quote($buyer->id);
        $this->assertTrue($quote['ok']);
        $this->assertFalse($quote['view']['shipping_unavailable']);
        $result = $app->shopcheckoutservice->checkout($buyer, array('idempotency_key'=>'digital-no-address-test'));
        $this->assertTrue($result['ok'], $result['error'] ?? '');
        $this->assertCount(0, $app->rows('shop_order_shipments'));
    }

    public function testCheckoutAddressSaveIsAnIndependentPostWithoutPayment()
    {
        $controller = file_get_contents(self::$root.'/application/controllers/Checkout.php');
        $view = file_get_contents(self::$root.'/application/views/public/shop/checkout.php');
        $this->assertStringContainsString('quote($user->id, $quote_input, true)', $controller);
        $this->assertStringContainsString('displayed_quote_fingerprint', $controller);
        $this->assertStringContainsString('Update shipping and total', $view);
        $this->assertStringContainsString('function save_address()', $controller);
        $this->assertStringContainsString("input->method(true) !== 'POST'", $controller);
        $this->assertStringContainsString("site_url('checkout/save-address')", $view);
        $this->assertStringContainsString('empty($shipping_unavailable)', $view);
        $this->assertStringContainsString('No payment will be started', $view);
    }

    public function testDeliveryInstructionsAreEncryptedPerPhysicalOrderAndGuardedBeforePayment()
    {
        list($app, $buyer) = $this->app();
        $one = $this->listing($app, 'First item');
        $two = $this->listing($app, 'Second item');
        $this->assertTrue($app->cartservice->add($buyer->id, $one->public_id, 1)['ok']);
        $this->assertTrue($app->cartservice->add($buyer->id, $two->public_id, 1)['ok']);
        $now = gmdate('Y-m-d H:i:s');
        $app->db->insert('marketplace_listings', array('public_id'=>'DIG00000000000000000000002',
            'category'=>'DIGITAL_GOODS','title'=>'Digital guide','description'=>'Digital item',
            'product_type'=>'DIGITAL','price'=>'500.00000000','currency'=>'NGN','promo_price'=>null,
            'stock'=>5,'delivery_days'=>1,'status'=>'ACTIVE','created_at'=>$now,'updated_at'=>$now));
        $this->assertTrue($app->cartservice->add($buyer->id, 'DIG00000000000000000000002', 1)['ok']);
        $input = array('shipping_method'=>$app->__physical_checkout['method']->public_id,
            'shipping_address_id'=>$app->__physical_checkout['address']->public_id,
            'delivery_instructions'=>"Call first\nGate <west>", 'idempotency_key'=>'instructions-checkout-token');
        $quote = $app->shopcheckoutservice->quote($buyer->id, $input);
        require_once self::$root.'/application/libraries/PaymentService.php';
        $app->library('ShopCheckoutIntentService');
        $reserved = $app->shopcheckoutintentservice->reserve($buyer, $quote['view'], $input, 'paystack');
        $this->assertTrue($reserved['ok']);
        $saved = $app->rows('shop_checkout_intents')[0];
        $this->assertStringNotContainsString('Call first', $saved['snapshot_encrypted']);
        $snap = json_decode($app->encryptionservice->open($saved['snapshot_encrypted']), true);
        $this->assertSame($input['delivery_instructions'], $snap['checkout']['delivery_instructions']);
        $changed = $input; $changed['delivery_instructions'] = 'Wrong destination instructions';
        $before = $app->balance($buyer);
        $refused = $app->shopcheckoutservice->checkout($buyer, $changed,
            ShopCheckoutService::quote_fingerprint($quote['view']), $reserved['address_fingerprint']);
        $this->assertFalse($refused['ok']);
        $this->assertSame('ADDRESS_CHANGED', $refused['code']);
        $this->assertSame($before, $app->balance($buyer));
        $result = $app->shopcheckoutservice->checkout($buyer, $input,
            ShopCheckoutService::quote_fingerprint($quote['view']), $reserved['address_fingerprint']);
        $this->assertTrue($result['ok'], $result['error'] ?? '');
        $this->assertCount(3, $result['orders']);
        $physical = 0; $digital = 0;
        foreach ($result['orders'] as $order) {
            $shipment = $app->Shop_order_shipment_model->for_order($order->id);
            if (!$shipment) { $digital++; continue; }
            $physical++;
            $this->assertSame($input['delivery_instructions'], $shipment->destination->delivery_instructions);
            $this->assertStringNotContainsString('Call first', $shipment->address_snapshot_encrypted);
        }
        $this->assertSame(2, $physical);
        $this->assertSame(1, $digital);
    }

    public function testInvalidInstructionsDoNotStartPhysicalCheckoutOrIntent()
    {
        list($app, $buyer) = $this->app();
        $one = $this->listing($app);
        $this->assertTrue($app->cartservice->add($buyer->id, $one->public_id, 1)['ok']);
        $input = array('shipping_method'=>$app->__physical_checkout['method']->public_id,
            'shipping_address_id'=>$app->__physical_checkout['address']->public_id,
            'delivery_instructions'=>str_repeat('x', 1001), 'idempotency_key'=>'invalid-instructions-token');
        $quote = $app->shopcheckoutservice->quote($buyer->id, $input);
        require_once self::$root.'/application/libraries/PaymentService.php';
        $app->library('ShopCheckoutIntentService');
        $this->assertFalse($app->shopcheckoutintentservice->reserve($buyer, $quote['view'], $input, 'paystack')['ok']);
        $before = $app->balance($buyer);
        $this->assertSame('BAD_INSTRUCTIONS', $app->shopcheckoutservice->checkout($buyer, $input)['code']);
        $this->assertSame($before, $app->balance($buyer));
        $this->assertCount(0, $app->rows('marketplace_orders'));
        $this->assertCount(0, $app->rows('shop_checkout_intents'));
        $input['delivery_instructions'] = array('invalid');
        $this->assertFalse($app->shopcheckoutintentservice->reserve($buyer, $quote['view'], $input, 'paystack')['ok']);
        $this->assertSame('BAD_INSTRUCTIONS', $app->shopcheckoutservice->checkout($buyer, $input)['code']);
    }

    public function testOneTimeAddressIsNotAddedToAddressBook()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app);
        $this->assertTrue($app->cartservice->add($buyer->id, $listing->public_id, 1)['ok']);
        $input = array('shipping_method'=>$app->__physical_checkout['method']->public_id,
            'full_name'=>'Another Recipient', 'phone'=>'+234 801 234 5678', 'line1'=>'20 One Time Road',
            'line2'=>'Building B', 'city'=>'Abuja', 'state'=>'FCT', 'country_code'=>'NG',
            'idempotency_key'=>'one-time-address-test');
        $result = $app->shopcheckoutservice->checkout($buyer, $input);
        $this->assertTrue($result['ok'], $result['error'] ?? '');
        $this->assertCount(1, $app->Shipping_address_model->for_user($buyer->id));
        $shipment = $app->Shop_order_shipment_model->for_order($result['orders'][0]->id);
        $this->assertSame('20 One Time Road', $shipment->destination->line1);
        $this->assertSame('Building B', $shipment->destination->line2);
    }

    public function testInvalidPhoneFailsBeforeAnyPhysicalChargeOrGatewayReservation()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app);
        $app->db->where('id', $app->__physical_checkout['address']->id)->update('shipping_addresses', array('phone'=>'not-a-phone'));
        $before = $app->balance($buyer);
        $result = $app->marketplaceservice->purchase($buyer, $this->purchase_input($app, $listing, $buyer));
        $this->assertFalse($result['ok']);
        $this->assertSame($before, $app->balance($buyer));
        $this->assertCount(0, $app->rows('marketplace_orders'));
        $this->assertTrue($app->cartservice->add($buyer->id, $listing->public_id, 1)['ok']);
        $input = array('shipping_method'=>$app->__physical_checkout['method']->public_id,
            'shipping_address_id'=>$app->__physical_checkout['address']->public_id, 'idempotency_key'=>'invalid-phone-token-123456');
        $quote = $app->shopcheckoutservice->quote($buyer->id, $input);
        require_once self::$root.'/application/libraries/PaymentService.php';
        $app->library('ShopCheckoutIntentService');
        $this->assertFalse($app->shopcheckoutintentservice->reserve($buyer, $quote['view'], $input, 'paystack')['ok']);
        $this->assertCount(0, $app->rows('shop_checkout_intents'));
        $this->assertFalse($app->shopcheckoutservice->checkout($buyer, $input)['ok']);
        $this->assertSame($before, $app->balance($buyer));
    }

    public function testPhysicalPurchaseChargesTheActiveMethodAndCreatesShipment()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app);
        $before = $app->balance($buyer);
        $res = $app->marketplaceservice->purchase($buyer, $this->purchase_input($app, $listing, $buyer));

        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $order = $this->order($app, $res);
        $this->assertSame('1250.00000000', (string)$order->gross_amount);
        $this->assertSame('250.00000000', (string)$order->shipping_cost);
        $this->assertSame('48750.00000000', $app->balance($buyer));
        $shipment = $app->db->where('marketplace_order_id', $order->id)
            ->get('shop_order_shipments')->row();
        $this->assertNotNull($shipment);
        $this->assertSame('PENDING', $shipment->status);
        $this->assertSame('250.00000000', (string)$shipment->shipping_cost);
        $this->assertSame($before, bcadd($app->balance($buyer), '1250.00000000', 8));
    }

    public function testCartAndCheckoutQuoteDollarListingsInNaira()
    {
        list($app, $buyer) = $this->app();
        $this->seedUsd($app);
        $listing = $this->listing($app, 'Dollar physical item', '1.00000000', 'USD');

        $added = $app->cartservice->add($buyer->id, $listing->public_id, 1);
        $this->assertTrue($added['ok'], $added['error'] ?? '');
        $expected = bcdiv('1.00000000', '0.00064516', 8);

        $view = $app->cartservice->view($buyer->id);
        $this->assertSame('NGN', $view['currency']);
        $this->assertSame($expected, $view['lines'][0]['unit_price']);
        $this->assertSame($expected, $view['subtotal']);
        $this->assertSame($expected, $view['total']);

        $quote = $app->shopcheckoutservice->quote($buyer->id, array(
            'shipping_method' => $app->__physical_checkout['method']->public_id,
        ));
        $this->assertTrue($quote['ok'], $quote['error'] ?? '');
        $this->assertSame(bcadd($expected, '250.00000000', 8), $quote['view']['total']);
    }

    public function testGatewayIntentStorageAndStaffVisibilityAreWiredBeforeProviderCall()
    {
        $checkout = file_get_contents(self::$root.'/application/controllers/Checkout.php');
        $this->assertTrue(strpos($checkout, 'shopcheckoutintentservice->reserve(') < strpos($checkout, 'paymentservice->deposit('));
        $this->assertStringContainsString("'idempotency_key' => \$reserved['deposit_key']", $checkout);
        $migration = file_get_contents(self::$root.'/application/migrations/058_shop_checkout_intents.php');
        $this->assertStringContainsString('payment_idempotency_key VARCHAR(128) NOT NULL UNIQUE', $migration);
        $this->assertStringContainsString('cannot be dropped automatically', $migration);
        $routes = file_get_contents(self::$root.'/application/config/routes.php');
        $this->assertStringContainsString('admin/marketplace/checkout-intents/(:any)', $routes);
        $admin = file_get_contents(self::$root.'/application/controllers/admin/Marketplace.php');
        $this->assertStringContainsString("require_perm('marketplace.view')", $admin);
        $this->assertStringContainsString('encryptionservice->open(', $admin);
        $this->assertStringContainsString('checkout_snapshot_matches(', $admin);
        $this->assertStringContainsString('upgrade-058-shop-checkout-intents.sql', file_get_contents(self::$root.'/tools/build_deployment_package.sh'));
    }

    public function testGatewayCheckoutIntentIsImmutableEncryptedAndUserScoped()
    {
        list($app, $buyer) = $this->app();
        $one = $this->listing($app, 'Saved physical quote');
        $this->assertTrue($app->cartservice->add($buyer->id, $one->public_id, 1)['ok']);
        $input = array('shipping_method' => $app->__physical_checkout['method']->public_id,
            'full_name' => 'Private Name', 'phone' => '08012345678', 'line1' => 'Private Street',
            'city' => 'Abuja', 'state' => 'FCT', 'country_code' => 'NG', 'idempotency_key' => 'intent-test-1234567890');
        $quote = $app->shopcheckoutservice->quote($buyer->id, $input);
        $this->assertTrue($quote['ok']);
        require_once self::$root.'/application/libraries/PaymentService.php';
        $app->library('ShopCheckoutIntentService');
        $first = $app->shopcheckoutintentservice->reserve($buyer, $quote['view'], $input, 'paystack');
        $this->assertTrue($first['ok'], $first['error'] ?? '');
        $this->assertCount(1, $app->rows('shop_checkout_intents'));
        $row = $app->Shop_checkout_intent_model->by_payment_key('payment:deposit:'.$first['deposit_key']);
        $this->assertNotNull($row);
        $this->assertStringNotContainsString('Private Street', $row->snapshot_encrypted);
        $stored = json_decode($app->encryptionservice->open($row->snapshot_encrypted), true);
        $this->assertSame('Private Street', $stored['checkout']['line1']);
        $this->assertSame($one->public_id, $stored['lines'][0]['listing_public_id']);
        $plain = $app->encryptionservice->open($row->snapshot_encrypted);
        $this->assertSame($app->encryptionservice->checkout_snapshot_digest($plain), $row->snapshot_hash);
        $this->assertFalse(hash_equals(hash('sha256', $plain), $row->snapshot_hash));
        $this->assertFalse($app->encryptionservice->checkout_snapshot_matches(str_replace('Private Street', 'PRIVATE STREET', $plain), $row->snapshot_hash));
        $this->assertFalse($app->encryptionservice->checkout_snapshot_matches(str_replace('Private Street', 'Private  Street', $plain), $row->snapshot_hash));
        $again = $app->shopcheckoutintentservice->reserve($buyer, $quote['view'], $input, 'paystack');
        $this->assertTrue($again['ok']);
        $this->assertSame($first['intent_id'], $again['intent_id']);
        $this->assertSame($first['address_fingerprint'], $again['address_fingerprint']);
        $this->assertNotNull($again['address_fingerprint']);
        // Legacy SHA-256 evidence remains retryable with the identical address.
        $app->db->where('id', $row->id)->update('shop_checkout_intents', array('snapshot_hash' => hash('sha256', $plain)));
        $legacy = $app->shopcheckoutintentservice->reserve($buyer, $quote['view'], $input, 'paystack');
        $this->assertTrue($legacy['ok']);
        $this->assertSame($first['address_fingerprint'], $legacy['address_fingerprint']);
        $this->assertCount(1, $app->rows('shop_checkout_intents'));
        $input['line1'] = 'Different Street';
        $conflict = $app->shopcheckoutintentservice->reserve($buyer, $quote['view'], $input, 'paystack');
        $this->assertFalse($conflict['ok']);
        $input['line1'] = 'Private Street';
        $app->db->where('id', $row->id)->update('shop_checkout_intents', array('snapshot_encrypted' => 'corrupted'));
        $this->assertFalse($app->shopcheckoutintentservice->reserve($buyer, $quote['view'], $input, 'paystack')['ok']);
        $input['line1'] = 'Different Street';
        $this->assertCount(1, $app->rows('shop_checkout_intents'));
        $other = $app->register('intent_other', 'intent-other@example.test');
        $this->assertFalse($app->shopcheckoutintentservice->reserve($other, $quote['view'], $input, 'paystack')['ok']);
        $other_view = $quote['view'];
        $other_view['cart'] = clone $other_view['cart'];
        $other_view['cart']->user_id = $other->id;
        $other_result = $app->shopcheckoutintentservice->reserve($other, $other_view, $input, 'paystack');
        $this->assertTrue($other_result['ok']);
        $this->assertFalse($first['deposit_key'] === $other_result['deposit_key']);
        $this->assertCount(0, $app->rows('marketplace_orders'));
    }

    public function testReviewedFlatRateIsReflectedInTotalAndChangedRateIsNotCharged()
    {
        list($app, $buyer) = $this->app();
        $item = $this->listing($app);
        $this->assertTrue($app->cartservice->add($buyer->id, $item->public_id, 1)['ok']);
        $id = $app->Shipping_method_model->create(array('name'=>'Express', 'carrier'=>null,
            'price'=>'3500.00000000', 'currency'=>'NGN', 'is_active'=>1, 'sorting'=>1));
        $method = $app->db->where('id', $id)->get('shipping_methods')->row();
        $input = array('shipping_method'=>$method->public_id,
            'shipping_address_id'=>$app->__physical_checkout['address']->public_id,
            'idempotency_key'=>'reviewed-flat-rate-test');
        $quote = $app->shopcheckoutservice->quote($buyer->id, $input);
        $this->assertTrue($quote['ok']);
        $this->assertSame('3500.00000000', $quote['view']['shipping_cost']);
        $this->assertSame('4500.00000000', $quote['view']['total']);
        $fingerprint = ShopCheckoutService::quote_fingerprint($quote['view']);
        $before = $app->balance($buyer);
        $app->Shipping_method_model->update_fields($id, array('price'=>'4000.00000000'));
        $changed = $app->shopcheckoutservice->checkout($buyer, $input, null, null, $fingerprint);
        $this->assertSame('QUOTE_CHANGED', $changed['code']);
        $this->assertSame($before, $app->balance($buyer));
        $this->assertCount(0, $app->rows('marketplace_orders'));
        $updated = $app->shopcheckoutservice->quote($buyer->id, $input);
        $this->assertSame('5000.00000000', $updated['view']['total']);
        $result = $app->shopcheckoutservice->checkout($buyer, $input, null, null,
            ShopCheckoutService::quote_fingerprint($updated['view']));
        $this->assertTrue($result['ok'], $result['error'] ?? '');
        $this->assertSame('45000.00000000', $app->balance($buyer));
        $this->assertSame('4000.00000000', $result['orders'][0]->shipping_cost);
    }

    public function testGatewayQuoteGuardRefusesChangedCartAndPricesWithoutCharging()
    {
        list($app, $buyer) = $this->app();
        $one = $this->listing($app, 'Quoted item');
        $two = $this->listing($app, 'Different item');
        $this->assertTrue($app->cartservice->add($buyer->id, $one->public_id, 1)['ok']);
        $input = array('shipping_method' => $app->__physical_checkout['method']->public_id,
            'shipping_address_id' => $app->__physical_checkout['address']->public_id,
            'idempotency_key' => 'gateway-quoted-cart');
        $quote = $app->shopcheckoutservice->quote($buyer->id, $input);
        $this->assertTrue($quote['ok']);
        $fingerprint = ShopCheckoutService::quote_fingerprint($quote['view']);
        $address_hash = ShopCheckoutService::shipping_address_fingerprint($app->__physical_checkout['address']);
        $before = $app->balance($buyer);
        $this->assertTrue($app->cartservice->add($buyer->id, $two->public_id, 1)['ok']);
        $res = $app->shopcheckoutservice->checkout($buyer, $input, $fingerprint, $address_hash);
        $this->assertFalse($res['ok']);
        $this->assertSame('QUOTE_CHANGED', $res['code']);
        $this->assertSame($before, $app->balance($buyer));
        $this->assertCount(0, $app->rows('marketplace_orders'));
        $this->assertSame(2, $app->cartservice->count_for($buyer->id));

        $this->assertTrue($app->cartservice->set_quantity($buyer->id, $two->public_id, 0)['ok']);
        $app->Marketplace_listing_model->update_fields($one->id, array('price' => '1100.00000000'));
        $res = $app->shopcheckoutservice->checkout($buyer, $input, $fingerprint, $address_hash);
        $this->assertFalse($res['ok']);
        $this->assertSame('QUOTE_CHANGED', $res['code']);
        $this->assertSame($before, $app->balance($buyer));
        $this->assertCount(0, $app->rows('marketplace_orders'));
        $app->Marketplace_listing_model->update_fields($one->id, array('price' => '1000.00000000'));
        $address_id = $app->__physical_checkout['address']->id;
        $app->db->where('id', $address_id)->update('shipping_addresses', array('line1' => 'Changed destination'));
        $res = $app->shopcheckoutservice->checkout($buyer, $input, $fingerprint, $address_hash);
        $this->assertFalse($res['ok']);
        $this->assertSame('ADDRESS_CHANGED', $res['code']);
        $this->assertSame($before, $app->balance($buyer));
        $app->db->where('id', $address_id)->update('shipping_addresses', array('line1' => '1 Test Street'));
        $res = $app->shopcheckoutservice->checkout($buyer, $input, $fingerprint, $address_hash);
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertCount(1, $res['orders']);
        $this->assertSame('48750.00000000', $app->balance($buyer));
    }

    public function testCheckoutAllocatesShippingExactlyOnceAcrossPhysicalLines()
    {
        list($app, $buyer) = $this->app();
        $one = $this->listing($app, 'First physical item');
        $two = $this->listing($app, 'Second physical item');
        $this->assertTrue($app->cartservice->add($buyer->id, $one->public_id, 1)['ok']);
        $this->assertTrue($app->cartservice->add($buyer->id, $two->public_id, 1)['ok']);

        $quote = $app->shopcheckoutservice->quote($buyer->id, array(
            'shipping_method' => $app->__physical_checkout['method']->public_id,
        ));
        $this->assertTrue($quote['ok'], $quote['error'] ?? '');
        $this->assertSame('2250.00000000', $quote['view']['total']);
        $res = $app->shopcheckoutservice->checkout($buyer, array(
            'shipping_method' => $app->__physical_checkout['method']->public_id,
            'shipping_address_id' => $app->__physical_checkout['address']->public_id,
            'idempotency_key' => 'physical-checkout-1',
        ));
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertCount(2, $res['orders']);
        $this->assertSame('2250.00000000', bcsub('50000.00000000', $app->balance($buyer), 8));
        $fees = array();
        foreach ($res['orders'] as $placed) $fees[] = (string)$placed->shipping_cost;
        sort($fees);
        $this->assertSame(array('0.00000000', '250.00000000'), $fees);
    }

    public function testCheckoutCompensatesAnEarlierLineWhenALaterChargeFails()
    {
        list($app, $buyer) = $this->app('1500');
        $one = $this->listing($app, 'First physical item');
        $two = $this->listing($app, 'Second physical item');
        $app->cartservice->add($buyer->id, $one->public_id, 1);
        $app->cartservice->add($buyer->id, $two->public_id, 1);

        $res = $app->shopcheckoutservice->checkout($buyer, array(
            'shipping_method' => $app->__physical_checkout['method']->public_id,
            'shipping_address_id' => $app->__physical_checkout['address']->public_id,
            'idempotency_key' => 'physical-checkout-rollback',
        ));
        $this->assertFalse($res['ok']);
        $this->assertSame('1500.00000000', $app->balance($buyer));
        $this->assertSame(2, $app->cartservice->count_for($buyer->id), 'the cart remains retryable');
        $orders = $app->db->get('marketplace_orders')->result();
        $this->assertCount(1, $orders);
        $this->assertSame('REFUNDED', $orders[0]->status);

        // A retry with a fresh idempotency root can now buy both lines after
        // the customer adds funds, rather than treating the compensated prefix
        // as a successful checkout.
        $app->credit($buyer, '1000');
        $retry = $app->shopcheckoutservice->checkout($buyer, array(
            'shipping_method' => $app->__physical_checkout['method']->public_id,
            'shipping_address_id' => $app->__physical_checkout['address']->public_id,
            'idempotency_key' => 'physical-checkout-rollback-retry',
        ));
        $this->assertTrue($retry['ok'], $retry['error'] ?? '');
        $this->assertSame(0, $app->cartservice->count_for($buyer->id));
    }

    public function testShipmentProgressDatesAndHistoryDoNotChangeMoney()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app);
        $purchase = $app->marketplaceservice->purchase($buyer, $this->purchase_input($app, $listing, $buyer));
        $this->assertTrue($purchase['ok']);
        $order = $this->order($app, $purchase);
        $shipment = $app->Shop_order_shipment_model->for_order($order->id);
        $balance = $app->balance($buyer);
        $wallet_count = count($app->rows('wallet_transactions'));
        $bad = $app->shopshippingservice->update($shipment->public_id,
            array('status'=>'PROCESSING', 'estimated_delivery_date'=>'2025-02-30'), $buyer->id);
        $this->assertSame('BAD_DATE', $bad['code']);
        $this->assertSame('PENDING', $app->Shop_order_shipment_model->for_order($order->id)->status);
        $progress = $app->shopshippingservice->update($shipment->public_id,
            array('status'=>'PROCESSING', 'estimated_delivery_date'=>'2030-01-02'), $buyer->id);
        $this->assertTrue($progress['ok'], $progress['error'] ?? '');
        $ready = $app->shopshippingservice->update($shipment->public_id, array('status'=>'READY_FOR_SHIPMENT'), $buyer->id);
        $this->assertTrue($ready['ok']);
        $this->assertSame('READY_FOR_SHIPMENT', $ready['shipment']->status);
        $this->assertSame('PAID', $ready['order']->status);
        $future = $app->shopshippingservice->update($shipment->public_id,
            array('status'=>'SHIPPED', 'tracking_number'=>'TRACK1', 'shipped_date'=>'2999-01-01'), $buyer->id);
        $this->assertSame('BAD_DATE', $future['code']);
        $sent = $app->shopshippingservice->update($shipment->public_id,
            array('status'=>'SHIPPED', 'carrier'=>'Acme', 'tracking_number'=>'TRACK1', 'shipped_date'=>'2020-01-02'), $buyer->id);
        $this->assertTrue($sent['ok']);
        $this->assertSame('2020-01-02 00:00:00', $sent['shipment']->shipped_at);
        $this->assertSame('2030-01-02', $sent['shipment']->estimated_delivery_date);
        $out = $app->shopshippingservice->update($shipment->public_id, array('status'=>'OUT_FOR_DELIVERY'), $buyer->id);
        $this->assertTrue($out['ok']);
        $this->assertSame('OUT_FOR_DELIVERY', $out['shipment']->status);
        $this->assertSame('PAID', $out['order']->status);
        $this->assertSame($balance, $app->balance($buyer));
        $this->assertSame($wallet_count, count($app->rows('wallet_transactions')));
        $reversed = $app->shopshippingservice->update($shipment->public_id, array('status'=>'PROCESSING'), $buyer->id);
        $this->assertSame('BAD_TRANSITION', $reversed['code']);
        $events = array_values(array_filter($app->rows('marketplace_order_events'), function ($row) { return $row['event_type'] === 'SHIPMENT_STATUS'; }));
        $this->assertCount(4, $events);
        $this->assertStringContainsString('READY_FOR_SHIPMENT', $events[1]['note']);
        $this->assertSame((int)$buyer->id, (int)$events[1]['actor_id']);
        $delivered = $app->shopshippingservice->update($shipment->public_id, array('status'=>'DELIVERED'), $buyer->id);
        $this->assertTrue($delivered['ok']);
        $this->assertSame('DELIVERED', $delivered['order']->status);
        $this->assertSame($balance, $app->balance($buyer));
    }

    public function testShipmentTransitionRollsBackWhenHistoryFails()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app);
        $purchase = $app->marketplaceservice->purchase($buyer, $this->purchase_input($app, $listing, $buyer));
        $this->assertTrue($purchase['ok']);
        $shipment = $app->Shop_order_shipment_model->for_order($purchase['order']->id);
        $balance = $app->balance($buyer);
        $failing = new class extends Marketplace_order_model {
            public function record_event($order_id, $actor_id, $event_type, $from, $to, $note = null) { return false; }
        };
        $failing->db = $app->db;
        $app->Marketplace_order_model = $failing;
        $result = $app->shopshippingservice->update($shipment->public_id,
            array('status'=>'PROCESSING', 'estimated_delivery_date'=>'2030-01-02'), $buyer->id);
        $this->assertFalse($result['ok']);
        $this->assertSame('PENDING', $app->Shop_order_shipment_model->for_order($purchase['order']->id)->status);
        $this->assertSame($balance, $app->balance($buyer));
    }

    public function testShipmentLifecycleUpdatesEscrowAndFreezesReturnedParcels()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app);
        $purchase = $app->marketplaceservice->purchase($buyer, $this->purchase_input($app, $listing, $buyer));
        $order = $this->order($app, $purchase);
        $shipment = $app->db->where('marketplace_order_id', $order->id)->get('shop_order_shipments')->row();

        $missing_tracking = $app->shopshippingservice->update($shipment->public_id, array('status' => 'SHIPPED'), 7);
        $this->assertFalse($missing_tracking['ok']);
        $this->assertSame('TRACKING_REQUIRED', $missing_tracking['code']);

        $shipped = $app->shopshippingservice->update($shipment->public_id, array(
            'status' => 'SHIPPED', 'carrier' => 'Acme', 'tracking_number' => 'ABC123',
            'tracking_url' => 'https://carrier.example/ABC123',
        ), 7);
        $this->assertTrue($shipped['ok'], $shipped['error'] ?? '');
        $delivered = $app->shopshippingservice->update($shipment->public_id, array(
            'status' => 'DELIVERED', 'carrier' => 'Acme', 'tracking_number' => 'ABC123',
        ), 7);
        $this->assertTrue($delivered['ok'], $delivered['error'] ?? '');
        $this->assertSame('DELIVERED', $app->db->where('id', $order->id)->get('marketplace_orders')->row()->status);

        $returned = $app->shopshippingservice->update($shipment->public_id, array('status' => 'RETURNED'), 7);
        $this->assertTrue($returned['ok'], $returned['error'] ?? '');
        $this->assertSame('DISPUTED', $app->db->where('id', $order->id)->get('marketplace_orders')->row()->status);
        $this->assertNull($app->db->where('id', $order->id)->get('marketplace_orders')->row()->release_due_at);
    }

    public function testAnInTransitPhysicalOrderCannotBePartRefunded()
    {
        // A partial refund is compensation for goods the buyer keeps. While
        // the parcel is with the carrier there is nothing to keep — and
        // allowing it would strand the order: a part-refunded order can
        // never be recorded delivered, so its escrow remainder would ride
        // the abandonment sweep back to the buyer who still receives the
        // parcel (goods AND full money). Refusing in transit leaves the two
        // honest options: refund in full (cancels the shipment) or wait for
        // delivery, after which the part refund stands.
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app);
        $purchase = $app->marketplaceservice->purchase($buyer, $this->purchase_input($app, $listing, $buyer));
        $this->assertTrue($purchase['ok'], $purchase['error'] ?? '');
        $order = $this->order($app, $purchase);
        $shipment = $app->db->where('marketplace_order_id', $order->id)->get('shop_order_shipments')->row();
        $before = $app->balance($buyer);

        $refused = $app->marketplaceservice->refund_partial($order, '500.00000000', 7, 'agreed discount');
        $this->assertFalse($refused['ok']);
        $this->assertSame('SHIPMENT_IN_TRANSIT', $refused['code']);
        $this->assertSame($before, $app->balance($buyer), 'no money may move for a refused part refund');
        $this->assertSame('PAID', $this->order($app, $purchase)->status);
        $this->assertSame('PENDING', $app->db->where('id', $shipment->id)->get('shop_order_shipments')->row()->status);

        // The exit: once the parcel is delivered the same part refund stands,
        // because the buyer now keeps the goods it is being compensated for.
        $app->shopshippingservice->update($shipment->public_id, array(
            'status' => 'SHIPPED', 'carrier' => 'Acme', 'tracking_number' => 'ABC123',
        ), 7);
        $delivered = $app->shopshippingservice->update($shipment->public_id, array('status' => 'DELIVERED'), 7);
        $this->assertTrue($delivered['ok'], $delivered['error'] ?? '');

        $order = $this->order($app, $purchase);
        $allowed = $app->marketplaceservice->refund_partial($order, '500.00000000', 7, 'agreed discount');
        $this->assertTrue($allowed['ok'], $allowed['error'] ?? '');
        $this->assertSame('PARTIALLY_REFUNDED', $this->order($app, $purchase)->status);
        $this->assertSame('500.00000000', (string)$allowed['refunded']);
    }
}
