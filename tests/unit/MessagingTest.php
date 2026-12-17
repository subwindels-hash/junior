<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/_support/FakeDb.php';
require_once dirname(__DIR__).'/_support/IntegrationHarness.php';

/**
 * The panel's own messaging — the three in-dashboard conversations:
 *
 *   · a visitor's contact-form message lands in the STAFF inbox (Admin →
 *     Inbox), beside the polled mailbox mail;
 *   · a customer composes from their dashboard to the team, and a staff
 *     reply is delivered back into the CUSTOMER's dashboard inbox;
 *   · a super admin broadcasts a notification to every user, or to one.
 *
 * The inboxes and the notifications table are real (the harness builds the
 * shipped migration DDL), so what these tests pin is delivery and scoping:
 * the right rows in the right inbox, nobody else's rows visible, a
 * double-submitted send stored once, and a broadcast reaching exactly the
 * people it was addressed to.
 */
class MessagingTest extends TestCase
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
        // ShopDeliveryService builds the My Downloads link with site_url();
        // whichever test file boots first in a single-process runner defines it.
        if (!function_exists('site_url')) eval('function site_url($p=""){ return "https://panel.test/".ltrim($p,"/"); }');
    }

    private function app()
    {
        $app = new IntegrationHarness();
        $app->seed_minimal();
        $app->model(array('Setting_model', 'User_model', 'Notification_model'));
        $app->library(array('InboxService', 'NotificationService'));
        return $app;
    }

    /* ------------------------ contact → staff inbox ---------------------- */

    public function testAContactMessageLandsInTheStaffInbox()
    {
        $app = $this->app();

        $id = $app->inboxservice->deliver(
            'ADMIN', null, 'support@panel.test', 'Ada Visitor', 'ada@example.test',
            '[Contact] Do you deliver to Nigeria?',
            "From: Ada Visitor <ada@example.test>\n\nHello, do your services work?",
            'contact:CMSG0000000000000000000001'
        );

        $this->assertNotNull($id);
        $rows = $app->inboxservice->for_admin();
        $this->assertCount(1, $rows);
        $this->assertSame('[Contact] Do you deliver to Nigeria?', $rows[0]->subject);
        $this->assertSame('ada@example.test', $rows[0]->from_email);
        $this->assertSame(0, (int) $rows[0]->is_read, 'a fresh contact message is unread');
        $this->assertStringContainsString('Hello, do your services work?', $rows[0]->body_text);
    }

    /* ----------------------- replies → customer inbox -------------------- */

    public function testAStaffReplyLandsInTheCustomersDashboardInbox()
    {
        $app = $this->app();
        $app->register('ada', 'ada@example.test');
        $app->register('kofi', 'kofi@example.test');
        $ada = $app->User_model->find_by_email('ada@example.test');
        $kofi = $app->User_model->find_by_email('kofi@example.test');

        $app->inboxservice->deliver(
            'USER', $ada->id, $ada->email, 'Windels Social Panel', 'support@panel.test',
            'Re: Do you deliver to Nigeria?', 'Yes — all services work for Nigerian accounts.',
            'aireply:CMSG0000000000000000000001'
        );

        $hers = $app->inboxservice->for_user((int) $ada->id);
        $this->assertCount(1, $hers, 'the reply is in Ada\'s inbox');
        $this->assertSame('Re: Do you deliver to Nigeria?', $hers[0]->subject);
        $this->assertSame('support@panel.test', $hers[0]->from_email);

        // Scoping lives in the queries, not the links: another customer sees
        // nothing of it, by list or by guessed public id.
        $this->assertSame(array(), $app->inboxservice->for_user((int) $kofi->id));
        $this->assertNull($app->inboxservice->find_for_user($hers[0]->public_id, (int) $kofi->id));
        $this->assertNotNull($app->inboxservice->find_for_user($hers[0]->public_id, (int) $ada->id));
    }

    public function testADoubleSubmittedSendStoresOnce()
    {
        $app = $this->app();

        $first = $app->inboxservice->deliver(
            'ADMIN', null, 'support@panel.test', 'Ada', 'ada@example.test',
            'Subject', 'Body', 'umsg:7:01HZUNIQUE0000000000000000'
        );
        $again = $app->inboxservice->deliver(
            'ADMIN', null, 'support@panel.test', 'Ada', 'ada@example.test',
            'Subject', 'Body', 'umsg:7:01HZUNIQUE0000000000000000'
        );

        $this->assertNotNull($first);
        $this->assertNull($again, 'the same dedupe source must not store twice');
        $this->assertCount(1, $app->inboxservice->for_admin());
    }

    public function testAnEmptyMessageIsRefused()
    {
        $app = $this->app();

        $this->assertNull($app->inboxservice->deliver(
            'ADMIN', null, 'support@panel.test', 'Ada', 'a@e.test', 'Subject', '   ', 'x1'));
        $this->assertNull($app->inboxservice->deliver(
            'ADMIN', null, '', 'Ada', 'a@e.test', 'Subject', 'Body', 'x2'));

        $this->assertCount(0, $app->inboxservice->for_admin());
    }

    public function testAReplyFindsTheAccountBehindAnAddress()
    {
        $app = $this->app();
        $app->register('ada', 'ada@example.test');

        $this->assertNotNull($app->inboxservice->user_by_email('Ada@Example.TEST'),
            'the lookup is case-insensitive, like the routing key');
        $this->assertNull($app->inboxservice->user_by_email('stranger@example.test'),
            'a visitor with no account has no inbox to deliver to');
        $this->assertNull($app->inboxservice->user_by_email('   '));
    }

    /* ---------------------------- broadcasts ----------------------------- */

    public function testABroadcastReachesEveryUser()
    {
        $app = $this->app();
        $app->register('ada', 'ada@example.test');
        $app->register('kofi', 'kofi@example.test');
        $app->register('ama', 'ama@example.test');
        $ids = array();
        foreach (array('ada@example.test', 'kofi@example.test', 'ama@example.test') as $email) {
            $ids[] = (int) $app->User_model->find_by_email($email)->id;
        }

        $written = $app->notificationservice->broadcast($ids, 'Maintenance window',
            'The panel will be briefly unavailable on Sunday 02:00–02:30 UTC.');

        $this->assertSame(count($ids), $written);
        $rows = $app->db->where('type', 'admin.broadcast')->get('notifications')->result();
        $this->assertCount(count($ids), $rows);
        foreach ($rows as $r) {
            $this->assertSame('IN_APP', $r->channel);
            $this->assertSame(0, (int) $r->is_read);
            $this->assertSame('Maintenance window', $r->title);
        }
    }

    public function testABroadcastToOneUserReachesOnlyThem()
    {
        $app = $this->app();
        $app->register('ada', 'ada@example.test');
        $app->register('kofi', 'kofi@example.test');
        $ada = $app->User_model->find_by_email('ada@example.test');

        $written = $app->notificationservice->broadcast(
            array((int) $ada->id), 'About your withdrawal', 'We are looking into it — expect an update today.');

        $this->assertSame(1, $written);
        $row = $app->db->where('user_id', (int) $ada->id)->get('notifications')->row();
        $this->assertNotNull($row);
        $this->assertSame('About your withdrawal', $row->title);
        $others = 0;
        foreach ($app->db->all('notifications') as $r) {
            if ((int) $r['user_id'] !== (int) $ada->id) $others++;
        }
        $this->assertSame(0, $others, 'nobody else was notified');
    }

    public function testABroadcastNeedsATitleAndABody()
    {
        $app = $this->app();
        $app->register('ada', 'ada@example.test');
        $ada = $app->User_model->find_by_email('ada@example.test');

        $this->assertSame(0, $app->notificationservice->broadcast(array((int) $ada->id), '   ', 'Body'));
        $this->assertSame(0, $app->notificationservice->broadcast(array((int) $ada->id), 'Title', ''));
        $this->assertSame(0, $app->notificationservice->broadcast(array(), 'Title', 'Body'));
        $this->assertSame(0, count($app->db->all('notifications')));
    }

    public function testRecentBroadcastsListNewestFirstWithTheRecipient()
    {
        $app = $this->app();
        $app->register('ada', 'ada@example.test');
        $ada = $app->User_model->find_by_email('ada@example.test');

        $app->notificationservice->broadcast(array((int) $ada->id), 'First', 'one');
        $app->notificationservice->broadcast(array((int) $ada->id), 'Second', 'two');

        $rows = $app->notificationservice->recent_broadcasts();
        $this->assertCount(2, $rows);
        $this->assertSame('Second', $rows[0]->title, 'newest first');
        $this->assertSame('ada@example.test', $rows[0]->email, 'the recipient is named');
    }

    /* -------------------- digital product delivery ------------------------ */

    /**
     * Buying a digital product must reach the buyer twice, automatically:
     * a row in their dashboard inbox, and the shop.digital_ready email.
     * Both fire at the moment access is granted (provision), and a retried
     * grant neither duplicates nor re-notifies.
     */
    public function testADigitalPurchaseIsDeliveredToTheBuyersInboxAndEmail()
    {
        $app = $this->app();
        $app->register('ada', 'ada@example.test');
        $ada = $app->User_model->find_by_email('ada@example.test');
        $app->model(array('Digital_product_model', 'Digital_delivery_model', 'Marketplace_order_model'));
        $app->library('ShopDeliveryService');

        $app->db->insert('digital_products', array(
            'listing_id' => 7, 'storage_key' => 'digital_products/abc123.pdf',
            'original_filename' => 'preset-pack.pdf', 'mime_type' => 'application/pdf',
            'size_bytes' => 1234,
        ));
        $order   = (object) array('id' => 55, 'buyer_id' => (int) $ada->id, 'public_id' => 'MPO1');
        $listing = (object) array('id' => 7, 'title' => 'Streetwear preset pack');

        $res = $app->shopdeliveryservice->provision($order, $listing);

        $this->assertTrue($res['ok']);
        $rows = $app->inboxservice->for_user((int) $ada->id);
        $this->assertCount(1, $rows, 'the purchase lands in the buyer\'s dashboard inbox');
        $this->assertSame('Your download is ready: Streetwear preset pack', $rows[0]->subject);
        $this->assertStringContainsString('dashboard/downloads', $rows[0]->body_text,
            'the durable pointer is the My Downloads page, not a token link');
        $this->assertStringContainsString('order #MPO1', $rows[0]->body_text);

        $mail = end($app->sent_mail);
        $this->assertSame('ada@example.test', $mail['to']);
        $this->assertSame('shop.digital_ready', $mail['template']);
        $this->assertSame('Streetwear preset pack', $mail['vars']['product']);
        $this->assertSame('MPO1', $mail['vars']['order_id']);

        // A retried provision (duplicate webhook, replayed request) early-returns
        // on the existing delivery: no second row, no second email.
        $app->shopdeliveryservice->provision($order, $listing);
        $this->assertCount(1, $app->inboxservice->for_user((int) $ada->id));
        $this->assertCount(1, $app->sent_mail, 'the buyer is notified exactly once');
    }

    public function testExternalDownloadIsDeliveredAsAPrivateProtectedInboxLink()
    {
        $app = $this->app();
        $ada = $app->register('ada', 'ada@example.test');
        $other = $app->register('other', 'other@example.test');
        $app->library('ShopDeliveryService');
        $app->db->insert('marketplace_listings', array(
            'public_id' => marvy_public_id(), 'title' => 'External guide', 'category' => 'DIGITAL_GOODS',
            'description' => 'Digital product', 'product_type' => 'DIGITAL', 'price' => '1000', 'currency' => 'NGN', 'status' => 'ACTIVE'));
        $listing_id = $app->db->insert_id();
        $url = 'https://files.example.test/private-guide?secret=abc123';
        $saved = $app->shopdeliveryservice->set_external_link($listing_id, $url, 5, 24);
        $this->assertTrue($saved['ok']);
        $order = (object)array('id' => 55, 'buyer_id' => $ada->id, 'public_id' => 'MPO1');
        $listing = (object)array('id' => $listing_id, 'title' => 'External guide');
        $this->assertTrue($app->shopdeliveryservice->provision($order, $listing)['ok']);
        $delivery = $app->db->get('digital_deliveries')->row();
        $messages = $app->inboxservice->for_user($ada->id);
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('/dashboard/downloads/'.$delivery->public_id, $messages[0]->body_text);
        $this->assertStringNotContainsString($url, $messages[0]->body_text);
        $this->assertSame($delivery->public_id, $app->inboxservice->delivery_link_for_user($messages[0], $ada->id));
        $this->assertNull($app->inboxservice->delivery_link_for_user($messages[0], $other->id));
        $fake = clone $messages[0];
        $fake->dedupe_key = str_repeat('0', 64);
        $this->assertNull($app->inboxservice->delivery_link_for_user($fake, $ada->id));
        $this->assertNotNull($app->shopdeliveryservice->delivery_for_user($delivery->public_id, $ada->id));
        $owned = $app->shopdeliveryservice->delivery_for_user($delivery->public_id, $ada->id);
        $this->assertSame($url, $app->shopdeliveryservice->external_url_for_display($owned, $ada->id));
        $this->assertNull($app->shopdeliveryservice->external_url_for_display($owned, $other->id));
        $this->assertNull($app->shopdeliveryservice->delivery_for_user($delivery->public_id, $other->id));
        $this->assertFalse($app->shopdeliveryservice->issue_link($delivery->public_id, $other->id)['ok']);
        $issued = $app->shopdeliveryservice->issue_link($delivery->public_id, $ada->id);
        $this->assertTrue($issued['ok']);
        $this->assertSame('NOT_FOUND', $app->shopdeliveryservice->resolve_download($issued['token'], '127.0.0.1', $other->id)['code']);
        $this->assertSame('NOT_FOUND', $app->shopdeliveryservice->resolve_download($issued['token'], '127.0.0.1', 0)['code']);
        $resolved = $app->shopdeliveryservice->resolve_download($issued['token'], '127.0.0.1', $ada->id);
        $this->assertTrue($resolved['ok']);
        $this->assertSame($url, $resolved['redirect_url']);
        $app->db->where('id', $delivery->id)->update('digital_deliveries', array('revoked' => 1));
        $this->assertSame('REVOKED', $app->shopdeliveryservice->resolve_download($issued['token'], '127.0.0.1', $ada->id)['code']);
        $denied = $app->shopdeliveryservice->issue_link($delivery->public_id, $ada->id);
        $this->assertFalse($denied['ok']);
        $this->assertSame('REVOKED', $denied['code']);
        $revoked = $app->shopdeliveryservice->delivery_for_user($delivery->public_id, $ada->id);
        $this->assertNull($app->shopdeliveryservice->external_url_for_display($revoked, $ada->id));
        $this->assertTrue($app->shopdeliveryservice->provision($order, $listing)['ok']);
        $this->assertCount(1, $app->inboxservice->for_user($ada->id));
    }

    public function testFileEndpointRequiresTheAuthenticatedPurchaser() {
        $controller = file_get_contents(self::$root.'/application/controllers/Downloads.php');
        $this->assertStringContainsString('class Downloads extends Auth_Controller', $controller);
        $this->assertStringContainsString("$".'this->current_user->id', $controller);
    }

    public function testUnsafeExternalUrlsAreRejected() {
        $app = $this->app();
        $app->library('ShopDeliveryService');
        foreach (array('javascript:alert(1)', 'https://example.test@evil.test/file', "https://example.test/\r\nLocation: https://evil.test", 'https://example.test/\\evil', 'https://') as $bad) {
            $this->assertFalse($app->shopdeliveryservice->valid_external_url($bad), $bad);
        }
        $this->assertTrue($app->shopdeliveryservice->valid_external_url('https://example.test/file?a=1&b=2'));
        $view = file_get_contents(self::$root.'/application/views/dashboard/shop/download_detail.php');
        $this->assertStringContainsString('rel="noopener noreferrer"', $view);
        $this->assertStringContainsString('ENT_QUOTES', $view);
    }

    public function testTheDigitalDeliveryEmailTemplateIsSeeded()
    {
        $src = file_get_contents(self::$root.'/application/seeds/Core_seeder.php');
        $this->assertStringContainsString("array('shop.digital_ready', 'Your download is ready: {{product}}'", $src,
            'the email half of the delivery notice ships as a seeded, editable template');
    }

    /* ---------------------------- source pins ---------------------------- */

    public function testTheContactFormDeliversIntoTheStaffInbox()
    {
        $src = file_get_contents(self::$root.'/application/controllers/Home.php');
        $this->assertStringContainsString("->inboxservice->deliver(", $src,
            'the contact form must land in Admin → Inbox');
        $this->assertStringContainsString("'contact:'", $src,
            'the contact row id is the dedupe source — one visitor message, one inbox row');
    }

    public function testCustomersComposeFromTheirDashboard()
    {
        $src = file_get_contents(self::$root.'/application/controllers/dashboard/Inbox.php');
        $this->assertStringContainsString('public function compose(', $src);
        $this->assertStringContainsString('public function send(', $src);
        $this->assertStringContainsString("method(true) !== 'POST'", $src, 'sending is POST-only');
        // One bucket per customer: a global bucket would let five sends from
        // anyone throttle the whole panel.
        $this->assertStringContainsString("scope('inbox_to_admin', (string) \$this->current_user->id)", $src);
        // The limiter counts success=0 rows only, so the volume limit is real
        // only if every send is recorded as a countable row.
        $this->assertStringContainsString("record(\$bucket, \$ip, false, 'INBOX_SENT'", $src);

        $routes = file_get_contents(self::$root.'/application/config/routes.php');
        $this->assertLessThan(strpos($routes, "dashboard/inbox/(:any)"),
            strpos($routes, "dashboard/inbox/compose"),
            'compose must be routed before the (:any) detail route, or it 404s');
    }

    public function testTheStaffReplyReachesTheCustomersDashboard()
    {
        $src = file_get_contents(self::$root.'/application/controllers/admin/Inbox.php');
        $this->assertStringContainsString('user_by_email(', $src,
            'the reply resolves the account behind the From address');
        $this->assertStringContainsString("deliver('USER'", $src,
            'a registered sender gets the reply in their dashboard inbox');
        $this->assertStringContainsString("'aireply:'", $src,
            'a double-submitted reply must not store twice');
    }

    public function testBroadcastingIsGatedOnItsOwnPermission()
    {
        $src = file_get_contents(self::$root.'/application/controllers/admin/Notifications.php');
        $this->assertStringContainsString("require_perm('notifications.send')", $src);
        $this->assertStringContainsString("method(true) !== 'POST'", $src, 'sending is POST-only');
        $this->assertStringContainsString('Audit_log_model', $src,
            'a write addressed to every user is audited');

        $seeder = file_get_contents(self::$root.'/application/seeds/Core_seeder.php');
        $this->assertStringContainsString("'notifications' => array('notifications.send')", $seeder);

        // No staff role carries the grant by default: the matrix section of
        // the seeder must not hand notifications.send to ADMIN or STAFF.
        preg_match('~function role_matrix\(\)\s*\{.*?\n    \}~s', $seeder, $m);
        $this->assertNotEmpty($m);
        $this->assertStringNotContainsString('notifications.send', $m[0],
            'broadcasting to every customer is the super admin\'s call by default');
    }

    /**
     * A scope name missing from RateLimiter::SCOPES silently shares the
     * sign-in budget — which is how the admin login counter used to collide
     * with customer logins. Every caller must have its own budget.
     */
    public function testEveryRateLimiterScopeCallerHasItsOwnBudget()
    {
        require_once self::$root.'/application/libraries/RateLimiter.php';
        $known = RateLimiter::SCOPES;

        $names = array();
        $dirs = array_merge(
            glob(self::$root.'/application/controllers/*.php'),
            glob(self::$root.'/application/controllers/*/*.php'),
            glob(self::$root.'/application/libraries/*.php')
        );
        foreach ($dirs as $file) {
            if (basename($file) === 'RateLimiter.php') continue;
            preg_match_all("~RateLimiter::scope\('([a-z_]+)'~", file_get_contents($file), $m);
            foreach ($m[1] as $name) $names[$name] = true;
        }
        $this->assertNotEmpty($names, 'the scan must find the real callers');

        foreach (array_keys($names) as $name) {
            $this->assertContains($name, $known,
                "'".$name."' throttles through RateLimiter::scope() but is not in SCOPES — "
                .'its counter is silently spending the sign-in budget');
        }

        // Called with a constant, so the scan above cannot see it.
        $this->assertContains('setup', $known, 'Setup::BUCKET needs its own budget too');
    }

    public function testTheNotificationsScreenIsWiredAndReachable()
    {
        $routes = file_get_contents(self::$root.'/application/config/routes.php');
        $this->assertStringContainsString("admin/notifications'] = 'admin/notifications/index'", $routes);
        $this->assertStringContainsString("admin/notifications/send'] = 'admin/notifications/send'", $routes);

        $nav = file_get_contents(self::$root.'/application/views/layouts/_app_context.php');
        $this->assertStringContainsString("array('admin/notifications'", $nav,
            'the super admin needs the screen in the sidebar');
        $this->assertStringContainsString("'notifications.send'", $nav,
            'the nav entry is gated on the same permission as the controller');
    }
}
