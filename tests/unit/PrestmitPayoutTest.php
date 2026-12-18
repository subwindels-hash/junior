<?php
use PHPUnit\Framework\TestCase;
require_once dirname(__DIR__).'/_support/IntegrationHarness.php';

/**
 * Money-moving Prestmit payouts: customer bank payouts of gift-card sale
 * proceeds and staff treasury transfers. Every send is a single, audited,
 * never-retried POST with a PIN typed by staff and never stored.
 */
class PrestmitPayoutTest extends TestCase {
    private $app;
    private $user;
    private $staff;
    private $provider;
    private $http;
    public static function setUpBeforeClass(): void {
        if (!class_exists('CI_Model')) eval('#[AllowDynamicProperties] class CI_Model { public $db; }');
        if (!function_exists('get_instance')) eval('function &get_instance(){ return $GLOBALS["__fake_ci"]; }');
        if (!function_exists('log_message')) eval('function log_message($level,$message){}');
        require_once dirname(__DIR__, 2).'/application/core/MY_Model.php';
        require_once dirname(__DIR__, 2).'/application/helpers/marvy_helper.php';
        require_once dirname(__DIR__, 2).'/application/libraries/PrestmitAdapter.php';
    }
    protected function setUp(): void {
        unset($GLOBALS['__marvy_base_currency']);
        $this->app = new IntegrationHarness(array('prestmit_sell_enabled' => true,
            'prestmit_sell_margin_percent' => '5', 'prestmit_bank_payouts_enabled' => true,
            'prestmit_treasury_payouts_enabled' => true));
        $this->app->seed_minimal();
        $this->app->db->insert('giftcard_payout_control', array('id'=>1, 'enabled'=>1));
        $this->user = $this->app->register('payout_seller', 'payout-seller@x.test');
        $this->staff = $this->app->register('payout_staff', 'payout-staff@x.test');
        $this->app->library('EncryptionService');
        $this->app->model('Provider_model');
        $this->provider = $this->app->Provider_model->create(array('public_id' => marvy_public_id(),
            'name' => 'Prestmit sandbox', 'api_type' => 'PRESTMIT', 'status' => 'ACTIVE', 'currency' => 'NGN',
            'api_url' => PrestmitAdapter::SANDBOX_URL, 'created_at' => gmdate('Y-m-d H:i:s'),
            'api_key_encrypted' => $this->app->encryptionservice->encrypt(json_encode(array(
                'api_key' => 'payout-key', 'api_secret' => 'payout-secret', 'account_pin' => '9999')))));
        $this->app->config->set_item('prestmit_sell_provider_id', $this->provider->id);
        $this->http = new PrestmitPayoutHttp();
        $this->app->securehttpclient = $this->http;
        $this->app->library(array('GiftcardSellService', 'PrestmitPayoutService'));
    }
    protected function tearDown(): void { unset($GLOBALS['__marvy_base_currency']); }

    private function response($data, $code = 200) { return array('http_code' => $code, 'body' => json_encode($data)); }
    private function svc() { return $this->app->prestmitpayoutservice; }
    private function payout($id) { return $this->app->Prestmit_payout_model->find($id); }
    private function sale($id) { return $this->app->Giftcard_sale_model->private_row($id); }
    private function audits($action) { return $this->app->db->where('action', $action)->get('audit_logs')->result(); }

    private function saveAccount($user = null, $number = '0123456789', $approve = true) {
        $this->http->queue[] = $this->response(array('data' => array(array('id' => 66, 'name' => 'GTBANK', 'available' => true),
            array('id' => 152, 'name' => 'ZENITH', 'available' => false))));
        $this->http->queue[] = $this->response(array('success' => true, 'data' => array('id' => 501, 'bank' => 'GTBANK',
            'accountNumber' => $number, 'accountName' => 'ADA SELLER', 'status' => 'ACTIVE')), 201);
        $res = $this->svc()->save_account($user ?: $this->user, '66', $number);
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        if ($approve) $this->approveAccount($user ?: $this->user, $res['account']);
        return $res['account'];
    }
    private function approveAccount($owner, $account) {
        $this->app->authservice = new PrestmitReviewTestAuth($this->staff);
        $this->app->library('BankVerificationService');
        $svc = $this->app->bankverificationservice;
        $preview = $svc->review_preview($owner->id, 'PROVIDER', $account->id);
        $this->assertNotNull($preview);
        $this->assertTrue($svc->review($owner->id, 'PROVIDER', $account->id, $preview['fingerprint'], 'VERIFY', '', null, $preview['history_id'])['ok']);
    }
    /**
     * Quote → submit → dispatch → COMPLETED. The legacy $method input is
     * ignored by the service (there is only one settlement path now) but is
     * still posted so tests prove old WALLET form posts cannot wallet-pay.
     */
    private function settledBankSale($proceeds = '90000', $method = 'BANK') {
        $this->http->queue[] = $this->response(array('sellGiftcardPayoutMethods' => array(array('name' => 'NAIRA', 'available' => true)),
            'sellableGiftcards' => array(array('id' => 12, 'name' => 'Apple US eCode', 'form' => 'Ecode', 'rate' => 900, 'minimum' => 10))));
        $q = $this->app->giftcardsellservice->quote($this->user, array('giftcard_id' => '12', 'amount' => '100', 'payout_method' => $method));
        $this->assertTrue($q['ok'], $q['error'] ?? '');
        $sale = $q['sale'];
        $this->assertTrue($this->app->giftcardsellservice->submit($this->user, $sale->public_id, 'PRIVATE-CARD-CODE-123', '1')['ok']);
        $this->http->queue[] = $this->response(array('success' => true, 'trade' => array('reference' => 'SGC-123')));
        $this->assertTrue($this->app->giftcardsellservice->dispatch($sale->id, $this->staff->id)['ok']);
        $this->http->queue[] = $this->response(array('data' => array(array('reference' => 'SGC-123', 'status' => 'COMPLETED',
            'totalAmount' => $proceeds, 'giftcard' => array('id' => 12), 'payoutMethod' => 'NAIRA'))));
        $this->assertTrue($this->app->giftcardsellservice->reconcile($sale->id)['ok']);
        return $this->sale($sale->id);
    }
    private function queuedPayout() {
        $this->saveAccount();
        $sale = $this->settledBankSale();
        $row = $this->app->Prestmit_payout_model->for_sale($sale->id);
        $this->assertNotNull($row);
        return $row;
    }
    private function sendAccepted($row) {
        $this->http->queue[] = $this->response(array('success' => true, 'data' => array('id' => 7001,
            'amount' => '85500.00', 'status' => 'PENDING', 'partnersApiIdentifier' => $row->public_id.'-1')));
        return $this->svc()->send($row->id, $this->staff->id, '4321', '', '1');
    }
    private function history($id, $status, $amount = '85500.00', $bank = 501) {
        $this->http->queue[] = $this->response(array('data' => array(array('id' => $id, 'amount' => $amount,
            'status' => $status, 'bankAccount' => array('id' => $bank, 'accountNumber' => '0123456789', 'accountName' => 'ADA SELLER')))));
    }

    /* ----------------------------- accounts ----------------------------- */

    public function testSavedAccountIsVerifiedEncryptedAndNeverProjectsTheFullNumber() {
        $super = $this->app->register('bank_admin', 'bank-admin@x.test', 'Str0ng!pass1', 'SUPER_ADMIN');
        $account = $this->saveAccount(null, '0123456789', false);
        $alerts = $this->app->db->where('type', 'bank_account.review_needed')->get('notifications')->result();
        $this->assertCount(1, $alerts);
        $this->assertSame((int)$super->id, (int)$alerts[0]->user_id);
        $this->assertStringNotContainsString('0123456789', json_encode($alerts[0]));
        $review = $this->app->db->where('user_id', $this->user->id)->get('payout_bank_verifications')->row();
        $this->assertSame('REQUIRES_REVIEW', $review->status);
        $this->assertSame((int)$account->id, (int)$review->bank_account_id);
        $this->assertSame('ADA SELLER', $account->verified_name);
        $this->assertSame('6789', $account->account_last4);
        $this->assertSame('501', (string)$account->provider_bank_account_id);
        $this->assertStringNotContainsString('0123456789', json_encode($account));
        $raw = $this->app->db->get('payout_bank_accounts')->row();
        $this->assertNotSame('0123456789', $raw->account_number_encrypted);
        $this->assertSame('0123456789', $this->app->encryptionservice->open($raw->account_number_encrypted));
        $this->assertStringContainsString('/bank-accounts/naira/create', $this->http->calls[1]['url']);
        $this->assertStringNotContainsString('0123456789', json_encode($this->audits('payout.bank_account.verified')));
    }
    public function testOneRealAccountCannotCollectForTwoCustomers() {
        $this->saveAccount();
        $other = $this->app->register('other_seller', 'other@x.test');
        $before = count($this->http->calls);
        $res = $this->svc()->save_account($other, '66', '0123456789');
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('another customer', $res['error']);
        $this->assertCount($before, $this->http->calls);
    }
    public function testUnavailableBankAndMalformedNumbersAreRefused() {
        foreach (array('012345678', '01234567890', 'abcdefghij') as $bad) {
            $this->assertFalse($this->svc()->save_account($this->user, '66', $bad)['ok']);
        }
        $this->assertCount(0, $this->http->calls);
        $this->http->queue[] = $this->response(array('data' => array(array('id' => 152, 'name' => 'ZENITH', 'available' => false))));
        $this->assertFalse($this->svc()->save_account($this->user, '152', '0123456789')['ok']);
        $this->assertCount(1, $this->http->calls);
    }

    /* ---------------------------- settlement ---------------------------- */

    public function testBankSaleQueuesWholeNairaPayoutInsteadOfWalletCredit() {
        $this->saveAccount();
        $sale = $this->settledBankSale('90000.99');
        $this->assertSame('BANK_PAYOUT', $sale->status);
        $this->assertSame('0.00000000', $this->app->balance($this->user));
        $row = $this->app->Prestmit_payout_model->for_sale($sale->id);
        $this->assertSame('DUE', $row->status);
        $this->assertSame('CUSTOMER', $row->kind);
        $this->assertSame('85500.00000000', $row->amount);
        $this->assertSame('85500.00000000', $sale->credited_amount);
        $this->assertSame('GTBANK •••• 6789', $row->bank_label);
        list($debits, $credits) = $this->app->ledger_is_balanced(); $this->assertSame($debits, $credits);
        // Settling again never queues a second payout or credits the wallet.
        $this->assertTrue($this->app->giftcardsellservice->reconcile($sale->id)['duplicate']);
        $this->assertCount(1, $this->app->db->get('prestmit_payouts')->result());
    }
    public function testProviderResolutionAloneHoldsSettlementUntilAdminApproval() {
        $account = $this->saveAccount(null, '0123456789', false);
        $sale = $this->settledBankSale();
        $row = $this->app->Prestmit_payout_model->for_sale($sale->id);
        $this->assertSame('HELD', $row->status);
        $this->assertSame((int)$account->id, (int)$row->bank_account_id);
        $this->assertFalse($this->svc()->resolve_hold($row->id, $this->staff->id, array('bank_account_id' => $account->id))['ok']);
        $this->approveAccount($this->user, $account);
        $this->assertTrue($this->svc()->resolve_hold($row->id, $this->staff->id, array('bank_account_id' => $account->id))['ok']);
        $this->assertSame('DUE', $this->payout($row->id)->status);
        $this->assertSame('0.00000000', $this->app->balance($this->user));
    }
    public function testRevokedAccountIsHeldAndCannotRelease() {
        $account = $this->saveAccount();
        $svc = $this->app->bankverificationservice;
        $preview = $svc->review_preview($this->user->id, 'PROVIDER', $account->id);
        $this->assertTrue($svc->review($this->user->id, 'PROVIDER', $account->id, $preview['fingerprint'], 'REVOKE', 'Account requires review', null, $preview['history_id'])['ok']);
        $sale = $this->settledBankSale();
        $row = $this->app->Prestmit_payout_model->for_sale($sale->id);
        $this->assertSame('HELD', $row->status);
        $this->assertFalse($this->svc()->resolve_hold($row->id, $this->staff->id, array('bank_account_id' => $account->id))['ok']);
        $this->assertSame('0.00000000', $this->app->balance($this->user));
    }
    public function testChangedReviewedAccountIsHeldAtSettlement() {
        $account = $this->saveAccount();
        $this->app->db->where('id', $account->id)->update('payout_bank_accounts', array('verified_name' => 'CHANGED NAME'));
        $sale = $this->settledBankSale();
        $row = $this->app->Prestmit_payout_model->for_sale($sale->id);
        $this->assertSame('HELD', $row->status);
        $this->assertSame((int)$account->id, (int)$row->bank_account_id);
    }
    public function testQuoteIsAlwaysBankAndNeedsNoAccountOrFlag() {
        $this->app->config->set_item('prestmit_bank_payouts_enabled', false);
        $this->assertFalse($this->svc()->customer_enabled());
        $this->http->queue[] = $this->response(array('sellGiftcardPayoutMethods' => array(array('name' => 'NAIRA', 'available' => true)),
            'sellableGiftcards' => array(array('id' => 12, 'name' => 'Apple', 'form' => 'Ecode', 'rate' => 900, 'minimum' => 10))));
        // Legacy WALLET posts are ignored: selling never depends on the bank
        // flag, a saved account, or a wallet choice.
        $res = $this->app->giftcardsellservice->quote($this->user, array('giftcard_id' => '12', 'amount' => '100', 'payout_method' => 'WALLET'));
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertSame('BANK', $res['sale']->payout_method);
        $this->assertEmpty($res['sale']->payout_bank_account_id, 'nothing captured yet — settlement will hold');
        $this->http->queue[] = $this->response(array('sellGiftcardPayoutMethods' => array(array('name' => 'NAIRA', 'available' => true)),
            'sellableGiftcards' => array(array('id' => 12, 'name' => 'Apple', 'form' => 'Ecode', 'rate' => 900, 'minimum' => 10))));
        $res = $this->app->giftcardsellservice->quote($this->user, array('giftcard_id' => '12', 'amount' => '100', 'payout_method' => 'CRYPTO'));
        $this->assertTrue($res['ok']);
        $this->assertSame('BANK', $res['sale']->payout_method);
    }
    public function testBankSaleBelowMinimumIsHeldAndCannotBeAutoQueued() {
        $this->saveAccount();
        $sale = $this->settledBankSale('1000'); // net ₦950 after margin
        $this->assertSame('HELD', $sale->status);
        $this->assertSame('0.00000000', $this->app->balance($this->user), 'held money never becomes wallet credit');
        $row = $this->app->Prestmit_payout_model->for_sale($sale->id);
        $this->assertNotNull($row);
        $this->assertSame('HELD', $row->status);
        $this->assertSame('950.00000000', $row->amount);
        $this->assertNotNull($row->bank_account_id, 'the captured account stays recorded on the hold');
        // Held money is still owed to the customer: treasury cannot spend it.
        $this->assertSame('950.00000000', $this->app->Prestmit_payout_model->owed_total($this->provider->id));
        // It can never enter the automatic queue, and it cannot be sent:
        $this->assertFalse($this->svc()->resolve_hold($row->id, $this->staff->id, array())['ok']);
        $this->assertSame('HELD', $this->payout($row->id)->status);
        $this->assertFalse($this->svc()->send($row->id, $this->staff->id, '4321', '', '1')['ok']);
        // Staff record the actual bank transfer by hand — that ends it, and
        // the sale itself becomes PAID (never CREDITED).
        $this->assertTrue($this->svc()->mark_manual($row->id, $this->staff->id, 'NIP-LOW-950')['ok']);
        $this->assertSame('MANUAL_PAID', $this->payout($row->id)->status);
        $this->assertSame('PAID', $this->sale($row->giftcard_sale_id)->status);
        $this->assertSame('0.00000000', $this->app->balance($this->user));
    }
    public function testWalletSettlementNoLongerExists() {
        // Whatever legacy form data is posted, the sale settles as a bank
        // obligation (HELD here — no account was captured) and no wallet
        // path exists to fall back to.
        $sale = $this->settledBankSale('90000', 'WALLET');
        $this->assertSame('BANK', $sale->payout_method);
        $this->assertSame('HELD', $sale->status);
        $this->assertSame('0.00000000', $this->app->balance($this->user));
        $this->assertCount(1, $this->app->db->get('prestmit_payouts')->result());
        $this->assertCount(0, $this->app->db->where('type', 'GIFTCARD_SALE')->get('wallet_transactions')->result());
        $this->assertFalse(method_exists($this->svc(), 'credit_wallet'), 'the wallet-credit fallback is gone');
    }
    public function testSettlementNeverSubstitutesAReplacementAccount() {
        $this->saveAccount(); // captured at quote
        $this->http->queue[] = $this->response(array('sellGiftcardPayoutMethods' => array(array('name' => 'NAIRA', 'available' => true)),
            'sellableGiftcards' => array(array('id' => 12, 'name' => 'Apple US eCode', 'form' => 'Ecode', 'rate' => 900, 'minimum' => 10))));
        $q = $this->app->giftcardsellservice->quote($this->user, array('giftcard_id' => '12', 'amount' => '100'));
        $this->assertTrue($q['ok'], $q['error'] ?? '');
        $sale = $q['sale'];
        $captured_id = (int)$sale->payout_bank_account_id;
        $this->assertGreaterThan(0, $captured_id);
        // The customer replaces their account after quoting: the captured
        // row is retired by the new one.
        $replacement = $this->saveAccount($this->user, '5555555555');
        $this->assertNotSame($captured_id, (int)$replacement->id);
        $this->assertTrue($this->app->giftcardsellservice->submit($this->user, $sale->public_id, 'PRIVATE-CARD-CODE-123', '1')['ok']);
        $this->http->queue[] = $this->response(array('success' => true, 'trade' => array('reference' => 'SGC-123')));
        $this->assertTrue($this->app->giftcardsellservice->dispatch($sale->id, $this->staff->id)['ok']);
        $this->http->queue[] = $this->response(array('data' => array(array('reference' => 'SGC-123', 'status' => 'COMPLETED',
            'totalAmount' => '90000', 'giftcard' => array('id' => 12), 'payoutMethod' => 'NAIRA'))));
        $this->assertTrue($this->app->giftcardsellservice->reconcile($sale->id)['ok']);
        $row = $this->app->Prestmit_payout_model->for_sale($sale->id);
        // The captured (now retired) account stays bound; the replacement is
        // NEVER silently substituted, and nothing is wallet-paid.
        $this->assertSame('HELD', $row->status, 'unusable captured account → hold');
        $this->assertSame($captured_id, (int)$row->bank_account_id);
        $this->assertSame('0.00000000', $this->app->balance($this->user));
        $this->assertSame('HELD', $this->sale($sale->id)->status);
        // Releasing names the replacement explicitly — the audited decision.
        $this->assertTrue($this->svc()->resolve_hold($row->id, $this->staff->id,
            array('bank_account_id' => $replacement->id))['ok']);
        $row = $this->payout($row->id);
        $this->assertSame('DUE', $row->status);
        $this->assertSame((int)$replacement->id, (int)$row->bank_account_id);
        $this->assertSame('GTBANK •••• 5555', $row->bank_label);
        $this->assertSame('BANK_PAYOUT', $this->sale($sale->id)->status, 'the sale returns to the queue');
        $this->assertCount(1, $this->audits('prestmit.payout.hold_released'));
        $this->assertCount(1, $this->notes('giftcard.sale_bank_queued'), 'the seller is told it is queued');
        // Releasing again is refused — it is not HELD any more.
        $this->assertFalse($this->svc()->resolve_hold($row->id, $this->staff->id, array())['ok']);
        $this->assertSame('0.00000000', $this->app->balance($this->user));
    }

    /* ------------------------------ sending ----------------------------- */

    public function testMissingControlRowFailsClosedAndCannotBeEnabled() {
        $this->app->library('GiftcardPayoutControl');
        $control = $this->app->giftcardpayoutcontrol;
        $this->app->db->where('id', 1)->delete('giftcard_payout_control');
        $admin = $this->app->register('control_admin', 'control-admin@x.test', 'Str0ng!pass1', 'SUPER_ADMIN');
        $this->app->authservice = new PrestmitReviewTestAuth($admin);
        $this->assertFalse($control->enabled());
        $this->assertFalse($control->set_enabled(true)['ok']);
        $this->assertCount(0, $this->audits('giftcard.bank_payout_control.changed'));
    }

    public function testCustomerAvailabilityExplainsEnabledDashboardAndDisabledSelling() {
        $service = $this->svc();
        $state = $service->customer_availability();
        $this->assertTrue($state['enabled']);
        $this->assertTrue($state['checks']['dashboard']);
        $this->app->config->set_item('prestmit_sell_enabled', false);
        $this->app->config->set_item('prestmit_sell_provider_id', 0);
        $state = $service->customer_availability();
        $this->assertTrue($state['checks']['environment']);
        $this->assertTrue($state['checks']['dashboard']);
        $this->assertFalse($state['checks']['selling']);
        $this->assertFalse($state['checks']['provider_id']);
        $this->assertFalse($state['enabled']);
        $this->assertFalse($service->customer_enabled());
        $this->app->config->set_item('prestmit_sell_enabled', true);
        $this->app->config->set_item('prestmit_sell_provider_id', $this->provider->id);
        $this->assertTrue($service->customer_enabled());
        $this->app->db->where('id', 1)->update('giftcard_payout_control', array('enabled'=>0));
        $state = $service->customer_availability();
        $this->assertFalse($state['checks']['dashboard']);
        $this->assertFalse($state['enabled']);
        $this->app->db->where('id', 1)->update('giftcard_payout_control', array('enabled'=>1));
        $this->app->config->set_item('prestmit_bank_payouts_enabled', false);
        $state = $service->customer_availability();
        $this->assertFalse($state['checks']['environment']);
        $this->assertFalse($state['enabled']);
    }

    public function testMasterAndDashboardControlBothGateQueuedPayouts() {
        $row = $this->queuedPayout();
        $this->app->library('GiftcardPayoutControl');
        $control = $this->app->giftcardpayoutcontrol;
        $admin = $this->app->register('payout_admin', 'payout-admin@x.test', 'Str0ng!pass1', 'SUPER_ADMIN');
        $this->app->authservice = new PrestmitReviewTestAuth($admin);
        $this->assertTrue($control->set_enabled(false)['ok']);
        $before = count($this->http->calls);
        $this->assertFalse($this->svc()->send($row->id, $this->staff->id, '4321', '', '1')['ok']);
        $this->assertSame($before, count($this->http->calls));
        $this->app->config->set_item('prestmit_bank_payouts_enabled', false);
        $this->assertFalse($control->set_enabled(true)['ok']);
        $this->assertFalse($control->enabled());
        $this->app->config->set_item('prestmit_bank_payouts_enabled', true);
        $this->assertTrue($control->set_enabled(true)['ok']);
        $this->assertTrue($control->enabled());
        $this->assertCount(2, $this->audits('giftcard.bank_payout_control.changed'));
        $this->app->authservice = new PrestmitReviewTestAuth($this->staff);
        $this->assertFalse($control->set_enabled(false)['ok']);
        $this->assertTrue($control->enabled());
        $this->assertSame('DUE', $this->payout($row->id)->status);
        $this->assertSame($before, count($this->http->calls));
    }

    public function testRevokedReviewBlocksAlreadyQueuedPayoutBeforeProviderCall() {
        $row = $this->queuedPayout();
        $account = $this->app->Payout_bank_account_model->find($row->bank_account_id);
        $svc = $this->app->bankverificationservice;
        $preview = $svc->review_preview($this->user->id, 'PROVIDER', $account->id);
        $this->assertTrue($svc->review($this->user->id, 'PROVIDER', $account->id, $preview['fingerprint'],
            'REVOKE', 'Approval withdrawn', null, $preview['history_id'])['ok']);
        $before = count($this->http->calls);
        $res = $this->svc()->send($row->id, $this->staff->id, '4321', '', '1');
        $this->assertFalse($res['ok']);
        $this->assertSame($before, count($this->http->calls));
        $this->assertSame('DUE', $this->payout($row->id)->status);
        $this->assertSame(0, (int)$this->payout($row->id)->attempts);
    }

    public function testSendIsOneSignedMultipartPostWithTypedPinThatIsNeverPersisted() {
        $row = $this->queuedPayout();
        $before = count($this->http->calls);
        $res = $this->sendAccepted($row);
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertCount($before + 1, $this->http->calls);
        $call = end($this->http->calls);
        $this->assertSame('POST', $call['method']);
        $this->assertStringEndsWith('/wallet/fiat/create-withdrawal', $call['url']);
        $this->assertSame(0, $call['options']['max_retries']);
        foreach (array('bankAccountId' => '501', 'amount' => '85500', 'currentAccountPIN' => '4321',
            '2fa_code' => '000000', 'wallet' => 'NAIRA', 'uniqueIdentifier' => $row->public_id.'-1') as $field => $value) {
            $this->assertStringContainsString("name=\"{$field}\"\r\n\r\n{$value}\r\n", $call['data']);
        }
        $this->assertStringNotContainsString('9999', $call['data'], 'The stored provider PIN must never be used.');
        $after = $this->payout($row->id);
        $this->assertSame('PROCESSING', $after->status);
        $this->assertSame('7001', (string)$after->provider_payout_id);
        $everything = json_encode(array($this->app->db->get('prestmit_payouts')->result(), $this->app->db->get('audit_logs')->result()));
        $this->assertStringNotContainsString('4321', $everything);
        $this->assertCount(1, $this->audits('prestmit.payout.dispatched'));
    }
    public function testSendNeedsConfirmationValidPinAndDueStatus() {
        $row = $this->queuedPayout();
        $before = count($this->http->calls);
        $this->assertFalse($this->svc()->send($row->id, $this->staff->id, '4321', '', null)['ok']);
        foreach (array('', '12', 'abcd', '123456789') as $pin) $this->assertFalse($this->svc()->send($row->id, $this->staff->id, $pin, '', '1')['ok']);
        $this->assertFalse($this->svc()->send($row->id, $this->staff->id, '4321', '12345', '1')['ok']);
        $this->assertFalse($this->svc()->send($row->id, 0, '4321', '', '1')['ok']);
        $this->assertCount($before, $this->http->calls);
        $this->assertTrue($this->sendAccepted($row)['ok']);
        $count = count($this->http->calls);
        $this->assertFalse($this->svc()->send($row->id, $this->staff->id, '4321', '', '1')['ok'], 'A payout is never sent twice.');
        $this->assertCount($count, $this->http->calls);
    }
    public function testUncertainSendStaysSendingAndIsNeverResent() {
        $row = $this->queuedPayout();
        $this->http->queue[] = array('http_code' => 504, 'body' => null);
        $res = $this->svc()->send($row->id, $this->staff->id, '4321', '', '1');
        $this->assertTrue($res['ok']); $this->assertTrue($res['uncertain']);
        $this->assertSame('SENDING', $this->payout($row->id)->status);
        $count = count($this->http->calls);
        $this->assertFalse($this->svc()->send($row->id, $this->staff->id, '4321', '', '1')['ok']);
        $this->assertCount($count, $this->http->calls);
        // Not in history yet: unchanged. Cannot be released before 15 minutes.
        $this->http->queue[] = $this->response(array('data' => array()));
        $this->assertFalse($this->svc()->reconcile($row->id)['found']);
        $this->assertSame('SENDING', $this->payout($row->id)->status);
        $this->assertFalse($this->svc()->release($row->id, $this->staff->id, '1')['ok']);
        // Found by our uniqueIdentifier and completed with our amount: PAID.
        $this->http->queue[] = $this->response(array('data' => array(array('id' => 7002, 'amount' => '85500.00',
            'status' => 'COMPLETED', 'partnersApiIdentifier' => $row->public_id.'-1', 'bankAccount' => array('id' => 501)))));
        $this->assertSame('PAID', $this->svc()->reconcile($row->id)['status']);
        $this->assertSame('7002', (string)$this->payout($row->id)->provider_payout_id);
    }
    public function testReleaseAfterConsoleCheckRequeuesWithAFreshReference() {
        $row = $this->queuedPayout();
        $this->http->queue[] = array('http_code' => 0, 'body' => null);
        $this->svc()->send($row->id, $this->staff->id, '4321', '', '1');
        $this->app->db->where('id', $row->id)->update('prestmit_payouts', array('sent_at' => gmdate('Y-m-d H:i:s', time() - 3600)));
        $this->assertFalse($this->svc()->release($row->id, $this->staff->id, null)['ok']);
        $this->assertTrue($this->svc()->release($row->id, $this->staff->id, '1')['ok']);
        $this->assertSame('DUE', $this->payout($row->id)->status);
        $this->http->queue[] = $this->response(array('success' => true, 'data' => array('id' => 7003, 'amount' => '85500.00', 'status' => 'PENDING')));
        $this->assertTrue($this->svc()->send($row->id, $this->staff->id, '4321', '', '1')['ok']);
        $this->assertStringContainsString("\r\n\r\n".$row->public_id."-2\r\n", end($this->http->calls)['data']);
    }
    public function testDefinitiveRefusalReturnsCustomerPayoutToDue() {
        $row = $this->queuedPayout();
        $this->http->queue[] = $this->response(array('success' => false, 'details' => 'Invalid withdrawal two factor code provided. PIN 4321'), 400);
        $res = $this->svc()->send($row->id, $this->staff->id, '4321', '123456', '1');
        $this->assertFalse($res['ok']);
        $this->assertStringNotContainsString('4321', $res['error']);
        $this->assertSame('DUE', $this->payout($row->id)->status);
    }
    public function testReconcileMarksPaidOnlyForMatchingAmountAndReturnsRejected() {
        $row = $this->queuedPayout(); $this->sendAccepted($row);
        $this->history(7001, 'COMPLETED', '85000.00');
        $this->assertSame('PROCESSING', $this->svc()->reconcile($row->id)['status']);
        $this->assertStringContainsString('different amount', $this->payout($row->id)->last_error);
        $this->history(7001, 'PENDING_CONFIRM');
        $this->assertSame('PROCESSING', $this->svc()->reconcile($row->id)['status']);
        $this->history(7001, 'REJECTED');
        $this->assertSame('RETURNED', $this->svc()->reconcile($row->id)['status']);
        $this->assertTrue($this->svc()->requeue($row->id, $this->staff->id)['ok']);
        $this->assertSame('DUE', $this->payout($row->id)->status);
    }
    public function testDifferentBankAccountInHistoryIsNeverMarkedPaid() {
        $row = $this->queuedPayout(); $this->sendAccepted($row);
        $this->history(7001, 'COMPLETED', '85500.00', 999);
        $this->assertFalse($this->svc()->reconcile($row->id)['ok']);
        $this->assertSame('PROCESSING', $this->payout($row->id)->status);
    }
    public function testCronReconcilesOnlyWithGetRequests() {
        $row = $this->queuedPayout(); $this->sendAccepted($row);
        $count = count($this->http->calls);
        $this->history(7001, 'COMPLETED');
        $run = $this->svc()->reconcile_open(10);
        $this->assertSame(1, $run['processed']); $this->assertSame(0, $run['failed']);
        $this->assertSame('PAID', $this->payout($row->id)->status);
        foreach (array_slice($this->http->calls, $count) as $call) $this->assertSame('GET', $call['method']);
    }

    /* ---------------------------- resolutions --------------------------- */

    public function testHoldReleaseQueuesTheExplicitAccountExactlyOnce() {
        // No account was captured at quote → the settled trade is HELD.
        $sale = $this->settledBankSale();
        $row = $this->app->Prestmit_payout_model->for_sale($sale->id);
        $this->assertSame('HELD', $row->status);
        $this->assertNull($row->bank_account_id);
        // Releasing with no named account never guesses a destination.
        $this->assertFalse($this->svc()->resolve_hold($row->id, $this->staff->id, array())['ok']);
        $this->assertSame('HELD', $this->payout($row->id)->status);
        // Another customer's account can never be chosen for this hold.
        $other = $this->app->register('other_holder', 'other-holder@x.test');
        $foreign = $this->saveAccount($other, '0999999999');
        $this->assertFalse($this->svc()->resolve_hold($row->id, $this->staff->id,
            array('bank_account_id' => $foreign->id))['ok']);
        $this->assertSame('HELD', $this->payout($row->id)->status);
        // The customer saved an account meanwhile; staff release to it explicitly.
        $account = $this->saveAccount();
        $this->assertTrue($this->svc()->resolve_hold($row->id, $this->staff->id,
            array('bank_account_id' => $account->id))['ok']);
        $row = $this->payout($row->id);
        $this->assertSame('DUE', $row->status);
        $this->assertSame((int)$account->id, (int)$row->bank_account_id);
        $this->assertSame('GTBANK •••• 6789', $row->bank_label);
        $this->assertNull($row->last_error);
        $this->assertSame('BANK_PAYOUT', $this->sale($sale->id)->status);
        list($debits, $credits) = $this->app->ledger_is_balanced(); $this->assertSame($debits, $credits);
        $this->assertSame('0.00000000', $this->app->balance($this->user), 'a hold release moves no wallet money');
        // Releasing the same payout again is refused (compare-and-set).
        $this->assertFalse($this->svc()->resolve_hold($row->id, $this->staff->id,
            array('bank_account_id' => $account->id))['ok']);
    }
    public function testHeldPayoutIsNeverSendable() {
        $sale = $this->settledBankSale(); // no account → HELD
        $row = $this->app->Prestmit_payout_model->for_sale($sale->id);
        $this->assertSame('HELD', $row->status);
        $before = count($this->http->calls);
        $this->assertFalse($this->svc()->send($row->id, $this->staff->id, '4321', '', '1')['ok']);
        $this->assertSame('HELD', $this->payout($row->id)->status);
        $this->assertNull($this->payout($row->id)->provider_payout_id);
        $this->assertCount($before, $this->http->calls, 'no provider request was made');
        $this->assertSame('0.00000000', $this->app->balance($this->user));
    }
    public function testManualPaymentNeedsReferenceAndIsTerminal() {
        $row = $this->queuedPayout();
        $this->assertFalse($this->svc()->mark_manual($row->id, $this->staff->id, '')['ok']);
        $this->assertTrue($this->svc()->mark_manual($row->id, $this->staff->id, 'NIP-000123')['ok']);
        $this->assertSame('MANUAL_PAID', $this->payout($row->id)->status);
        // The money left the business: the sale itself ends as PAID.
        $this->assertSame('PAID', $this->sale($row->giftcard_sale_id)->status);
        $this->assertFalse($this->svc()->mark_manual($row->id, $this->staff->id, 'NIP-000124')['ok']);
        $this->assertCount(1, $this->audits('giftcard.sale.paid'));
    }

    /* --------------------------- notifications -------------------------- */

    private function notes($type = null) {
        $q = $this->app->db->where('user_id', $this->user->id);
        if ($type) $q->where('type', $type);
        return $q->get('notifications')->result();
    }
    public function testSellerIsToldWhenASaleIsHeld() {
        $sale = $this->settledBankSale('90000', 'WALLET'); // legacy input, no account → HELD
        $notes = $this->notes('giftcard.sale_held');
        $this->assertCount(1, $notes);
        $this->assertStringContainsString($sale->public_id, $notes[0]->body);
        $this->assertStringContainsString('85,500.00', $notes[0]->body);
        $this->assertStringContainsString('dashboard/giftcards/sell', $notes[0]->data);
        // There is no wallet message — a held payout is never wallet money.
        $this->assertCount(0, $this->notes('giftcard.sale_credited'));
        // Reconciling a settled sale again must not repeat the message.
        $this->assertTrue($this->app->giftcardsellservice->reconcile($sale->id)['ok']);
        $this->assertCount(1, $this->notes('giftcard.sale_held'));
        // And the matching email is queued (MailService falls back to the
        // shipped wording on installs seeded before the template existed).
        $mail = array_values(array_filter($this->app->sent_mail, function ($m) {
            return ($m['template'] ?? '') === 'giftcard.sale_held';
        }));
        $this->assertCount(1, $mail);
        $this->assertSame('payout-seller@x.test', $mail[0]['to']);
        $this->assertStringContainsString('85,500.00', $mail[0]['vars']['amount']);
        $this->assertStringContainsString('dashboard/giftcards/sell', $mail[0]['vars']['sales_url']);
        $this->assertNotEmpty($mail[0]['vars']['reason']);
    }
    public function testSellerIsToldWhenABankSaleIsApprovedThenSent() {
        $row = $this->queuedPayout();
        $queued = $this->notes('giftcard.sale_bank_queued');
        $this->assertCount(1, $queued);
        $this->assertStringContainsString('•••• 6789', $queued[0]->body);
        $this->assertStringNotContainsString('0123456789', $queued[0]->body, 'never the full account number');
        $this->assertCount(0, $this->notes('giftcard.payout_paid'), 'not "sent" before the money moves');

        $this->sendAccepted($row);
        $this->history(7001, 'COMPLETED');
        $this->assertSame('PAID', $this->svc()->reconcile($row->id)['status']);
        // A confirmed transfer ends the SALE as PAID too — never a wallet credit.
        $this->assertSame('PAID', $this->sale($row->giftcard_sale_id)->status);
        $this->assertSame('0.00000000', $this->app->balance($this->user));
        $paid = $this->notes('giftcard.payout_paid');
        $this->assertCount(1, $paid);
        $this->assertStringContainsString('85,500.00', $paid[0]->body);
        $this->svc()->reconcile($row->id);
        $this->assertCount(1, $this->notes('giftcard.payout_paid'));
        $this->assertCount(1, $this->audits('giftcard.sale.paid'));
    }
    public function testSellerIsToldAboutAReturnedTransfer() {
        $row = $this->queuedPayout(); $this->sendAccepted($row);
        $this->history(7001, 'REJECTED');
        $this->assertSame('RETURNED', $this->svc()->reconcile($row->id)['status']);
        $this->assertCount(1, $this->notes('giftcard.payout_returned'));
        // Staff can queue it again — still never as wallet credit.
        $this->assertTrue($this->svc()->requeue($row->id, $this->staff->id)['ok']);
        $this->assertSame('DUE', $this->payout($row->id)->status);
        $this->assertSame('0.00000000', $this->app->balance($this->user));
        $this->assertCount(0, $this->app->db->where('type', 'GIFTCARD_SALE')->get('wallet_transactions')->result());
    }
    public function testManualPaymentAndDeclinedSalesNotifyTheSeller() {
        $row = $this->queuedPayout();
        $this->assertTrue($this->svc()->mark_manual($row->id, $this->staff->id, 'NIP-000123')['ok']);
        $this->assertCount(1, $this->notes('giftcard.payout_paid'));
        $this->assertSame('PAID', $this->sale($row->giftcard_sale_id)->status);

        $this->http->queue[] = $this->response(array('sellGiftcardPayoutMethods' => array(array('name' => 'NAIRA', 'available' => true)),
            'sellableGiftcards' => array(array('id' => 12, 'name' => 'Apple US eCode', 'form' => 'Ecode', 'rate' => 900, 'minimum' => 10))));
        $q = $this->app->giftcardsellservice->quote($this->user, array('giftcard_id' => '12', 'amount' => '50'));
        $this->assertTrue($this->app->giftcardsellservice->submit($this->user, $q['sale']->public_id, 'USED-CODE-999', '1')['ok']);
        $this->assertTrue($this->app->giftcardsellservice->reject($q['sale']->id, $this->staff->id)['ok']);
        $rejected = $this->notes('giftcard.sale_rejected');
        $this->assertCount(1, $rejected);
        $this->assertStringContainsString($q['sale']->public_id, $rejected[0]->body);
    }
    public function testNewSaleEmailsWorkOnInstallsSeededBeforeTheyExisted() {
        require_once dirname(__DIR__, 2).'/application/libraries/MailService.php';
        $builtin = MailService::builtin_templates();
        require_once dirname(__DIR__, 2).'/application/libraries/NotificationService.php';
        foreach (NotificationService::EVENTS as $type => $meta) {
            if (strpos($type, 'giftcard.') !== 0) continue;
            $this->assertArrayHasKey($meta[1], $builtin, $type.' needs shipped wording');
        }
        $src = file_get_contents(dirname(__DIR__, 2).'/application/libraries/MailService.php');
        $this->assertStringContainsString('self::builtin_templates()', $src);
    }

    /* ---------------------- referral (earnings) payouts ------------------ */

    private function earningsReady($amount = '5000') {
        $this->app->model(array('Setting_model', 'Earning_model', 'Payout_request_model'));
        $this->app->Setting_model->set('earnings_payouts_enabled', '1', 'referrals');
        $this->app->Setting_model->set('earnings_min_payout', '1000', 'referrals');
        $this->app->db->insert('earnings', array('public_id' => marvy_public_id(), 'user_id' => $this->user->id,
            'source' => 'REFERRAL', 'amount' => $amount, 'currency' => 'NGN', 'status' => 'AVAILABLE',
            'idempotency_key' => 'test-earning-'.$amount, 'available_at' => gmdate('Y-m-d H:i:s', time() - 60)));
        $this->app->library('PayoutService');
        return $this->app->payoutservice;
    }
    public function testReferralBankPayoutNeedsTheBankVerifiedAccountWhenVerificationIsAvailable() {
        $payouts = $this->earningsReady();
        $res = $payouts->request($this->user, array('amount' => '2000', 'method' => 'BANK_TRANSFER',
            'destination' => 'Someone Else Bank 9999999999', 'destination_name' => 'NOT ME'));
        $this->assertFalse($res['ok']);
        $this->assertSame('NO_VERIFIED_ACCOUNT', $res['code']);
        $this->assertCount(0, $this->app->db->get('payout_requests')->result());

        $this->saveAccount();
        $res = $payouts->request($this->user, array('amount' => '2000', 'method' => 'BANK_TRANSFER',
            'destination' => 'Someone Else Bank 9999999999', 'destination_name' => 'NOT ME'));
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $row = $this->app->db->get('payout_requests')->row();
        $this->assertSame('GTBANK 0123456789', $row->destination, 'typed details are ignored: the verified account is paid');
        $this->assertStringContainsString('ADA SELLER', $row->destination_name);
        $this->assertStringContainsString('verified', $row->destination_name);
    }
    public function testWithoutVerificationTypedDetailsMustBeAValidNubanAndName() {
        $this->app->config->set_item('prestmit_bank_payouts_enabled', false);
        $payouts = $this->earningsReady();
        $bad = array(
            array('bank_name' => 'GTBank', 'account_number' => '01234', 'account_name' => 'Ada Seller'),
            array('bank_name' => 'GTBank', 'account_number' => '0123456789', 'account_name' => ''),
            array('bank_name' => '', 'account_number' => '0123456789', 'account_name' => 'Ada Seller'),
            array('destination' => 'my bank pls', 'destination_name' => 'Ada'),
            array(),
        );
        foreach ($bad as $input) {
            $res = $payouts->request($this->user, array('amount' => '2000', 'method' => 'BANK_TRANSFER') + $input);
            $this->assertFalse($res['ok'], json_encode($input));
        }
        $this->assertCount(0, $this->app->db->get('payout_requests')->result());

        // The JSON API still sends one "destination" string: it is split and checked.
        $res = $payouts->request($this->user, array('amount' => '2000', 'method' => 'BANK_TRANSFER',
            'destination' => 'Test Bank 0123456789', 'destination_name' => 'Test Referrer'));
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $row = $this->app->db->get('payout_requests')->row();
        $this->assertSame('Test Bank 0123456789', $row->destination);
        $this->assertStringContainsString('not verified', $row->destination_name);
    }
    public function testWalletConversionOfEarningsNeedsNoBankAccount() {
        $payouts = $this->earningsReady();
        $res = $payouts->request($this->user, array('amount' => '1500', 'method' => 'WALLET_CREDIT'));
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertSame('1500.00000000', $this->app->balance($this->user));
    }

    /* ------------------------------ treasury ---------------------------- */

    private function treasuryQueue($balance = '100000.00') {
        $this->http->queue[] = $this->response(array('data' => array(array('id' => 8, 'bank' => 'Biz Bank',
            'accountNumber' => '1112223334', 'accountName' => 'MARVY LTD', 'status' => 'ACTIVE')), 'meta' => array('last_page' => 1)));
        $this->http->queue[] = $this->response(array('nairaBalance' => $balance));
    }
    private function treasury($amount, $extra = array()) {
        return $this->svc()->create_treasury($this->provider->public_id, $this->staff->id, array_merge(array(
            'bank_account_id' => '8', 'amount' => $amount, 'pin' => '4321', 'two_fa' => '654321', 'confirm' => '1'), $extra));
    }
    public function testTreasuryTransferSendsToARegisteredAccountWithoutTouchingLocalMoney() {
        $before = json_encode(array($this->app->db->get('wallets')->result(), $this->app->db->get('ledger_entries')->result()));
        $this->treasuryQueue();
        $this->http->queue[] = $this->response(array('success' => true, 'data' => array('id' => 9001, 'amount' => '20000.00', 'status' => 'PENDING')));
        $res = $this->treasury('20000');
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $row = $this->app->db->where('kind', 'TREASURY')->get('prestmit_payouts')->row();
        $this->assertSame('PROCESSING', $row->status);
        $this->assertSame('Biz Bank •••• 3334', $row->bank_label);
        $call = end($this->http->calls);
        $this->assertStringContainsString("name=\"2fa_code\"\r\n\r\n654321\r\n", $call['data']);
        $this->assertStringContainsString("name=\"amount\"\r\n\r\n20000\r\n", $call['data']);
        $this->assertSame($before, json_encode(array($this->app->db->get('wallets')->result(), $this->app->db->get('ledger_entries')->result())));
        $this->assertStringNotContainsString('1112223334', json_encode($this->app->db->get('prestmit_payouts')->result()));
        $this->assertStringNotContainsString('MARVY LTD', json_encode($this->app->db->get('prestmit_payouts')->result()));
    }
    public function testTreasuryCannotSpendMoneyOwedToCustomers() {
        $this->queuedPayout(); // ₦85,500 owed
        $this->treasuryQueue('100000.00');
        $count = count($this->http->calls);
        $res = $this->treasury('20000');
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('still owed to customers', $res['error']);
        $this->assertCount($count + 2, $this->http->calls, 'Only the GET checks ran.');
        $this->assertCount(0, $this->app->db->where('kind', 'TREASURY')->get('prestmit_payouts')->result());
    }
    public function testTreasuryValidatesBeforeAnyRequestAndIsOffByDefault() {
        foreach (array(array('amount' => '999'), array('amount' => '1000.50'), array('amount' => '-5000'),
            array('confirm' => null), array('pin' => ''), array('bank_account_id' => 'x')) as $bad) {
            $amount = $bad['amount'] ?? '5000'; unset($bad['amount']);
            $this->assertFalse($this->treasury($amount, $bad)['ok']);
        }
        $this->assertCount(0, $this->http->calls);
        $this->app->config->set_item('prestmit_treasury_payouts_enabled', false);
        $this->assertFalse($this->treasury('5000')['ok']);
        $this->assertCount(0, $this->http->calls);
    }
    public function testTreasuryRejectsUnknownOrInactiveDestination() {
        $this->http->queue[] = $this->response(array('data' => array(array('id' => 8, 'bank' => 'Biz', 'accountNumber' => '1112223334', 'status' => 'INACTIVE'))));
        $this->assertFalse($this->treasury('5000')['ok']);
        $this->http->queue[] = $this->response(array('data' => array()));
        $this->assertFalse($this->treasury('5000', array('bank_account_id' => '77'))['ok']);
        $this->assertCount(0, $this->app->db->get('prestmit_payouts')->result());
    }
    public function testTreasuryRefusalIsFailedNotRetried() {
        $this->treasuryQueue();
        $this->http->queue[] = $this->response(array('success' => false, 'details' => 'Insufficient balance'), 400);
        $this->assertFalse($this->treasury('5000')['ok']);
        $this->assertSame('FAILED', $this->app->db->where('kind', 'TREASURY')->get('prestmit_payouts')->row()->status);
    }
    public function testFailedAuditMeansNothingIsSent() {
        $row = $this->queuedPayout();
        $this->app->Audit_log_model = new PrestmitPayoutAuditFailure();
        $count = count($this->http->calls);
        $this->assertFalse($this->svc()->send($row->id, $this->staff->id, '4321', '', '1')['ok']);
        $this->assertCount($count, $this->http->calls);
        $this->assertSame('DUE', $this->payout($row->id)->status);
    }

    /* ------------------- code uploaded before migration 047 ------------------- */

    /**
     * Live regression: the code was deployed before the database was upgraded.
     * With db_debug off, selecting the missing payout columns returned FALSE and
     * the sell page died with a blank HTTP 500 — and the settlement cron would
     * have died on the missing prestmit_payouts table. Everything must fall back
     * to the pre-047 wallet-only behaviour instead.
     */
    public function testSellFlowAndCronStillWorkBeforeMigration047() {
        $app = new IntegrationHarness(array('prestmit_sell_enabled' => true, 'prestmit_sell_margin_percent' => '5',
            'prestmit_bank_payouts_enabled' => true, 'prestmit_treasury_payouts_enabled' => true));
        unset($app->db->schema['prestmit_payouts'], $app->db->schema['payout_bank_accounts'],
            $app->db->schema['giftcard_sales']['columns']['payout_method'],
            $app->db->schema['giftcard_sales']['columns']['payout_bank_account_id']);
        $app->seed_minimal();
        $user = $app->register('pre047_seller', 'pre047@x.test');
        $app->library('EncryptionService');
        $app->model('Provider_model');
        $provider = $app->Provider_model->create(array('public_id' => marvy_public_id(),
            'name' => 'Prestmit sandbox', 'api_type' => 'PRESTMIT', 'status' => 'ACTIVE', 'currency' => 'NGN',
            'api_url' => PrestmitAdapter::SANDBOX_URL, 'created_at' => gmdate('Y-m-d H:i:s'),
            'api_key_encrypted' => $app->encryptionservice->encrypt(json_encode(array('api_key' => 'k', 'api_secret' => 's')))));
        $app->config->set_item('prestmit_sell_provider_id', $provider->id);
        $http = new PrestmitPayoutHttp();
        $app->securehttpclient = $http;
        $app->library(array('GiftcardSellService', 'PrestmitPayoutService'));
        $app->model('Prestmit_payout_model');

        $svc = $app->prestmitpayoutservice;
        $this->assertFalse($svc->schema_ready());
        $this->assertFalse($svc->customer_enabled(), 'bank payouts stay off until the tables exist');
        $this->assertFalse($svc->treasury_enabled());
        $this->assertNull($svc->active_account($user->id));
        $this->assertSame(array('processed' => 0, 'failed' => 0), $svc->reconcile_open(10));
        $this->assertSame(0, $svc->customer_listing()['total']);

        // The wallet-credit quote still saves (insert would throw on a missing column).
        $catalogue = array('sellGiftcardPayoutMethods' => array(array('name' => 'NAIRA', 'available' => true)),
            'sellableGiftcards' => array(array('id' => 12, 'name' => 'Apple', 'form' => 'Ecode', 'rate' => 900, 'minimum' => 10)));
        $http->queue[] = $this->response($catalogue);
        $quote = $app->giftcardsellservice->quote($user, array('giftcard_id' => '12', 'amount' => '100'));
        $this->assertTrue($quote['ok'], $quote['error'] ?? '');
        // A bank quote also saves pre-047: there are no account/flag gates to
        // fail on — the payout columns are simply skipped, and settlement
        // (not the quote) refuses until migration 047 runs.
        $http->queue[] = $this->response($catalogue);
        $bank = $app->giftcardsellservice->quote($user, array('giftcard_id' => '12', 'amount' => '100', 'payout_method' => 'BANK'));
        $this->assertTrue($bank['ok'], $bank['error'] ?? '');
        $this->assertFalse(property_exists($bank['sale'], 'payout_method'));

        // The sell page's queries: listing and payout lookups return, not crash.
        $sales = $app->Giftcard_sale_model->listing($user->id, 1);
        $this->assertCount(2, $sales, 'the plain quote and the legacy BANK-input quote both saved');
        $this->assertFalse(property_exists($sales[0], 'payout_method'));
        $this->assertSame(array(), $app->Prestmit_payout_model->for_sales(array($sales[0]->id)));
    }
}
class PrestmitPayoutHttp {
    public $queue = array(); public $calls = array();
    public function request($method, $url, $data, $headers, $options) {
        $this->calls[] = compact('method', 'url', 'data', 'headers', 'options');
        if (!$this->queue) throw new RuntimeException('Unexpected payout request: '.$method.' '.$url);
        return array_shift($this->queue);
    }
}
class PrestmitPayoutAuditFailure { public function record(...$args) { return false; } }

class PrestmitReviewTestAuth {
    private $actor;
    public function __construct($actor) { $this->actor = $actor; }
    public function user() { return $this->actor; }
    public function can($permission) { return $permission === 'users.verify_bank'; }
}
