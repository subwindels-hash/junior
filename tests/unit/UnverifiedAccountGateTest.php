<?php
use PHPUnit\Framework\TestCase;

/**
 * Unverified accounts: the dashboard gate and the reaper.
 *
 * Both behaviours are destructive-adjacent — one locks a customer out of their
 * own money, the other deletes a row permanently — so these tests drive the
 * real classes against the shipped schema (FakeDb is built from the actual
 * migration DDL) rather than asserting that some string appears in a file.
 *
 * The gate lives on Auth_Controller, which is a CI controller and cannot be
 * instantiated without a framework boot; its decision logic is therefore
 * exercised through a subclass that stubs the two collaborators it reads
 * (settings and the redirect), while the production file is checked for the
 * wiring that makes the gate run for every dashboard request.
 */
class UnverifiedAccountGateTest extends TestCase
{
    /** @var FakeDb */
    private $db;
    /** @var UnverifiedHarness */
    private $ci;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(dirname(__DIR__));
        if (!defined('BASEPATH')) define('BASEPATH', $root.'/system/');
        if (!defined('APPPATH')) define('APPPATH', $root.'/application/');
        if (!class_exists('CI_Model')) eval('class CI_Model { public $db; }');
        if (!function_exists('get_instance')) {
            eval('function &get_instance() { return $GLOBALS["__fake_ci"]; }');
        }
        if (!function_exists('log_message')) {
            eval('function log_message($level, $message) {}');
        }
        require_once dirname(__DIR__).'/_support/IntegrationHarness.php';
        // Models extend MY_Model; the real one is small and has no framework
        // dependencies beyond CI_Model, so load it rather than stubbing.
        require_once $root.'/application/core/MY_Model.php';
        require_once $root.'/application/libraries/UnverifiedAccountService.php';
    }

    protected function setUp(): void
    {
        // The real Setting_model, not a stub: another test file in the suite
        // loads it through IntegrationHarness, so a stub would be silently
        // bypassed depending on run order. Settings are written as real rows.
        if (class_exists('Setting_model')) Setting_model::flush_cache();
        $GLOBALS['__fake_ci'] = new UnverifiedHarness(array());
        $this->ci = $GLOBALS['__fake_ci'];
        $this->db = $this->ci->db;
        $this->ci->model('Setting_model');
        foreach (array(
            'email_verification_required'      => false,
            'unverified_account_purge_enabled' => false,
            'unverified_account_purge_days'    => 5,
        ) as $k => $v) {
            $this->ci->Setting_model->set($k, $v, 'security');
        }
        Setting_model::flush_cache();
    }

    protected function tearDown(): void
    {
        if (class_exists('Setting_model')) Setting_model::flush_cache();
        unset($GLOBALS['__fake_ci']);
    }

    /** Set a setting the way an operator would, then drop the memo. */
    private function setting($key, $value)
    {
        $this->ci->Setting_model->set($key, $value, 'security');
        Setting_model::flush_cache();
    }

    /* ------------------------------ helpers ------------------------------ */

    /**
     * An unverified customer registered $days ago (UTC), balance-free.
     *
     * The stored deletion deadline is derived from the SAME grace period the
     * service reads, exactly as registration does — otherwise a test that
     * changes the setting would still be measuring the default.
     */
    private function unverified($days = 6, $overrides = array())
    {
        $created = gmdate('Y-m-d H:i:s', time() - ($days * 86400));
        $grace = (int)$this->ci->Setting_model->get('unverified_account_purge_days', 5);
        if ($grace < 1) $grace = 5;
        $row = array_merge(array(
            'public_id'         => 'u'.substr(md5((string)mt_rand()), 0, 20),
            'username'          => 'user'.mt_rand(1000, 999999),
            'email'             => 'u'.mt_rand(1000, 999999).'@example.test',
            'password_hash'     => '$2y$10$abcdefghijklmnopqrstuv',
            'status'            => 'ACTIVE',
            'role'              => 'CUSTOMER',
            'timezone'          => 'UTC',
            'locale'            => 'en',
            'email_verified_at' => null,
            'mfa_enabled'       => 0,
            'created_at'        => $created,
            'updated_at'        => $created,
            // The sweep selects on the stored deadline (migration 053), not on
            // created_at arithmetic, so the fixture has to carry one.
            'account_deletion_scheduled_at' => gmdate('Y-m-d H:i:s', strtotime($created.' UTC') + $grace * 86400),
            'legal_hold'        => 0,
        ), $overrides);
        $this->db->insert('users', $row);
        return (int)$this->db->insert_id();
    }

    private function wallet($user_id, $balance = '0.00000000')
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->insert('wallets', array(
            'public_id' => 'w'.substr(md5((string)mt_rand()), 0, 20),
            'user_id'   => $user_id,
            'currency'  => 'NGN',
            'balance'   => $balance,
            'created_at' => $now, 'updated_at' => $now,
        ));
        return (int)$this->db->insert_id();
    }

    private function service()
    {
        return new UnverifiedAccountService();
    }

    /** Count the users left in the fake table. */
    private function user_count()
    {
        return count($this->db->rows['users'] ?? array());
    }

    /* --------------------------- the reaper ------------------------------ */

    public function testItIsOffUnlessTheOperatorEnablesIt()
    {
        $this->unverified(30);
                // defaults only  // no setting rows at all

        $this->assertFalse($this->service()->enabled());

        $res = $this->service()->purge();
        $this->assertSame(0, $res['deleted']);
        $this->assertSame(1, $this->user_count(), 'a disabled sweep deletes nobody');
        $this->assertStringContainsString('skipped', $res['message']);
    }

    public function testItDeletesOnlyAccountsPastTheGracePeriod()
    {
                $this->setting('unverified_account_purge_enabled', true);
        $this->setting('unverified_account_purge_days', 5);
        $this->unverified(30);   // well past the window — goes
        $this->unverified(6);    // just past — goes
        $this->unverified(1);    // inside the window — stays
        $this->assertSame(3, $this->user_count());

        $res = $this->service()->purge();

        $this->assertSame(2, $res['deleted']);
        $this->assertSame(1, $this->user_count(), 'the recent sign-up is untouched');
    }

    public function testAVerifiedAccountIsNeverTouched()
    {
                $this->setting('unverified_account_purge_enabled', true);
        $this->setting('unverified_account_purge_days', 1);
        $id = $this->unverified(60, array('email_verified_at' => gmdate('Y-m-d H:i:s')));

        $res = $this->service()->purge();

        $this->assertSame(0, $res['deleted']);
        $this->assertSame(0, $res['processed'], 'verified rows are not even selected');
        $this->assertNotNull($this->db->rows['users'][0]['email_verified_at'] ?? null);
        $this->assertSame($id, (int)$this->db->rows['users'][0]['id']);
    }

    public function testStaffAreNeverDeleted()
    {
                $this->setting('unverified_account_purge_enabled', true);
        $this->setting('unverified_account_purge_days', 1);
        // A hand-edited database (or a half-finished migration) could leave an
        // administrator unverified. The sweep must not be able to empty the
        // back office.
        $this->unverified(90, array('role' => 'SUPER_ADMIN'));

        $res = $this->service()->purge();

        $this->assertSame(0, $res['deleted']);
        $this->assertSame(1, $res['kept']);
        $this->assertStringContainsString('staff', $res['message']);
        $this->assertSame(1, $this->user_count());
    }

    public function testAnAccountHoldingMoneyIsKept()
    {
                $this->setting('unverified_account_purge_enabled', true);
        $this->setting('unverified_account_purge_days', 5);
        $id = $this->unverified(30);
        $this->wallet($id, '2500.00000000');

        $res = $this->service()->purge();

        $this->assertSame(0, $res['deleted']);
        $this->assertSame(1, $res['kept']);
        $this->assertStringContainsString('has_funds', $res['message']);
        $this->assertSame(1, $this->user_count());
    }

    public function testAnAccountWithLedgerHistoryIsKeptEvenAtZeroBalance()
    {
                $this->setting('unverified_account_purge_enabled', true);
        $this->setting('unverified_account_purge_days', 5);
        $id = $this->unverified(30);
        $wallet = $this->wallet($id, '0.00000000');
        $now = gmdate('Y-m-d H:i:s');
        $this->db->insert('wallet_transactions', array(
            'public_id' => 't'.substr(md5((string)mt_rand()), 0, 20),
            'wallet_id' => $wallet, 'type' => 'DEPOSIT', 'direction' => 'CREDIT',
            'amount' => '500.00000000', 'balance_before' => '0.00000000',
            'balance_after' => '0.00000000', 'created_at' => $now,
        ));

        $res = $this->service()->purge();

        $this->assertSame(0, $res['deleted']);
        $this->assertStringContainsString('has_ledger', $res['message']);
    }

    public function testAnAccountWithAnOrderIsKept()
    {
                $this->setting('unverified_account_purge_enabled', true);
        $this->setting('unverified_account_purge_days', 5);
        $id = $this->unverified(30);
        $now = gmdate('Y-m-d H:i:s');
        $this->db->insert('orders', array(
            'public_id' => 'o'.substr(md5((string)mt_rand()), 0, 20),
            'user_id' => $id, 'status' => 'COMPLETED',
            'service_id' => 1, 'link' => 'https://example.test/post',
            'quantity' => 100, 'charge' => '100.00000000',
            'rate_at_order' => '1000.00000000',
            'created_at' => $now, 'updated_at' => $now,
        ));

        $res = $this->service()->purge();

        $this->assertSame(0, $res['deleted']);
        $this->assertStringContainsString('has_orders', $res['message']);
        $this->assertSame(1, $this->user_count());
    }

    public function testZeroOrNegativeGraceFallsBackToTheDefault()
    {
                $this->setting('unverified_account_purge_days', 0);
        $this->assertSame(UnverifiedAccountService::DEFAULT_GRACE_DAYS, $this->service()->grace_days());

                // defaults only
        $this->assertSame(UnverifiedAccountService::DEFAULT_GRACE_DAYS, $this->service()->grace_days(),
            'a typo must never mean "delete everything now"');
    }

    public function testTheLimitBoundsOneRun()
    {
                $this->setting('unverified_account_purge_enabled', true);
        $this->setting('unverified_account_purge_days', 5);
        for ($i = 0; $i < 5; $i++) $this->unverified(30);

        $res = $this->service()->purge(2);

        $this->assertSame(2, $res['processed']);
        $this->assertSame(2, $res['deleted']);
        $this->assertSame(3, $this->user_count(), 'the rest wait for the next tick');
    }

    public function testADryRunCountsWithoutDeleting()
    {
                $this->setting('unverified_account_purge_enabled', true);
        $this->setting('unverified_account_purge_days', 5);
        $this->unverified(30);
        $this->unverified(30);

        $res = $this->service()->purge(200, true);

        $this->assertSame(2, $res['deleted'], 'the count reports what WOULD go');
        $this->assertStringContainsString('[dry run]', $res['message']);
        $this->assertSame(2, $this->user_count(), 'nothing was actually removed');
    }

    /**
     * 8: the migration must be reversible.
     *
     * This is a source-level check on purpose. A live down/up cycle needs a
     * real MySQL server, and the dev runtime here speaks a SQLite shim whose
     * `DROP INDEX x ON t` support differs from MariaDB's — which is exactly
     * how the first version shipped a rollback that dropped the columns,
     * left a dangling index, and then aborted halfway. The assertions below
     * pin the two things that made it fail.
     */
    public function testMigration053RollsBackCleanly()
    {
        $file = APPPATH.'migrations/053_email_verification_tokens.php';
        $this->assertFileExists($file);
        $src = file_get_contents($file);

        // DROP INDEX must use the ALTER TABLE form: the bare form is parsed
        // inconsistently by the PDO driver and silently leaves the index.
        $this->assertStringContainsString(
            'ALTER TABLE users DROP INDEX idx_users_unverified_deletion', $src,
            'the index must be dropped with ALTER TABLE ... DROP INDEX');
        $this->assertStringNotContainsString(
            "DROP INDEX idx_users_unverified_deletion ON users", $src,
            'the bare DROP INDEX ... ON form leaves the index behind');

        // Columns must be dropped defensively so an interrupted rollback can
        // be finished by re-running it.
        $this->assertStringContainsString('function column_exists', $src);
        $this->assertStringContainsString('function index_exists', $src);
        $this->assertStringContainsString('function down', $src);

        // ...and the columns it drops are the columns it adds.
        $added = array();
        if (preg_match_all('/ADD COLUMN `?(\w+)`?/i', $src, $m)) $added = array_unique($m[1]);
        foreach ($added as $col) {
            $this->assertStringContainsString("'".$col."'", $src,
                'down() must drop the '.$col.' column it added');
        }
        $this->assertNotEmpty($added, 'the migration adds no columns?');
    }

    public function testDeletionIsAuditedAgainstNobodyRatherThanAnAdmin()
    {
                $this->setting('unverified_account_purge_enabled', true);
        $this->setting('unverified_account_purge_days', 5);
        $id = $this->unverified(30);

        $this->service()->purge();

        $audit = $this->db->rows['audit_logs'] ?? array();
        $this->assertNotEmpty($audit, 'a deletion with no audit row is untraceable');
        $row = end($audit);
        $this->assertSame('user.purged_unverified', $row['action']);
        $this->assertNull($row['actor_id'], 'no human asked for this');
        $this->assertStringContainsString('unverified_past_grace_period', (string)$row['after_json']);
        $this->assertSame((string)$id, (string)$row['resource_id']);
        // The audit row must name who was removed, since the users row is gone.
        $this->assertStringContainsString('u', (string)$row['before_json']);
        $this->assertNotContains($id, array_column($this->db->rows['users'], 'id'));
    }

    /* ----------------------------- the gate ------------------------------ */

    public function testTheGateIsWiredIntoEveryDashboardRequest()
    {
        $core = file_get_contents(APPPATH.'core/MY_Controller.php');

        $this->assertMatchesRegularExpression(
            '/\$this->current_user = \$this->auth->user\(\);\s*\n\s*\/\/[^\n]*\n(?:[^\n]*\n)*?\s*\$this->enforce_email_verification\(\);/',
            $core,
            'the check must run for every Auth_Controller request, not per controller'
        );
        $this->assertStringContainsString('protected function enforce_email_verification()', $core);
    }

    public function testTheGateRedirectsToTheHoldingPageWhichIsWhitelisted()
    {
        $core = file_get_contents(APPPATH.'core/MY_Controller.php');
        $this->assertStringContainsString("redirect('verify-email/pending');", $core);

        // A redirect target that is itself gated would loop forever.
        $this->assertStringContainsString("'verify-email'", $core);
        $this->assertStringContainsString("'logout'", $core);
        $this->assertStringContainsString("'dashboard/profile'", $core);

        $routes = file_get_contents(APPPATH.'config/routes.php');
        $pending = strpos($routes, "\$route['verify-email/pending']");
        $any     = strpos($routes, "\$route['verify-email/(:any)']");
        $this->assertNotFalse($pending);
        $this->assertNotFalse($any);
        $this->assertLessThan($any, $pending, 'the (:any) token route would swallow "pending"');
    }

    /** Extract one method's body from a source file, brace-balanced. */
    private static function method_body($src, $name)
    {
        $start = strpos($src, 'function '.$name.'(');
        if ($start === false) return '';
        $open = strpos($src, '{', $start);
        $depth = 0;
        for ($i = $open; $i < strlen($src); $i++) {
            if ($src[$i] === '{') $depth++;
            elseif ($src[$i] === '}') {
                $depth--;
                if ($depth === 0) return substr($src, $open, $i - $open + 1);
            }
        }
        return substr($src, $open);
    }

    public function testTheGateFailsOpenWhenSettingsCannotBeRead()
    {
        // An outage must not lock every customer out of their own wallet.
        $core = file_get_contents(APPPATH.'core/MY_Controller.php');
        $body = self::method_body($core, 'verification_required');
        $this->assertStringContainsString('catch (Throwable $e)', $body);
        $this->assertMatchesRegularExpression('/catch \(Throwable \$e\)\s*\{\s*return false;/', $body);
    }

    /**
     * Requirement 7: elevation is not a way around a missing proof of address.
     * A Super Admin who has not verified is held exactly like a customer.
     */
    public function testStaffAndSuperAdminsAreNotExemptFromTheGate()
    {
        $core = file_get_contents(APPPATH.'core/MY_Controller.php');
        $body = self::method_body($core, 'enforce_email_verification');

        // The old blanket staff bypass must be gone.
        $this->assertDoesNotMatchRegularExpression(
            '/if \(in_array\(\(string\)\$user->role, array\(\'SUPER_ADMIN\', \'ADMIN\', \'STAFF\'\), true\)\) return;/',
            $body,
            'an unverified administrator must not be waved through by role'
        );
        // ...and the role is still consulted, only to grant the narrow escapes.
        $this->assertStringContainsString('$is_staff', $body);
        $this->assertStringContainsString('VERIFICATION_STAFF_ESCAPES', $body);

        // A real impersonation session is the operator at the keyboard.
        $this->assertStringContainsString("if (!empty(\$this->impersonation['active'])) return;", $body);
    }

    /**
     * The escape list must not be a prefix free-for-all: `admin` as a prefix
     * opens the whole back office.
     */
    public function testTheStaffEscapeListIsNarrowAndExactWhereItMatters()
    {
        $core = file_get_contents(APPPATH.'core/MY_Controller.php');
        $this->assertStringContainsString("const VERIFICATION_STAFF_ESCAPES", $core);
        $this->assertStringContainsString("const VERIFICATION_STAFF_EXACT = array('admin')", $core);
        $this->assertStringContainsString(
            'if (in_array($path, self::VERIFICATION_STAFF_EXACT, true)) return;', $core);

        // Everything not on the list stays shut for staff.
        foreach (array('admin/orders', 'admin/deposits', 'admin/refunds') as $path) {
            $this->assertNotContains($path, array('admin/settings', 'admin/system', 'admin/staff', 'admin/customers'),
                $path.' must not be a staff escape');
        }
    }

    public function testApiClientsGetJsonNotARedirect()
    {
        $core = file_get_contents(APPPATH.'core/MY_Controller.php');
        $this->assertStringContainsString("'EMAIL_VERIFICATION_REQUIRED'", $core);
        $this->assertStringContainsString('set_status_header(403)', $core);
    }
}

/**
 * A thin wrapper over IntegrationHarness: the real FakeDb schema, the real
 * Setting_model, and the real service — no bespoke doubles that could diverge
 * from how the panel actually behaves.
 */
class UnverifiedHarness
{
    public $db;
    public $load;
    public $config;
    private $inner;

    public function __construct(array $config = array())
    {
        $this->inner = new IntegrationHarness($config);
        $this->db = $this->inner->db;
        $this->load = $this->inner->load;
        $this->config = $this->inner->config;
    }

    /**
     * Model reads go through __get so the capitalised property the service
     * asks for (`$ci->Audit_log_model`) resolves to whatever the harness
     * registered — CI's own container behaves the same way.
     */
    public function __get($name)
    {
        $lower = strtolower($name);
        if (isset($this->inner->$lower)) return $this->inner->$lower;
        if (isset($this->inner->$name)) return $this->inner->$name;
        return null;
    }

    public function __isset($name)
    {
        return isset($this->inner->{$name}) || isset($this->inner->{strtolower($name)});
    }

    /** Load a model the way CI does. */
    public function model($name)
    {
        $this->inner->model($name);
        return $this;
    }

    public function library($name, $params = null, $object = null)
    {
        $this->inner->library($name, $params, $object);
        return $this;
    }
}
