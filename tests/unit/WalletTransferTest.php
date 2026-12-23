<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/_support/ShellSource.php';
require_once dirname(__DIR__).'/_support/FakeDb.php';
require_once dirname(__DIR__).'/_support/IntegrationHarness.php';

/**
 * Customer-to-customer wallet transfers (directive §14) against the real
 * LedgerService/TransactionEngine/models on the migration-derived schema.
 *
 * The assertions that matter are the money ones: both legs move or neither
 * does, a retry cannot move money twice, a failed transfer moves nothing,
 * and the recipient's name — not their contact details — is all the lookup
 * ever returns.
 */
class WalletTransferTest extends TestCase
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

    /** A world with two customers, the sender funded. */
    private function world($alice_balance = '10000')
    {
        $app = new IntegrationHarness();
        $app->seed_minimal();
        $alice = $app->register('alice', 'alice@x.test');
        $bob = $app->register('bob', 'bob@x.test');
        if (bccomp((string)$alice_balance, '0', 8) > 0) {
            $app->credit($alice, $alice_balance);
        }
        $app->library('WalletTransferService');
        $app->model(array('Service_transaction_model', 'Wallet_model', 'User_model'));
        return array($app, $alice, $bob);
    }

    private function transfer_rows($app)
    {
        return array_values(array_filter($app->rows('wallet_transactions'), function ($r) {
            return in_array($r['type'] ?? '', array('WALLET_TRANSFER_OUT', 'WALLET_TRANSFER_IN'), true);
        }));
    }

    public function testTransferMovesMoneyAtomicallyAndRecordsEverything()
    {
        list($app, $alice, $bob) = $this->world();

        $res = $app->wallettransferservice->transfer($alice, array(
            'recipient' => 'bob', 'amount' => '2500', 'narration' => 'Thanks',
            'idempotency_key' => 'wt-test-1',
        ));

        $this->assertTrue($res['ok']);
        $this->assertSame('7500.00000000', $app->balance($alice));
        $this->assertSame('2500.00000000', $app->balance($bob));

        $tx = $res['transaction'];
        $this->assertSame('WALLET', $tx->service_domain);
        $this->assertSame('TRANSFER', $tx->service_type);
        $this->assertSame('SUCCESSFUL', $tx->status);
        $this->assertSame('2500.00000000', (string)$tx->amount);
        $this->assertNotEmpty($tx->wallet_transaction_id);

        $legs = $this->transfer_rows($app);
        $this->assertCount(2, $legs);
        $types = array_map(function ($r) { return $r['type']; }, $legs);
        sort($types);
        $this->assertSame(array('WALLET_TRANSFER_IN', 'WALLET_TRANSFER_OUT'), $types);
        foreach ($legs as $leg) {
            $this->assertSame('2500.00000000', (string)$leg['amount']);
            $this->assertSame('ServiceTransaction', $leg['reference_type']);
            $this->assertSame((string)$tx->id, (string)$leg['reference_id']);
        }

        list($debits, $credits) = $app->ledger_is_balanced();
        $this->assertSame(0, bccomp($debits, $credits, 8), 'ledger must balance');

        // The recipient was told, in-app, who sent it.
        $notes = array_values(array_filter($app->rows('notifications'), function ($n) use ($bob) {
            return (int)($n['user_id'] ?? 0) === (int)$bob->id
                && (($n['type'] ?? '') === 'wallet.transfer_received');
        }));
        $this->assertCount(1, $notes, 'recipient should get an in-app notification');
    }

    public function testDuplicateKeyDoesNotMoveMoneyTwice()
    {
        list($app, $alice, $bob) = $this->world();
        $input = array('recipient' => 'bob', 'amount' => '1000', 'idempotency_key' => 'wt-test-dup');

        $first = $app->wallettransferservice->transfer($alice, $input);
        $this->assertTrue($first['ok']);

        $second = $app->wallettransferservice->transfer($alice, $input);
        $this->assertTrue($second['ok']);
        $this->assertTrue($second['duplicate']);
        $this->assertSame($first['transaction']->public_id, $second['transaction']->public_id);

        $this->assertSame('9000.00000000', $app->balance($alice));
        $this->assertSame('1000.00000000', $app->balance($bob));
        $this->assertCount(2, $this->transfer_rows($app));
    }

    public function testInsufficientBalanceMovesNothing()
    {
        list($app, $alice, $bob) = $this->world('100');

        $res = $app->wallettransferservice->transfer($alice, array(
            'recipient' => 'bob', 'amount' => '500', 'idempotency_key' => 'wt-test-poor',
        ));

        $this->assertFalse($res['ok']);
        $this->assertSame('INSUFFICIENT_BALANCE', $res['code']);
        $this->assertSame('100.00000000', $app->balance($alice));
        $this->assertSame('0.00000000', $app->balance($bob));
        $this->assertCount(0, $this->transfer_rows($app));

        $txs = $app->Service_transaction_model->history_for_user($alice->id, array('domain' => 'WALLET'));
        $this->assertCount(1, $txs);
        $this->assertSame('FAILED', $txs[0]->status);
    }

    public function testSelfUnknownAndInactiveRecipientsAreRejectedBeforeMoneyMoves()
    {
        list($app, $alice, $bob) = $this->world();

        $self = $app->wallettransferservice->transfer($alice, array('recipient' => 'alice', 'amount' => '10'));
        $this->assertFalse($self['ok']);
        $this->assertSame('SELF_TRANSFER', $self['code']);

        $ghost = $app->wallettransferservice->transfer($alice, array('recipient' => 'ghost_user', 'amount' => '10'));
        $this->assertFalse($ghost['ok']);
        $this->assertSame('NOT_FOUND', $ghost['code']);

        $app->db->where('id', $bob->id)->update('users', array('status' => 'SUSPENDED'));
        $inactive = $app->wallettransferservice->transfer($alice, array('recipient' => 'bob', 'amount' => '10'));
        $this->assertFalse($inactive['ok']);
        $this->assertSame('RECIPIENT_INACTIVE', $inactive['code']);

        $this->assertSame('10000.00000000', $app->balance($alice));
        $this->assertCount(0, $this->transfer_rows($app));
    }

    public function testBadAmountsAndLongNarrationAreRejected()
    {
        list($app, $alice, $bob) = $this->world();
        foreach (array('0', '-5', 'abc', '', '1.123456789') as $bad) {
            $res = $app->wallettransferservice->transfer($alice, array('recipient' => 'bob', 'amount' => $bad));
            $this->assertFalse($res['ok'], 'amount '.$bad.' must be rejected');
            $this->assertSame('BAD_AMOUNT', $res['code']);
        }
        $res = $app->wallettransferservice->transfer($alice, array(
            'recipient' => 'bob', 'amount' => '10', 'narration' => str_repeat('x', 129),
        ));
        $this->assertFalse($res['ok']);
        $this->assertSame('BAD_NARRATION', $res['code']);
        $this->assertCount(0, $this->transfer_rows($app));
    }

    public function testRecipientResolvesByUsernameEmailAndPhoneWithoutLeakingContactDetails()
    {
        list($app, $alice, $bob) = $this->world();
        $app->db->where('id', $bob->id)->update('users', array(
            'phone' => '08031234567', 'first_name' => 'Bob', 'last_name' => 'Bello',
        ));

        foreach (array('bob', 'bob@x.test', '08031234567', '+234 803 123 4567') as $identifier) {
            $res = $app->wallettransferservice->find_recipient($identifier, $alice->id);
            $this->assertTrue($res['ok'], $identifier.' should resolve');
            $this->assertSame('bob', $res['username']);
            $this->assertSame('Bob Bello', $res['name']);
            $this->assertArrayNotHasKey('email', $res);
            $this->assertArrayNotHasKey('phone', $res);
        }

        // A transfer addressed by phone number lands in the same wallet.
        $res = $app->wallettransferservice->transfer($alice, array(
            'recipient' => '08031234567', 'amount' => '700', 'idempotency_key' => 'wt-test-phone',
        ));
        $this->assertTrue($res['ok']);
        $this->assertSame('700.00000000', $app->balance($bob));

        $self = $app->wallettransferservice->find_recipient('alice', $alice->id);
        $this->assertFalse($self['ok']);
        $this->assertSame('SELF_TRANSFER', $self['code']);
    }

    public function testForeignRecipientWalletIsCreditedAtThePinnedRate()
    {
        list($app, $alice, $bob) = $this->world();
        $now = gmdate('Y-m-d H:i:s');
        // 1 USD per 1000 NGN, so the arithmetic is exact.
        $app->db->insert('currencies', array(
            'code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$',
            'exchange_rate' => '0.00100000', 'is_base' => 0, 'is_active' => 1,
            'updated_at' => $now,
        ));
        $chosen = $app->Wallet_model->choose_currency($bob->id, 'USD', $alice->id);
        $this->assertTrue($chosen['ok']);

        $res = $app->wallettransferservice->transfer($alice, array(
            'recipient' => 'bob', 'amount' => '2000', 'idempotency_key' => 'wt-test-fx',
        ));

        $this->assertTrue($res['ok']);
        $this->assertSame('8000.00000000', $app->balance($alice));
        $this->assertSame('2.00000000', $app->balance($bob));

        $in = null;
        foreach ($this->transfer_rows($app) as $leg) {
            if ($leg['type'] === 'WALLET_TRANSFER_IN') $in = $leg;
        }
        $this->assertNotNull($in);
        $this->assertSame('USD', $in['currency']);
        $this->assertSame('2.00000000', (string)$in['amount']);
        $this->assertSame('0.00100000', (string)$in['fx_rate']);
        $this->assertSame('2000.00000000', (string)$in['base_amount']);

        list($debits, $credits) = $app->ledger_is_balanced();
        $this->assertSame(0, bccomp($debits, $credits, 8), 'converted transfer legs must balance');
    }

    public function testTransferAppearsInCustomerAndAdminHistory()
    {
        list($app, $alice, $bob) = $this->world();
        $app->wallettransferservice->transfer($alice, array(
            'recipient' => 'bob', 'amount' => '300', 'idempotency_key' => 'wt-test-history',
        ));

        $mine = $app->Service_transaction_model->history_for_user(
            $alice->id, array('domain' => 'WALLET', 'type' => 'TRANSFER'));
        $this->assertCount(1, $mine);
        $this->assertSame('SUCCESSFUL', $mine[0]->status);

        $admin = $app->Service_transaction_model->admin_search(array('domain' => 'WALLET'), 25, 0);
        $this->assertCount(1, $admin);
        $this->assertSame('alice', $admin[0]->username);
    }
}
