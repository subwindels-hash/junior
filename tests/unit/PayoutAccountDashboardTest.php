<?php
use PHPUnit\Framework\TestCase;

/**
 * The customer-facing payout bank account page (/dashboard/payout-account).
 *
 * One verified bank account receives money from two different rails — gift-card
 * trade proceeds and affiliate/earnings withdrawals — because both read
 * Payout_bank_account_model's active row. Customers need one place to change it
 * without starting a sale or a withdrawal, and that page must not perform any
 * of the money-critical work itself: verification, the one-account-per-customer
 * fingerprint check, the daily change ceiling and the audit entry all belong to
 * PrestmitPayoutService.
 */
class PayoutAccountDashboardTest extends TestCase
{
    private static $root;

    public static function setUpBeforeClass(): void
    {
        self::$root = dirname(dirname(__DIR__));
    }

    private function get($path)
    {
        return file_get_contents(self::$root.'/'.$path);
    }

    public function testThePageIsRoutedNavLinkedAndReachableFromTheDashboardHome()
    {
        $routes = $this->get('application/config/routes.php');
        $this->assertStringContainsString(
            "\$route['dashboard/payout-account'] = 'dashboard/account/payout';",
            $routes,
            'the payout account page needs its own route'
        );

        $nav = $this->get('application/views/layouts/_app_context.php');
        $this->assertMatchesRegularExpression(
            "/array\\('dashboard\\/payout-account',\\s*'Payout account'/",
            $nav,
            'the customer sidebar must offer the payout account page'
        );

        $home = $this->get('application/views/dashboard/index.php');
        $this->assertStringContainsString("site_url('dashboard/payout-account')", $home,
            'the dashboard home must link to the payout account page');
    }

    public function testBothPayoutFlowsPointAtTheSamePage()
    {
        // Gift-card trades, affiliate commissions and earnings withdrawals all
        // pay to the same account, so each surface links to the one page that
        // changes it rather than growing its own copy of the form.
        $surfaces = array(
            'application/views/dashboard/referrals/index.php',
            'application/views/dashboard/earnings/index.php',
            'application/views/dashboard/giftcards/sell.php',
        );
        foreach ($surfaces as $rel) {
            $this->assertStringContainsString("site_url('dashboard/payout-account", $this->get($rel),
                $rel.' must link to the shared payout account page');
        }
    }

    public function testThePageDelegatesVerificationToThePayoutService()
    {
        $controller = $this->get('application/controllers/dashboard/Account.php');
        $this->assertStringContainsString('public function payout()', $controller);
        $this->assertStringContainsString('prestmitpayoutservice->save_account(', $controller,
            'the page must save through PrestmitPayoutService::save_account()');

        // Writing the row here would skip the provider verification, the
        // duplicate-account fingerprint and the audit trail.
        $payout_method = $this->extractMethod($controller, 'payout');
        $this->assertStringNotContainsString('Payout_bank_account_model', $payout_method,
            'the controller must not write payout accounts itself');
        $this->assertStringNotContainsString('encrypt(', $payout_method,
            'account-number encryption belongs to the service, not the controller');
        $this->assertStringContainsString("redirect('dashboard/payout-account')", $controller);
    }

    public function testBothFormsCarryCsrfAndARealNubanShape()
    {
        $view = $this->get('application/views/dashboard/account/payout.php');

        // Two forms share one endpoint: the bank-verified one (partner resolves
        // the holder name) and the typed one used when no payout partner is
        // configured. Both must be CSRF-protected and both must demand a real
        // 10-digit NUBAN.
        $this->assertSame(2, substr_count($view, '<form method="post"'),
            'the page offers exactly two account forms');
        $this->assertSame(substr_count($view, '<form method="post"'),
            substr_count($view, 'get_csrf_token_name()'),
            'every payout account form must carry a CSRF token');
        $this->assertSame(2, substr_count($view, 'pattern="[0-9]{10}"'));
        $this->assertStringContainsString('name="bank_id"', $view);
        $this->assertStringContainsString('name="account_number"', $view);
        $this->assertStringContainsString('name="bank_name"', $view);
        $this->assertStringContainsString('name="account_name"', $view);
        $this->assertStringContainsString('value="manual"', $view);
        $this->assertStringContainsString('value="verified"', $view);
    }

    public function testTheTypedFormOnlyAppearsWhenNoVerifiedRailExists()
    {
        $view = $this->get('application/views/dashboard/account/payout.php');
        $this->assertStringContainsString('$show_manual_form   = $details_supported && !$bank_rail;', $view,
            'typed details are the fallback for an install without a payout partner, not a way around verification');
        $this->assertStringContainsString('$show_verified_form = $bank_rail && (!$payout_account || $changing);', $view);
    }

    public function testTheCopyNeverPromisesAWalletCreditThatCannotHappen()
    {
        $view = $this->get('application/views/dashboard/account/payout.php');
        // Rail off: settled trades wait as a held bank payout, and the copy
        // never promises a wallet credit any more (gift-card settlement is
        // bank-only as of the bank-settlement slice).
        $this->assertStringContainsString('bank payout processing is currently unavailable', $view);
        $this->assertStringContainsString('eligible settled sales are queued', $view);
        $this->assertStringNotContainsString('Bank payouts are switched off on this installation', $view);
        $this->assertStringNotContainsString('are paid as wallet credit', $view);
        $this->assertStringContainsString("site_url('dashboard/earnings')", $view);
    }

    public function testTheTypedAccountIsSavedEncryptedThroughTheService()
    {
        $service = $this->get('application/libraries/PayoutService.php');
        $this->assertStringContainsString('public function save_bank_details($user, array $input)', $service);
        $this->assertStringContainsString('public function bank_details(', $service);
        $this->assertStringContainsString('public function bank_details_public(', $service);
        $this->assertStringContainsString("'payout.bank_details.saved'", $service);
        $this->assertStringContainsString('payout_account_encrypted', $service);
        $this->assertStringContainsString('encryptionservice->encrypt(', $service);

        // The public projection must not carry the number.
        $public = $this->extractMethod($service, 'bank_details_public');
        $this->assertStringContainsString("unset(\$details['number'])", $public);

        $controller = $this->get('application/controllers/dashboard/Account.php');
        $this->assertStringContainsString('save_bank_details($this->current_user', $controller,
            'the page must save typed details through the service');
        $this->assertStringContainsString('save_account($this->current_user', $controller,
            'and verified details through the payout library');
    }

    public function testAWithdrawalFallsBackToTheSavedAccount()
    {
        $service = $this->get('application/libraries/PayoutService.php');
        $marker = 'saved account, not verified';
        $this->assertStringContainsString($marker, $service,
            'a saved account used for a withdrawal must be labelled unverified for staff');
        $position = strpos($service, $marker);
        $fallback = substr($service, max(0, $position - 900), 900);
        $this->assertStringContainsString('bank_details($user->id)', $fallback,
            'the fallback must read the account the customer saved');

        // Retyped fields still win over the saved account.
        $this->assertStringContainsString("\$bank_name === '' && \$number === '' && \$holder === ''", $service);
    }

    public function testTheVerifiedAccountShapeMatchesWhatTheViewsRender()
    {
        // PayoutService::payout_accounts() publishes `last4`, but every view
        // renders `$payout_account->account_last4`. Each controller that feeds
        // that object must map the key — passing the raw array cast fatals on
        // an undefined property as soon as the rail is on and an account is
        // saved, which is exactly when customers first see this page.
        $service = $this->get('application/libraries/PayoutService.php');
        $this->assertStringContainsString("'last4' => (string)\$row->account_last4", $service,
            'the service public shape is the single source of the masked digits');

        foreach (array(
            'application/controllers/dashboard/Account.php',
            'application/controllers/dashboard/Earnings.php',
            'application/controllers/dashboard/Referrals.php',
        ) as $rel) {
            $this->assertStringContainsString("'account_last4' => \$a['last4']", $this->get($rel),
                $rel.' must map the service shape to the view contract');
        }

        // The gift-card sell page reads the same three properties, but from
        // the raw model row PrestmitPayoutService::active_account() returns,
        // which already carries the column names.
        foreach (array(
            'application/views/dashboard/account/payout.php',
            'application/views/dashboard/giftcards/sell.php',
            'application/views/dashboard/earnings/index.php',
            'application/views/dashboard/referrals/index.php',
        ) as $rel) {
            $view = $this->get($rel);
            $this->assertStringContainsString('$payout_account->account_last4', $view, $rel);
            $this->assertStringContainsString('$payout_account->verified_name', $view, $rel);
        }

        $sell = $this->get('application/controllers/dashboard/Giftcard_sales.php');
        $this->assertStringContainsString('prestmitpayoutservice->active_account(', $sell,
            'the sell page must read the raw row, not the service projection');
    }

    public function testTheUpgradeShipsAsBothAMigrationAndAnSqlFile()
    {
        $migration = $this->get('application/migrations/052_user_payout_bank_details.php');
        foreach (array('payout_bank_name', 'payout_account_last4', 'payout_account_encrypted',
                       'payout_account_name', 'payout_details_updated_at') as $column) {
            $this->assertStringContainsString($column, $migration, $column.' must be added by migration 052');
        }
        $this->assertStringContainsString('ALTER TABLE users', $migration);

        $this->assertFileExists(self::$root.'/database/upgrade-052-user-payout-bank-details.sql');
        $this->assertStringContainsString('ALTER TABLE users',
            $this->get('database/upgrade-052-user-payout-bank-details.sql'));

        // A deployment that uploads PHP before running the SQL must degrade,
        // not fatal: the page asks whether the columns exist.
        $service = $this->get('application/libraries/PayoutService.php');
        $this->assertStringContainsString("field_data('users')", $service);
        $this->assertStringContainsString("'payout_bank_name'", $service);
        $view = $this->get('application/views/dashboard/account/payout.php');
        $this->assertStringContainsString('database upgrade has not been applied', $view);
    }

    private function extractMethod($source, $name)
    {
        if (!preg_match('/public function '.preg_quote($name, '/').'\(.*?\n    \}/s', $source, $m)) {
            $this->fail('could not locate method '.$name);
        }
        return $m[0];
    }
}
