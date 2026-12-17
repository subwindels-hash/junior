<?php
use PHPUnit\Framework\TestCase;
require_once dirname(__DIR__).'/_support/FakeDb.php';
require_once dirname(__DIR__).'/_support/IntegrationHarness.php';

/** Real checkout/marketplace/ledger services over the in-memory integration harness. */
class ShopCheckoutExecutionTest extends TestCase {
    private static $root;
    public static function setUpBeforeClass(): void {
        self::$root = dirname(__DIR__, 2);
        if (!defined('BASEPATH')) define('BASEPATH', self::$root.'/system/');
        if (!class_exists('CI_Model')) eval('#[AllowDynamicProperties] class CI_Model { public $db; }');
        if (!function_exists('get_instance')) eval('function &get_instance(){ return $GLOBALS["__fake_ci"]; }');
        if (!function_exists('log_message')) eval('function log_message($l,$m){}');
        require_once self::$root.'/application/core/MY_Model.php';
        require_once self::$root.'/application/helpers/marvy_helper.php';
        require_once self::$root.'/application/libraries/PaymentService.php';
    }
    private function fixture($paid = true) {
        $app = new IntegrationHarness(); $app->seed_minimal();
        $buyer = $app->register('worker_buyer', 'worker-buyer@example.test');
        $now = gmdate('Y-m-d H:i:s');
        $app->db->insert('marketplace_listings', array('public_id'=>'MPL00000000000000000000001',
            'title'=>'Digital book', 'category'=>'DIGITAL_GOODS', 'description'=>'A digital item',
            'product_type'=>'DIGITAL', 'price'=>'1000.00000000', 'promo_price'=>null, 'currency'=>'NGN', 'stock'=>5,
            'delivery_days'=>1, 'status'=>'ACTIVE', 'created_at'=>$now, 'updated_at'=>$now));
        $app->library(array('CartService', 'ShopCheckoutService', 'ShopCheckoutIntentService', 'LedgerService', 'ShopCheckoutExecutionService'));
        $this->assertTrue($app->cartservice->add($buyer->id, 'MPL00000000000000000000001', 1)['ok']);
        $quote = $app->shopcheckoutservice->quote($buyer->id);
        $this->assertTrue($quote['ok']);
        $input = array('idempotency_key'=>'worker-checkout-token-12345');
        $saved = $app->shopcheckoutintentservice->reserve($buyer, $quote['view'], $input, 'paystack');
        $this->assertTrue($saved['ok']);
        $paykey = 'payment:deposit:'.$saved['deposit_key'];
        $reference = 'PAY00000000000000000000001';
        $credit_id = null;
        if ($paid) {
            $wallet = $app->db->where('user_id', $buyer->id)->get('wallets')->row();
            $credit = $app->ledgerservice->credit($wallet->id, '1000', 'DEPOSIT', 'PaymentTransaction', $reference,
                'payment:credit:'.$paykey);
            $this->assertTrue($credit['ok']);
            $credit_id = $app->db->where('idempotency_key', 'payment:credit:'.$paykey)->get('wallet_transactions')->row()->id;
        }
        $app->db->insert('payment_transactions', array('public_id'=>$reference, 'user_id'=>$buyer->id,
            'payment_method_id'=>1, 'amount'=>'1000.00000000', 'fee'=>'0', 'bonus'=>'0',
            'credited_amount'=>'1000.00000000', 'currency'=>'NGN', 'status'=>$paid ? 'SUCCESS' : 'PENDING',
            'wallet_transaction_id'=>$credit_id, 'idempotency_key'=>$paykey,
            'verified_at'=>$paid ? $now : null, 'created_at'=>$now));
        return array($app, $buyer, $app->db->insert_id(), $input);
    }
    public function testVerifiedDigitalCheckoutCompletesWithoutSessionAndOnlyOnce() {
        list($app, $buyer, $payment_id) = $this->fixture();
        // This user's later cart edit must neither change the purchased quote nor be cleared.
        $this->assertTrue($app->cartservice->set_quantity($buyer->id, 'MPL00000000000000000000001', 2)['ok']);
        $result = $app->shopcheckoutexecutionservice->complete($payment_id);
        $this->assertSame('COMPLETED', $result['status']);
        $this->assertSame('DELIVERY_MISSING', $result['reason']);
        $this->assertCount(1, $app->rows('marketplace_orders'));
        $this->assertSame('0.00000000', $app->balance($buyer));
        $this->assertSame(2, (int)$app->cartservice->view($buyer->id)['lines'][0]['item']->quantity);
        $before = count($app->rows('wallet_transactions'));
        $again = $app->shopcheckoutexecutionservice->complete($payment_id);
        $this->assertSame('COMPLETED', $again['status']);
        $this->assertSame($result['order_id'], $again['order_id']);
        $this->assertSame($before, count($app->rows('wallet_transactions')));
        $this->assertCount(1, $app->rows('marketplace_orders'));
        list($debits, $credits) = $app->ledger_is_balanced(); $this->assertSame($debits, $credits);
    }
    public function testEligibleDigitalOrderAlsoGrantsExistingProductAccessOnce() {
        list($app, $buyer, $id) = $this->fixture();
        $listing = $app->Marketplace_listing_model->find_public('MPL00000000000000000000001', false);
        $app->model('Digital_product_model');
        $app->Digital_product_model->create(array('listing_id'=>(int)$listing->id,
            'download_url'=>'https://example.com/resource', 'storage_key'=>null));
        $result = $app->shopcheckoutexecutionservice->complete($id);
        $this->assertSame('COMPLETED', $result['status']);
        $this->assertNull($result['reason']);
        $this->assertCount(1, $app->rows('digital_deliveries'));
        $this->assertSame('COMPLETED', $app->shopcheckoutexecutionservice->complete($id)['status']);
        $this->assertCount(1, $app->rows('digital_deliveries'));
    }

    public function testExistingSameCheckoutOrderIsLinkedWithoutAnotherDebit() {
        list($app, $buyer, $id, $input) = $this->fixture();
        $prior = $app->shopcheckoutservice->checkout($buyer, $input);
        $this->assertTrue($prior['ok'], $prior['error'] ?? '');
        $before = count($app->rows('wallet_transactions'));
        $result = $app->shopcheckoutexecutionservice->complete($id);
        $this->assertSame('COMPLETED', $result['status']);
        $this->assertSame((int)$prior['orders'][0]->id, (int)$result['order_id']);
        $this->assertSame($before, count($app->rows('wallet_transactions')));
        $this->assertCount(1, $app->rows('marketplace_orders'));
    }
    public function testUnrecognizedCartIsNotAutomaticallyPurchased() {
        list($app, $buyer, $id) = $this->fixture();
        $row = $app->rows('shop_checkout_intents')[0];
        $plain = $app->encryptionservice->open($row['snapshot_encrypted']);
        $snapshot = json_decode($plain, true);
        $snapshot['lines'][0]['type'] = 'PHYSICAL';
        $plain = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $app->db->where('id', $row['id'])->update('shop_checkout_intents', array(
            'snapshot_encrypted'=>$app->encryptionservice->encrypt($plain), 'snapshot_hash'=>hash('sha256', $plain)));
        $this->assertSame('NOT_SUPPORTED', $app->shopcheckoutexecutionservice->complete($id)['status']);
        $this->assertCount(0, $app->rows('marketplace_orders'));
        $this->assertSame('1000.00000000', $app->balance($buyer));
    }
    public function testReconciliationEvidenceIsReadOnlyAndScopedToBuyerAndDeposit() {
        list($app, $buyer, $payment_id) = $this->fixture();
        $intent = (object)$app->rows('shop_checkout_intents')[0];
        $evidence = $app->Shop_checkout_intent_model->reconciliation_evidence($intent);
        $this->assertSame((int)$payment_id, (int)$evidence['payment']->id);
        $this->assertNull($evidence['execution']);
        $this->assertFalse($evidence['mismatch']);
        $result = $app->shopcheckoutexecutionservice->complete($payment_id);
        $evidence = $app->Shop_checkout_intent_model->reconciliation_evidence($intent);
        $this->assertSame('COMPLETED', $evidence['execution']->status);
        $this->assertSame((int)$result['order_id'], (int)$evidence['order']->id);
        $this->assertFalse($evidence['mismatch']);
        $foreign = clone $intent;
        $foreign->user_id = (int)$buyer->id + 100;
        $evidence = $app->Shop_checkout_intent_model->reconciliation_evidence($foreign);
        $this->assertNull($evidence['payment']);
        $this->assertNull($evidence['order']);
        $this->assertTrue($evidence['mismatch']);
        $app->db->where('intent_id', $intent->id)->update('shop_checkout_executions', array('order_id'=>99999));
        $evidence = $app->Shop_checkout_intent_model->reconciliation_evidence($intent);
        $this->assertNull($evidence['order']);
        $this->assertTrue($evidence['mismatch']);
        $this->assertCount(1, $app->rows('marketplace_orders'));
        $this->assertCount(2, $app->rows('wallet_transactions'));
    }
    public function testCheckoutEvidenceUiHasSafeReadOnlyTriageWiring() {
        $controller = file_get_contents(self::$root.'/application/controllers/admin/Marketplace.php');
        $view = file_get_contents(self::$root.'/application/views/admin/marketplace/checkout_intent.php');
        $grid = file_get_contents(self::$root.'/application/views/admin/marketplace/index.php');
        $model = file_get_contents(self::$root.'/application/models/Shop_checkout_intent_model.php');
        $this->assertStringContainsString("require_perm('marketplace.view')", $controller);
        $this->assertStringContainsString("can('payments.view')", $controller);
        $this->assertStringContainsString('reconciliation_evidence($row)', $controller);
        $this->assertStringContainsString('does not prove no order exists', $view);
        $this->assertStringNotContainsString('<form', $view);
        $this->assertStringContainsString('name="execution"', $grid);
        $this->assertStringContainsString("where('sce.id', null)", $model);
        $this->assertStringContainsString("or_like('pt.internal_reference'", $model);
        $this->assertStringContainsString("or_like('so.po_number'", $model);
    }
    public function testLegacySnapshotCanStillComplete() {
        list($app, $buyer, $id) = $this->fixture();
        $intent = $app->rows('shop_checkout_intents')[0];
        $plain = $app->encryptionservice->open($intent['snapshot_encrypted']);
        $app->db->where('id', $intent['id'])->update('shop_checkout_intents', array('snapshot_hash' => hash('sha256', $plain)));
        $this->assertSame('COMPLETED', $app->shopcheckoutexecutionservice->complete($id)['status']);
        $this->assertCount(1, $app->rows('marketplace_orders'));
    }
    public function testTamperedSnapshotFailsClosed() {
        list($app, $buyer, $id) = $this->fixture();
        $intent = $app->rows('shop_checkout_intents')[0];
        $app->db->where('id', $intent['id'])->update('shop_checkout_intents', array('snapshot_hash'=>str_repeat('0', 64)));
        $this->assertSame('REVIEW', $app->shopcheckoutexecutionservice->complete($id)['status']);
        $this->assertCount(0, $app->rows('marketplace_orders'));
        $this->assertSame('1000.00000000', $app->balance($buyer));
    }
    public function testVerifiedWebhookAndCronAreWiredToTheSharedClaim() {
        $webhook = file_get_contents(self::$root.'/application/controllers/Webhooks.php');
        $cron = file_get_contents(self::$root.'/application/libraries/CronWorkers.php');
        $wallet = file_get_contents(self::$root.'/application/controllers/dashboard/Wallet.php');
        $this->assertStringContainsString('record_webhook(', $webhook);
        $this->assertStringContainsString('shopcheckoutexecutionservice->complete(', $webhook);
        $this->assertStringContainsString('shopcheckoutexecutionservice->complete(', $cron);
        $this->assertStringContainsString('shopcheckoutexecutionservice->complete(', $wallet);
    }

    public function testPendingAndChangedPriceNeverDebitAndRemainReviewable() {
        list($pending, $buyer, $id) = $this->fixture(false);
        $this->assertSame('NOT_APPLICABLE', $pending->shopcheckoutexecutionservice->complete($id)['status']);
        $this->assertCount(0, $pending->rows('shop_checkout_executions'));
        list($app, $buyer, $payment_id) = $this->fixture();
        $app->db->where('public_id', 'MPL00000000000000000000001')->update('marketplace_listings', array('price'=>'1200.00000000'));
        $result = $app->shopcheckoutexecutionservice->complete($payment_id);
        $this->assertSame('REVIEW', $result['status']);
        $this->assertSame('1000.00000000', $app->balance($buyer));
        $this->assertCount(0, $app->rows('marketplace_orders'));
        $this->assertSame('REVIEW', $app->shopcheckoutexecutionservice->complete($payment_id)['status']);
        $this->assertCount(1, $app->rows('shop_checkout_executions'));
    }
    public function testExceptionAfterDebitRollsBackPurchaseAndNeverRetries() {
        list($app, $buyer, $id) = $this->fixture();
        $app->marketplaceservice = new class($app) {
            private $app;
            public function __construct($app) { $this->app = $app; }
            public function purchase($user, $input) {
                $wallet = $this->app->db->where('user_id', $user->id)->get('wallets')->row();
                $this->app->ledgerservice->charge($wallet->id, '1000', 'ServiceTransaction', 123, 'injected-failure');
                throw new RuntimeException('interrupted after ledger debit');
            }
        };
        $this->assertSame('REVIEW', $app->shopcheckoutexecutionservice->complete($id)['status']);
        $this->assertSame('1000.00000000', $app->balance($buyer));
        $this->assertCount(0, $app->rows('marketplace_orders'));
        $this->assertCount(1, $app->rows('wallet_transactions'));
        $this->assertSame('REVIEW', $app->shopcheckoutexecutionservice->complete($id)['status']);
        $this->assertSame('1000.00000000', $app->balance($buyer));
    }

    public function testWalletMovementAfterDepositDoesNotSpendUnrelatedFunds() {
        list($app, $buyer, $id) = $this->fixture();
        $this->assertTrue($app->credit($buyer, '500')['ok']);
        $before = count($app->rows('wallet_transactions'));
        $this->assertSame('REVIEW', $app->shopcheckoutexecutionservice->complete($id)['status']);
        $this->assertCount(0, $app->rows('marketplace_orders'));
        $this->assertSame('1500.00000000', $app->balance($buyer));
        $this->assertSame($before, count($app->rows('wallet_transactions')));
    }

    public function testInvalidCreditAndInterruptedClaimCannotStartAnotherCharge() {
        list($app, $buyer, $id) = $this->fixture();
        $tx = $app->db->where('id', $id)->get('payment_transactions')->row();
        $app->db->where('id', $tx->wallet_transaction_id)->update('wallet_transactions', array('direction'=>'DEBIT'));
        $this->assertSame('REVIEW', $app->shopcheckoutexecutionservice->complete($id)['status']);
        $this->assertCount(0, $app->rows('marketplace_orders'));
        $this->assertSame('1000.00000000', $app->balance($buyer));
        list($app2, $buyer2, $id2) = $this->fixture();
        $intent = $app2->rows('shop_checkout_intents')[0];
        $app2->db->insert('shop_checkout_executions', array('intent_id'=>$intent['id'], 'payment_transaction_id'=>$id2,
            'status'=>'PROCESSING', 'created_at'=>gmdate('Y-m-d H:i:s'), 'updated_at'=>gmdate('Y-m-d H:i:s')));
        $this->assertSame('PROCESSING', $app2->shopcheckoutexecutionservice->complete($id2)['status']);
        $this->assertCount(0, $app2->rows('marketplace_orders'));
        $this->assertSame('1000.00000000', $app2->balance($buyer2));
    }
}
