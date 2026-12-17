<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/_support/FakeDb.php';
require_once dirname(__DIR__).'/_support/IntegrationHarness.php';

/**
 * Marketplace fulfilment: escrow, refunds and what the buyer keeps.
 *
 * Two defects at the seams between modules, which is where this build keeps
 * putting them:
 *
 *  1. **The stuck-purchase sweep did not know what escrow is.** A marketplace
 *     purchase sits in PROCESSING for the whole inspection window — 72 hours
 *     by default, up to 30 days — because that is what escrow *is*. The
 *     recovery sweep added for the vendor-abandonment case treats any
 *     in-flight purchase older than 24 hours as abandoned, so it would have
 *     refunded buyers of goods that had already shipped, left the order at
 *     DELIVERED, left the stock decremented, and then broken the release
 *     worker when it tried to settle a transaction that was already terminal.
 *
 *  2. **A refunded digital order kept its download.** `ShopDeliveryService`
 *     has had `revoke()` since it shipped, wired to an admin button and to
 *     nothing else. Refunding a digital purchase — a dispute resolved in the
 *     buyer's favour, say — returned the money and left the file in the
 *     buyer's "My Downloads" for ever. They kept the product and the payment.
 */
class MarketplaceFulfilmentTest extends TestCase
{
    private static $root;

    public static function setUpBeforeClass(): void
    {
        self::$root = dirname(dirname(__DIR__));
        if (!defined('BASEPATH')) define('BASEPATH', self::$root.'/system/');
        if (!class_exists('CI_Model')) {
            eval('#[AllowDynamicProperties] class CI_Model { public $db; }');
        }
        if (!function_exists('get_instance')) {
            eval('function &get_instance(){ return $GLOBALS["__fake_ci"]; }');
        }
        if (!function_exists('log_message')) eval('function log_message($l,$m){}');
        require_once self::$root.'/application/core/MY_Model.php';
        require_once self::$root.'/application/helpers/marvy_helper.php';
    }

    private function app($balance = '50000')
    {
        $app = new IntegrationHarness();
        $app->seed_minimal();
        $buyer = $app->register('buyer', 'buyer@x.test');
        $app->credit($buyer, $balance);
        $app->library(array('LedgerService', 'TransactionEngine', 'MarketplaceService',
                            'ShopDeliveryService', 'CronWorkers', 'ShopShippingService'));
        $app->model(array('Service_transaction_model', 'Marketplace_order_model',
                          'Marketplace_listing_model', 'Digital_delivery_model',
                          'Digital_product_model', 'Physical_product_model',
                          'Shipping_address_model', 'Shipping_method_model',
                          'Shop_order_shipment_model', 'Wallet_model', 'Setting_model',
                          'Service_transaction_status_history_model'));
        $app->db->insert('shipping_methods', array(
            'public_id' => 'SHP'.str_pad((string)random_int(1, 999999), 23, '0', STR_PAD_LEFT),
            'name' => 'Standard', 'carrier' => 'Acme', 'price' => '250.00000000',
            'currency' => 'NGN', 'estimated_days_min' => 2, 'estimated_days_max' => 5,
            'is_active' => 1, 'sorting' => 0, 'created_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ));
        $method = $app->db->where('id', $app->db->insert_id())->get('shipping_methods')->row();
        $app->db->insert('shipping_addresses', array(
            'public_id' => 'SAD'.str_pad((string)random_int(1, 999999), 23, '0', STR_PAD_LEFT),
            'user_id' => $buyer->id, 'full_name' => 'Buyer', 'phone' => '08000000000',
            'line1' => '1 Test Street', 'line2' => null, 'city' => 'Abuja', 'state' => 'FCT',
            'postal_code' => '900001', 'country_code' => 'NG', 'is_default' => 1,
            'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'),
        ));
        $address = $app->db->where('id', $app->db->insert_id())->get('shipping_addresses')->row();
        $app->__physical_checkout = array('address' => $address, 'method' => $method);
        return array($app, $buyer);
    }

    /** A listing the platform sells, optionally with a file behind it. */
    private function listing($app, $digital = false, $stock = 5)
    {
        $now = gmdate('Y-m-d H:i:s');
        $app->db->insert('marketplace_listings', array(
            'public_id' => 'MLS'.str_pad((string)random_int(1, 999999), 23, '0', STR_PAD_LEFT),
            'category' => 'DIGITAL_GOODS',
            'title' => $digital ? 'An ebook' : 'A mug',
            'description' => 'Something to buy.',
            'product_type' => $digital ? 'DIGITAL' : 'PHYSICAL',
            'price' => '1000.00000000', 'currency' => 'NGN',
            'promo_price' => null, 'is_featured' => 0, 'image' => null,
            'stock' => $stock, 'delivery_days' => 1, 'status' => 'ACTIVE',
            'created_at' => $now, 'updated_at' => $now,
        ));
        $listing = $app->db->where('id', $app->db->insert_id())->get('marketplace_listings')->row();

        if ($digital) {
            $app->db->insert('digital_products', array(
                'public_id' => 'DGP'.str_pad((string)random_int(1, 999999), 23, '0', STR_PAD_LEFT),
                'listing_id' => $listing->id,
                'storage_key' => 'storage/digital/book.pdf',
                'original_filename' => 'book.pdf',
                'mime_type' => 'application/pdf', 'size_bytes' => 2048,
                'download_limit' => 5, 'link_ttl_hours' => 24,
                'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'),
            ));
        } else {
            $app->db->insert('physical_products', array(
                'public_id' => 'PPR'.str_pad((string)random_int(1, 999999), 23, '0', STR_PAD_LEFT),
                'listing_id' => $listing->id, 'sku' => 'MUG-'.random_int(1, 999999),
                'weight_grams' => 350, 'length_cm' => '12.00', 'width_cm' => '10.00',
                'height_cm' => '10.00', 'requires_shipping' => 1,
                'created_at' => $now, 'updated_at' => $now,
            ));
        }
        return $listing;
    }

    private function buy($app, $buyer, $listing, $quantity = 1)
    {
        $input = array('listing' => $listing->public_id, 'quantity' => $quantity);
        if (strtoupper((string)$listing->product_type) === 'PHYSICAL') {
            $input['shipping_address_id'] = $app->__physical_checkout['address']->id;
            $input['shipping_method_id'] = $app->__physical_checkout['method']->id;
        }
        return $app->marketplaceservice->purchase($buyer, $input);
    }

    private function deliver_physical($app, $order)
    {
        $shipment = $app->db->where('marketplace_order_id', $order->id)
            ->get('shop_order_shipments')->row();
        $this->assertNotNull($shipment);
        $this->assertTrue($app->shopshippingservice->update($shipment->public_id, array(
            'status' => 'SHIPPED', 'carrier' => 'Acme', 'tracking_number' => 'ABC123',
        ), null)['ok']);
        return $app->shopshippingservice->update($shipment->public_id, array(
            'status' => 'DELIVERED', 'carrier' => 'Acme', 'tracking_number' => 'ABC123',
        ), null);
    }

    private function order_of($app, $public_id)
    {
        return $app->db->where('public_id', $public_id)->get('marketplace_orders')->row();
    }

    private function age_transaction($app, $order, $expression)
    {
        $app->db->where('id', $order->service_transaction_id)->update('service_transactions',
            array('created_at' => gmdate('Y-m-d H:i:s', strtotime($expression))));
    }

    /* =============== escrow is not the same thing as "stuck" ============= */

    public function testEscrowIsNotSweptAwayWhileTheInspectionWindowIsOpen()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app);
        $bought = $this->buy($app, $buyer, $listing);
        $this->assertTrue($bought['ok'], $bought['error'] ?? '');
        $order = $this->order_of($app, $bought['order']->public_id);
        $balance = $app->balance($buyer);

        // Two days in: past the generic 24-hour backstop, inside the 72-hour
        // escrow window the buyer agreed to.
        $this->age_transaction($app, $order, '-48 hours');
        $summary = $app->cronworkers->service_recovery();

        $fresh = $this->order_of($app, $order->public_id);
        $this->assertSame('PAID', $fresh->status,
            'refunding an order still in escrow would pay back a buyer whose goods are on their way');
        $this->assertSame($balance, $app->balance($buyer), 'and no money may move');
        $this->assertSame(1, $summary['skipped']);
    }

    /**
     * Once the release worker has plainly stopped running, the buyer must not
     * be left funding an order nobody will ever settle.
     */
    public function testAnEscrowNobodyEverReleasedIsEventuallyRefunded()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app, false, 5);
        $bought = $this->buy($app, $buyer, $listing);
        $order = $this->order_of($app, $bought['order']->public_id);
        $before = $app->balance($buyer);

        $this->age_transaction($app, $order, '-30 days');
        $app->cronworkers->service_recovery();

        $fresh = $this->order_of($app, $order->public_id);
        $this->assertSame('REFUNDED', $fresh->status);
        $this->assertSame(bcadd($before, (string)$order->gross_amount, 8), $app->balance($buyer));
    }

    /** And the escrow row, the stock and the ledger must move together. */
    public function testAnAbandonedEscrowPutsTheStockBack()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app, false, 5);
        $this->buy($app, $buyer, $listing);
        $after_purchase = (int)$app->db->where('id', $listing->id)
            ->get('marketplace_listings')->row()->stock;
        $this->assertSame(4, $after_purchase, 'the purchase took a unit');

        $order = $app->db->where('listing_id', $listing->id)->get('marketplace_orders')->row();
        $this->age_transaction($app, $order, '-30 days');
        $app->cronworkers->service_recovery();

        $this->assertSame(5, (int)$app->db->where('id', $listing->id)
            ->get('marketplace_listings')->row()->stock,
            'a refunded order that kept its stock reserved sells one fewer of everything, for ever');
    }

    /* ================= a refund takes the goods back too ================= */

    public function testPaidDigitalRecoveryGrantsOnceWithoutAnotherCharge() {
        list($app, $buyer) = $this->app();
        $staff = $app->register('operator', 'operator@x.test');
        $listing = $this->listing($app, true);
        $app->db->where('listing_id', $listing->id)->update('digital_products', array('download_url' => 'https://example.test/file'));
        $bought = $this->buy($app, $buyer, $listing);
        $this->assertTrue($bought['ok']);
        $order = $bought['order'];
        $app->db->where('marketplace_order_id', $order->id)->delete('digital_deliveries');
        $balance = $app->balance($buyer);
        $before_orders = count($app->db->get('marketplace_orders')->result());
        $before_transactions = count($app->db->get('wallet_transactions')->result());
        $result = $app->shopdeliveryservice->retry_paid_delivery($order->public_id, $staff->id, 'Restore missing delivery', 'recovery-test');
        $this->assertTrue($result['ok'], $result['error'] ?? '');
        $this->assertTrue($result['created']);
        $this->assertCount(1, $app->db->where('marketplace_order_id', $order->id)->get('digital_deliveries')->result());
        $this->assertSame($balance, $app->balance($buyer));
        $this->assertCount($before_transactions, $app->db->get('wallet_transactions')->result());
        $this->assertCount($before_orders, $app->db->get('marketplace_orders')->result());
        $again = $app->shopdeliveryservice->retry_paid_delivery($order->public_id, $staff->id, 'Confirm recovery');
        $this->assertTrue($again['ok']);
        $this->assertFalse($again['created']);
        $this->assertCount(1, $app->db->where('marketplace_order_id', $order->id)->get('digital_deliveries')->result());
        $this->assertCount(2, $app->db->where('action', 'shop.download.recovery')->get('audit_logs')->result());
    }
    public function testDigitalRecoveryRefusesUnpaidRefundedAndRevokedOrders() {
        list($app, $buyer) = $this->app();
        $staff = $app->register('operator', 'operator@x.test');
        $listing = $this->listing($app, true);
        $app->db->where('listing_id', $listing->id)->update('digital_products', array('download_url' => 'https://example.test/file'));
        $bought = $this->buy($app, $buyer, $listing);
        $order = $bought['order'];
        $this->assertFalse($app->shopdeliveryservice->retry_paid_delivery($order->public_id, $staff->id, '')['ok']);
        $app->db->where('marketplace_order_id', $order->id)->update('digital_deliveries', array('revoked' => 1));
        $this->assertFalse($app->shopdeliveryservice->retry_paid_delivery($order->public_id, $staff->id, 'Restore')['ok']);
        $app->db->where('marketplace_order_id', $order->id)->delete('digital_deliveries');
        $app->db->where('id', $order->service_transaction_id)->update('service_transactions', array('status' => 'PENDING'));
        $this->assertFalse($app->shopdeliveryservice->retry_paid_delivery($order->public_id, $staff->id, 'Restore')['ok']);
        $app->db->where('id', $order->service_transaction_id)->update('service_transactions', array('status' => 'PROCESSING', 'wallet_transaction_id' => null));
        $this->assertFalse($app->shopdeliveryservice->retry_paid_delivery($order->public_id, $staff->id, 'Restore')['ok']);
        $app->db->where('id', $order->id)->update('marketplace_orders', array('status' => 'REFUNDED'));
        $this->assertFalse($app->shopdeliveryservice->retry_paid_delivery($order->public_id, $staff->id, 'Restore')['ok']);
        $this->assertCount(0, $app->db->where('marketplace_order_id', $order->id)->get('digital_deliveries')->result());
    }
    public function testDigitalRecoveryRollsBackWhenAuditFails() {
        list($app, $buyer) = $this->app();
        $staff = $app->register('operator', 'operator@x.test');
        $listing = $this->listing($app, true);
        $app->db->where('listing_id', $listing->id)->update('digital_products', array('download_url' => 'https://example.test/file'));
        $order = $this->buy($app, $buyer, $listing)['order'];
        $app->db->where('marketplace_order_id', $order->id)->delete('digital_deliveries');
        $before = $app->balance($buyer);
        $app->Audit_log_model = new DigitalRecoveryFailingAudit();
        $this->assertFalse($app->shopdeliveryservice->retry_paid_delivery($order->public_id, $staff->id, 'Recovery')['ok']);
        $this->assertCount(0, $app->db->where('marketplace_order_id', $order->id)->get('digital_deliveries')->result());
        $this->assertSame($before, $app->balance($buyer));
    }

    public function testDigitalRecoveryRefusesMissingFile() {
        list($app, $buyer) = $this->app();
        $staff = $app->register('operator', 'operator@x.test');
        $listing = $this->listing($app, true);
        $order = $this->buy($app, $buyer, $listing)['order'];
        $app->db->where('marketplace_order_id', $order->id)->delete('digital_deliveries');
        $res = $app->shopdeliveryservice->retry_paid_delivery($order->public_id, $staff->id, 'Fix missing file');
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('not available', $res['error']);
        $this->assertCount(0, $app->db->where('marketplace_order_id', $order->id)->get('digital_deliveries')->result());
    }

    public function testRefundingADigitalOrderRevokesTheDownload()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app, true);
        $bought = $this->buy($app, $buyer, $listing);
        $this->assertTrue($bought['ok'], $bought['error'] ?? '');
        $order = $this->order_of($app, $bought['order']->public_id);

        $delivery = $app->db->where('marketplace_order_id', $order->id)
            ->get('digital_deliveries')->row();
        $this->assertNotNull($delivery, 'buying a digital listing grants the download');
        $this->assertSame(0, (int)$delivery->revoked);

        $app->marketplaceservice->refund($order, null, 'Dispute resolved for the buyer');

        $after = $app->db->where('id', $delivery->id)->get('digital_deliveries')->row();
        $this->assertSame(1, (int)$after->revoked,
            'the buyer kept both the file and the money before this');
        $this->assertNotEmpty($after->revoked_reason);
    }

    public function testARefundOnAPhysicalOrderHasNoDownloadToRevokeAndStillSucceeds()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app, false);
        $bought = $this->buy($app, $buyer, $listing);
        $order = $this->order_of($app, $bought['order']->public_id);
        $before = $app->balance($buyer);

        $res = $app->marketplaceservice->refund($order, null, 'Never arrived');

        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertSame(bcadd($before, (string)$order->gross_amount, 8), $app->balance($buyer));
    }

    /** A released order is a completed sale; refunding it is a different act. */
    public function testAReleasedOrderIsNotRefundedByTheSweep()
    {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app);
        $bought = $this->buy($app, $buyer, $listing);
        $order = $this->order_of($app, $bought['order']->public_id);
        $this->assertTrue($this->deliver_physical($app, $order)['ok']);
        $released = $app->marketplaceservice->release(
            $this->order_of($app, $order->public_id), 'ADMIN', null);
        $this->assertTrue($released['ok'], $released['error'] ?? '');
        $balance = $app->balance($buyer);

        $this->age_transaction($app, $order, '-60 days');
        $app->cronworkers->service_recovery();

        $this->assertSame($balance, $app->balance($buyer),
            'a completed sale is not an abandoned one, however old');
        $this->assertSame('COMPLETED', $this->order_of($app, $order->public_id)->status);
    }

    /* ========================= the wiring is real ======================== */

    public function testTheSweepDelegatesMarketplaceToTheServiceThatOwnsEscrow()
    {
        $src = file_get_contents(self::$root.'/application/libraries/CronWorkers.php');
        $this->assertStringContainsString('marketplaceservice->refund', $src,
            'a bare ledger reversal leaves the order and the stock behind');
        $this->assertStringContainsString('marketplace_auto_release_hours', $src,
            'the escrow window has to be read, not assumed');

        $marketplace = file_get_contents(self::$root.'/application/libraries/MarketplaceService.php');
        $this->assertStringContainsString('revoke_for_order', $marketplace,
            'a refund must take the goods back as well as return the money');
    }
}

class DigitalRecoveryFailingAudit {
    public function record(...$args) { return false; }
}
