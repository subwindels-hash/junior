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

    public function testTheFormIsOnlyOfferedWhenBankPayoutsAreOn()
    {
        $view = $this->get('application/views/dashboard/account/payout.php');

        // Shell guard first: without it the page would promise a bank transfer
        // the platform cannot make.
        $this->assertStringContainsString('if (!$bank_rail):', $view);
        $this->assertStringContainsString(
            'Bank payouts are not available on this platform right now',
            $view,
            'the disabled state must say plainly that bank payouts are off'
        );
        // The submit form lives in the else branch, after the guard.
        $guard = strpos($view, 'if (!$bank_rail):');
        $form  = strpos($view, '<form method="post"');
        $this->assertNotFalse($form);
        $this->assertGreaterThan($guard, $form, 'the bank form must sit behind the rail check');

        // CSRF and a real NUBAN shape, exactly like the other payout forms.
        $this->assertStringContainsString('get_csrf_token_name()', $view);
        $this->assertStringContainsString('pattern="[0-9]{10}"', $view);
        $this->assertStringContainsString('name="bank_id"', $view);
        $this->assertStringContainsString('name="account_number"', $view);
    }

    public function testTheDisabledStateStillExplainsWhereTheMoneyGoes()
    {
        // With the bank rail off, gift-card trades and commissions must still be
        // described accurately instead of being silently dropped.
        $view = $this->get('application/views/dashboard/account/payout.php');
        $this->assertStringContainsString('NGN wallet credit', $view);
        $this->assertStringContainsString("site_url('dashboard/earnings')", $view);
        $this->assertStringContainsString('Where your money goes instead', $view);
    }

    private function extractMethod($source, $name)
    {
        if (!preg_match('/public function '.preg_quote($name, '/').'\(.*?\n    \}/s', $source, $m)) {
            $this->fail('could not locate method '.$name);
        }
        return $m[0];
    }
}
