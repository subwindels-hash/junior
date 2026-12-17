<?php
use PHPUnit\Framework\TestCase;

/** Security and routing contracts for the customer-file bank review panel. */
class BankReviewDashboardTest extends TestCase {
    private function source($path) { return file_get_contents(dirname(__DIR__, 2).'/'.$path); }

    public function testReviewRouteRequiresPostAndDedicatedPermission() {
        $routes = $this->source('application/config/routes.php');
        $controller = $this->source('application/controllers/admin/Users.php');
        $this->assertStringContainsString("'admin/customers/(:any)/bank-review'", $routes);
        $this->assertStringContainsString("\$this->require_perm('users.verify_bank')", $controller);
        $this->assertStringContainsString("\$this->input->method(true) !== 'POST'", $controller);
        $this->assertStringContainsString("\$this->bankverificationservice->review(", $controller);
    }
    public function testThePanelUsesMaskedPreviewsAndWarnsAboutUnfinishedEnforcement() {
        $view = $this->source('application/views/admin/users/detail.php');
        $this->assertStringContainsString('Customer bank verification', $view);
        $this->assertStringContainsString("\$account['last4']", $view);
        $this->assertStringNotContainsString("\$account['number']", $view);
        $this->assertStringContainsString('Review records do not yet enforce payout eligibility', $view);
        foreach (array('VERIFY', 'REJECT', 'REVOKE', 'REQUEST_CORRECTION') as $action) {
            $this->assertStringContainsString('value="'.$action.'"', $view);
        }
    }
    public function testAccountRevealIsPostOnlyPermissionedAuditedAndNotCached() {
        $routes = $this->source('application/config/routes.php');
        $controller = $this->source('application/controllers/admin/Users.php');
        $service = $this->source('application/libraries/BankVerificationService.php');
        $this->assertStringContainsString("'admin/customers/(:any)/bank-reveal'", $routes);
        $this->assertStringContainsString("public function bank_reveal", $controller);
        $this->assertStringContainsString("\$this->require_perm('users.verify_bank')", $controller);
        $this->assertStringContainsString('Cache-Control: private, no-store', $controller);
        $this->assertStringContainsString("'payout.bank_account.revealed'", $service);
        $this->assertStringContainsString('View full bank account', $this->source('application/views/admin/users/detail.php'));
    }
    public function testThePermissionIsNotGrantedToOrdinaryRoles() {
        if (!defined('BASEPATH')) define('BASEPATH', dirname(__DIR__, 2).'/system/');
        require_once dirname(__DIR__, 2).'/application/libraries/Seeder.php';
        require_once dirname(__DIR__, 2).'/application/seeds/Core_seeder.php';
        $catalog = Core_seeder::permission_catalog();
        $this->assertContains('users.verify_bank', $catalog['users']);
        $matrix = Core_seeder::role_matrix();
        $this->assertSame('*', $matrix['SUPER_ADMIN']);
        foreach (array('ADMIN', 'STAFF', 'CUSTOMER') as $role) {
            $this->assertNotContains('users.verify_bank', $matrix[$role]);
        }
    }
}
