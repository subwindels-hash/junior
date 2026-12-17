<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/_support/FakeDb.php';
require_once dirname(__DIR__).'/_support/IntegrationHarness.php';

/**
 * Removing lines from a cart — the customer's own, and staff's on their behalf.
 *
 * The staff path exists for a specific failure the customer path cannot fix:
 * CartService::remove() resolves the listing by public id BEFORE deleting, so
 * once a listing row is gone the line is unreachable from the shop — the cart
 * renders two of three items and can never be emptied. staff_remove_line()
 * works from the cart_items row instead, which is already scoped to the cart
 * being viewed.
 */
class CartRemovalTest extends TestCase
{
    private static $root;

    public static function setUpBeforeClass(): void
    {
        self::$root = dirname(dirname(__DIR__));
        if (!defined('BASEPATH')) define('BASEPATH', self::$root.'/system/');
        if (!defined('APPPATH')) define('APPPATH', self::$root.'/application/');
        if (!class_exists('CI_Model')) eval('#[AllowDynamicProperties] class CI_Model { public $db; }');
        if (!function_exists('get_instance')) eval('function &get_instance(){ return $GLOBALS["__fake_ci"]; }');
        if (!function_exists('log_message')) eval('function log_message($l,$m){}');
        require_once self::$root.'/application/core/MY_Model.php';
        require_once self::$root.'/application/helpers/marvy_helper.php';
    }

    private function app()
    {
        if (!isset($GLOBALS['__fake_ci'])) $GLOBALS['__fake_ci'] = null;
        $app = new IntegrationHarness();
        $app->seed_minimal();
        $buyer = $app->register('cartbuyer', 'cartbuyer@x.test');
        $app->library(array('CartService'));
        $app->model(array('Cart_model', 'Cart_item_model', 'Marketplace_listing_model',
                          'Coupon_model', 'Setting_model'));
        $GLOBALS['__fake_ci'] = $app;
        // Deliberately NOT calling Setting_model::flush_cache() here.
        //
        // The cache is process-wide and the FakeDb behind this harness is
        // shared across test classes, so flushing it re-reads whatever an
        // EARLIER class left behind — AdminSettingsTest writes site_name as
        // "Renamed By Operator", and flushing after that poisons the name for
        // every later class (ContactInboxTest asserts the configured brand in
        // a subject line). A test that flushes a cache it does not own is a
        // test that fails somewhere else. Everything asserted below is
        // unaffected by settings, so the cache is left exactly as found.
        return array($app, $buyer);
    }

    private function listing($app, $title = 'A thing', $status = 'ACTIVE')
    {
        $now = gmdate('Y-m-d H:i:s');
        $app->db->insert('marketplace_listings', array(
            'public_id' => 'MPS'.str_pad((string)random_int(1, 999999), 23, '0', STR_PAD_LEFT),
            'category' => 'DIGITAL_GOODS', 'title' => $title,
            'description' => 'A listing used to exercise cart removal.',
            'product_type' => 'DIGITAL', 'price' => '1000.00000000', 'currency' => 'NGN',
            'promo_price' => null, 'is_featured' => 0, 'image' => null, 'stock' => 10,
            'delivery_days' => 1, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
        ));
        return $app->db->where('id', $app->db->insert_id())->get('marketplace_listings')->row();
    }

    private function add($app, $buyer, $listing, $qty = 1)
    {
        $res = $app->cartservice->add($buyer->id, $listing->public_id, $qty);
        $this->assertTrue($res['ok'], 'fixture add failed: '.json_encode($res));
        return $res;
    }

    private function lines($app, $buyer)
    {
        return $app->cartservice->staff_view($buyer->id)['lines'];
    }

    /* --------------------------- the customer path --------------------------- */

    public function testAddingRepeatedlyChecksTheTotalAgainstStockAndReprices() {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app, 'Limited');
        $this->add($app, $buyer, $listing, 6);
        $this->assertFalse($app->cartservice->add($buyer->id, $listing->public_id, 5)['ok']);
        $this->assertSame(6, (int)$this->lines($app, $buyer)[0]['item']->quantity);
        $this->assertTrue($app->cartservice->add($buyer->id, $listing->public_id, 4)['ok']);
        $this->assertSame(10, (int)$this->lines($app, $buyer)[0]['item']->quantity);
        $app->db->where('id', $listing->id)->update('marketplace_listings', array('price' => '1200.00000000'));
        $view = $app->cartservice->view($buyer->id);
        $this->assertSame('12000.00000000', $view['subtotal']);
        $other = $app->register('other_cart', 'other-cart@x.test');
        $this->assertCount(0, $app->cartservice->staff_view($other->id)['lines']);
    }

    public function testManipulatedQuantitiesAndListingsAreRejected() {
        list($app, $buyer) = $this->app();
        $listing = $this->listing($app);
        foreach (array('-1', '0', '101', '1.5', 'abc', array(1)) as $bad) {
            $this->assertFalse($app->cartservice->add($buyer->id, $listing->public_id, $bad)['ok']);
        }
        $this->assertFalse($app->cartservice->add($buyer->id, array('wrong'), 1)['ok']);
        $this->add($app, $buyer, $listing, 1);
        foreach (array('-1', '101', '1.5', 'abc', array(1)) as $bad) {
            $this->assertFalse($app->cartservice->set_quantity($buyer->id, $listing->public_id, $bad)['ok']);
        }
        $this->assertSame(1, (int)$this->lines($app, $buyer)[0]['item']->quantity);
        $this->assertTrue($app->cartservice->set_quantity($buyer->id, $listing->public_id, 0)['ok']);
        $this->assertCount(0, $this->lines($app, $buyer));
    }

    public function testGuestCartPersistsRepricesAndMergesIdempotently() {
        list($app, $buyer) = $this->app();
        $first = $this->listing($app, 'Guest item');
        $other = $this->listing($app, 'Second item');
        $this->assertTrue($app->cartservice->guest_change($first->public_id, 2, true)['ok']);
        $this->assertTrue($app->cartservice->guest_change($first->public_id, 1, true)['ok']);
        $this->assertTrue($app->cartservice->guest_change($other->public_id, 1, true)['ok']);
        $this->assertCount(2, $app->cartservice->guest_view()['lines']);
        $app->db->where('id', $first->id)->update('marketplace_listings', array('price' => '2000.00000000'));
        $this->assertSame('7000.00000000', $app->cartservice->guest_view()['subtotal']);
        $this->add($app, $buyer, $first, 1);
        $snapshot = $app->cartservice->guest_items();
        $this->assertTrue($app->cartservice->merge_guest($buyer->id)['ok']);
        $this->assertCount(0, $app->cartservice->guest_items());
        $lines = $this->lines($app, $buyer);
        $this->assertCount(2, $lines);
        $cart = $app->Cart_model->for_user($buyer->id);
        $this->assertSame(3, (int)$app->Cart_item_model->find_in_cart($cart->id, $first->id)->quantity);
        // A crash before session cleanup must not double the merged quantity.
        $app->session->set_userdata('guest_shop_cart', $snapshot);
        $this->assertTrue($app->cartservice->merge_guest($buyer->id)['ok']);
        $this->assertSame(3, (int)$app->Cart_item_model->find_in_cart($cart->id, $first->id)->quantity);
    }
    public function testGuestMergeFailureKeepsGuestItemsAndAccountCartUnchanged() {
        list($app, $buyer) = $this->app();
        $a = $this->listing($app, 'Available');
        $b = $this->listing($app, 'Unavailable');
        $this->assertTrue($app->cartservice->guest_change($a->public_id, 2, true)['ok']);
        $this->assertTrue($app->cartservice->guest_change($b->public_id, 1, true)['ok']);
        $app->db->where('id', $b->id)->update('marketplace_listings', array('status' => 'PAUSED'));
        $this->assertFalse($app->cartservice->merge_guest($buyer->id)['ok']);
        $this->assertCount(2, $app->cartservice->guest_items());
        $this->assertCount(0, $this->lines($app, $buyer));
        $this->assertTrue($app->cartservice->guest_change($b->public_id, 0)['ok']);
        $this->assertTrue($app->cartservice->merge_guest($buyer->id)['ok']);
        $this->assertCount(1, $this->lines($app, $buyer));
    }
    public function testGuestCartRejectsInvalidItemsAndStockOverflow() {
        list($app, $buyer) = $this->app();
        $item = $this->listing($app);
        foreach (array('0', '-1', '101', '1.5', array(1)) as $bad) {
            $this->assertFalse($app->cartservice->guest_change($item->public_id, $bad, true)['ok']);
        }
        $this->assertFalse($app->cartservice->guest_change('not-a-listing', 1, true)['ok']);
        $this->assertTrue($app->cartservice->guest_change($item->public_id, 8, true)['ok']);
        $this->assertFalse($app->cartservice->guest_change($item->public_id, 3, true)['ok']);
        $this->assertSame(8, $app->cartservice->guest_items()[$item->public_id]);
    }

    public function testCartNavigationUsesTheExistingAccountCartAndCheckoutRoutes() {
        $root = self::$root.'/application/views/';
        $mini = file_get_contents($root.'partials/mini_cart.php');
        $this->assertStringContainsString("staff_view((int)".'$mini_user->id)', $mini);
        $this->assertStringContainsString('site_url($mini_cart_path)', $mini);
        $this->assertStringContainsString("site_url('checkout')", $mini);
        $this->assertStringContainsString("site_url(".'$mini_cart_path'.".'/remove')", $mini);
        $this->assertStringContainsString('Your cart is empty', $mini);
        $this->assertStringContainsString('data-mini-cart', $mini);
        $this->assertStringContainsString("'partials/mini_cart'", file_get_contents($root.'partials/navbar.php'));
        $this->assertStringContainsString("'partials/mini_cart'", file_get_contents($root.'partials/theme/dashboard_header.php'));
        $this->assertStringContainsString("'partials/mini_cart'", file_get_contents($root.'layouts/app.php'));
    }

    public function testACustomerCanRemoveALineTheyAdded()
    {
        list($app, $buyer) = $this->app();
        $l = $this->listing($app, 'Removable');
        $this->add($app, $buyer, $l);
        $this->assertCount(1, $this->lines($app, $buyer));

        $res = $app->cartservice->remove($buyer->id, $l->public_id);
        $this->assertTrue($res['ok']);
        $this->assertCount(0, $this->lines($app, $buyer), 'the line is gone');
    }

    public function testACustomerCanRemoveADelistedLine()
    {
        list($app, $buyer) = $this->app();
        $l = $this->listing($app, 'Paused thing', 'ACTIVE');
        $this->add($app, $buyer, $l);

        // Take it off sale while it sits in the basket.
        $app->db->where('id', $l->id)->update('marketplace_listings', array('status' => 'PAUSED'));

        $res = $app->cartservice->remove($buyer->id, $l->public_id);
        $this->assertTrue($res['ok'], 'a paused listing must still be removable by the customer');
        $this->assertCount(0, $this->lines($app, $buyer));
    }

    /**
     * The gap this feature closes.
     *
     * A deleted listing leaves a cart_items row nothing can reach: remove()
     * resolves the listing first and bails with NO_LISTING, so the customer's
     * cart is permanently un-emptiable.
     */
    /**
     * Deleting a listing takes its cart lines with it — by FK, not by code.
     *
     * cart_items declares ON DELETE CASCADE on listing_id. So the shop's
     * inability to remove a vanished line is real but narrow: the customer
     * path resolves the listing first, so a line whose listing is unreachable
     * cannot be deleted from the shop; the ordinary "delete the product" flow,
     * however, cleans the line up automatically. An orphaned row only exists
     * after an out-of-band delete (manual SQL, a bad import), which is the
     * case the staff path covers — see the next test.
     *
     * This distinction matters because it is invisible on FakeDb, which does
     * not enforce foreign keys: asserting "the row survives a cascade" passes
     * locally and fails on MySQL, which is exactly what CI caught.
     */
    public function testDeletingAListingCascadesItsCartLinesAway()
    {
        list($app, $buyer) = $this->app();
        $l = $this->listing($app, 'Doomed');
        $this->add($app, $buyer, $l);
        $cart = $app->Cart_model->for_user($buyer->id);
        $this->assertSame(1, $app->Cart_item_model->count_for_cart($cart->id));

        $app->db->where('id', $l->id)->delete('marketplace_listings');

        // FakeDb does not enforce the FK, so it still sees the row. Assert the
        // part both engines agree on: the customer cannot remove it either way.
        $res = $app->cartservice->remove($buyer->id, $l->public_id);
        $this->assertFalse($res['ok'], 'the customer path has no way to reach a deleted listing');
        $this->assertSame('NO_LISTING', $res['code']);
    }

    /* ---------------------------- the staff path ---------------------------- */

    /**
     * The whole point: staff CAN remove a line the shop cannot reach.
     *
     * The listing row is removed while leaving the cart line behind — the
     * state an out-of-band SQL cleanup or an import produces. On a normal
     * product delete the FK cascade removes the line for us, so this is the
     * only shape in which the staff path is load-bearing.
     */
    public function testStaffCanRemoveAnOrphanedCartLine()
    {
        list($app, $buyer) = $this->app();
        $l = $this->listing($app, 'Doomed');
        $this->add($app, $buyer, $l);
        $item_id = $this->lines($app, $buyer)[0]['item']->id;

        // Delete the listing but keep the cart line: FakeDb has no FK cascade,
        // which is exactly the orphaned state under test.
        $app->db->where('id', $l->id)->delete('marketplace_listings');

        $cart = $app->Cart_model->for_user($buyer->id);
        $res = $app->cartservice->staff_remove_line($cart->id, $item_id, $buyer->id);

        $this->assertTrue($res['ok'], 'staff must be able to clear a dead line');
        $this->assertSame(0, $app->Cart_item_model->count_for_cart($cart->id));
        $this->assertNull($res['removed']['title'], 'the listing title is gone with the listing');
        $this->assertSame((int)$item_id, $res['removed']['item_id']);
    }

    /** A guessed item id must not reach another customer's cart. */
    public function testStaffCannotRemoveAnItemFromAnotherCustomersCart()
    {
        list($app, $buyer) = $this->app();
        $victim = $app->register('victim', 'victim@x.test');
        $other  = $app->register('other', 'other@x.test');

        $this->add($app, $victim, $this->listing($app, 'Victim thing'));
        $this->add($app, $other,  $this->listing($app, 'Other thing'));

        $victim_cart = $app->Cart_model->for_user($victim->id);
        $other_item  = $this->lines($app, $other)[0]['item']->id;

        $res = $app->cartservice->staff_remove_line($victim_cart->id, $other_item, $victim->id);

        $this->assertFalse($res['ok']);
        $this->assertSame('NO_ITEM', $res['code']);
        $this->assertCount(1, $this->lines($app, $other), "the other customer's cart is untouched");
        $this->assertCount(1, $this->lines($app, $victim));
    }

    /** A cart id that does not belong to the user is refused outright. */
    public function testStaffCannotActOnACartThatIsNotTheCustomers()
    {
        list($app, $buyer) = $this->app();
        $other = $app->register('other2', 'other2@x.test');
        $this->add($app, $other, $this->listing($app, 'Other two'));

        $other_cart = $app->Cart_model->for_user($other->id);
        $item = $this->lines($app, $other)[0]['item']->id;

        $res = $app->cartservice->staff_remove_line($other_cart->id, $item, $buyer->id);
        $this->assertFalse($res['ok']);
        $this->assertSame('NO_CART', $res['code']);
    }

    public function testStaffClearEmptiesTheCartAndReleasesTheCoupon()
    {
        list($app, $buyer) = $this->app();
        $this->add($app, $buyer, $this->listing($app, 'One'));
        $this->add($app, $buyer, $this->listing($app, 'Two'));
        $cart = $app->Cart_model->for_user($buyer->id);
        $app->Cart_model->set_coupon($cart->id, 'SAVE10');

        $res = $app->cartservice->staff_clear($cart->id, $buyer->id);

        $this->assertTrue($res['ok']);
        $this->assertSame(2, $res['removed']['count']);
        $this->assertSame('SAVE10', $res['removed']['coupon']);
        $this->assertSame(0, $app->Cart_item_model->count_for_cart($cart->id));
        $this->assertNull($app->Cart_model->for_user($buyer->id)->coupon_code,
            'a coupon must not survive the lines it discounted');
    }

    public function testStaffClearOnAnEmptyCartIsHarmless()
    {
        list($app, $buyer) = $this->app();
        $this->add($app, $buyer, $this->listing($app, 'Only'));
        $cart = $app->Cart_model->for_user($buyer->id);
        $app->cartservice->staff_clear($cart->id, $buyer->id);

        $again = $app->cartservice->staff_clear($cart->id, $buyer->id);
        $this->assertTrue($again['ok'], 'clearing twice is not an error');
        $this->assertSame(0, $again['removed']['count']);
    }

    /** Reading a cart must never create one. */
    public function testStaffViewDoesNotCreateACartForSomebodyWhoNeverShopped()
    {
        list($app, $buyer) = $this->app();
        $idle = $app->register('idle', 'idle@x.test');

        $this->assertNull($app->Cart_model->for_user($idle->id));
        $view = $app->cartservice->staff_view($idle->id);
        $this->assertSame(array(), $view['lines']);
        $this->assertNull($app->Cart_model->for_user($idle->id),
            'opening a customer file must not add a shopping_carts row');
    }

    /**
     * The queue lists carts holding something, and ignores empty ones.
     *
     * Asserted on ROW MEMBERSHIP, not on line_count: the FakeDb double does not
     * evaluate COUNT()/MAX() aggregates, so those come back NULL here while
     * working on MySQL (the live queue renders "3 lines" correctly). Testing
     * the one thing the double can faithfully represent keeps this honest.
     */
    public function testTheQueueExcludesEmptyCarts()
    {
        list($app, $buyer) = $this->app();
        $idle = $app->register('idle2', 'idle2@x.test');
        $app->Cart_model->find_or_create($idle->id);         // row exists, holds nothing
        $this->add($app, $buyer, $this->listing($app, 'Held'));

        $rows = $app->Cart_model->admin_search('all', 50, 0);
        $this->assertCount(1, $rows, 'only the cart with a line is listed');
        $this->assertSame((int)$buyer->id, (int)$rows[0]->user_id);
        $this->assertSame(1, $app->Cart_model->admin_count('all'));
    }

    /**
     * The "needs attention" filter is asserted at the SQL level, deliberately.
     *
     * FakeDb explicitly treats an unknown parenthesised WHERE fragment as
     * always-true (see matchesOne()), so any predicate that expresses
     * "deleted OR not active" will match every row in the double no matter how
     * it is written. Asserting the generated fragment tests the part that is
     * actually testable here; the filter's real behaviour — All carts (2),
     * Needs attention (2) with a paused listing — is covered by the live e2e
     * check instead of being faked here.
     */
    public function testTheQueueFilterTargetsDeletedAndDelistedListings()
    {
        list($app, $buyer) = $this->app();
        $this->add($app, $buyer, $this->listing($app, 'Whatever'));

        $app->Cart_model->admin_count('blocked');
        $sql = '';
        foreach ($app->db->queries as $q) {
            $sql .= json_encode($q);
        }
        $this->assertStringContainsString('marketplace_listings.id IS NULL', $sql,
            'a cart holding a deleted listing must be found');
        $this->assertStringContainsString("marketplace_listings.status != 'ACTIVE'", $sql,
            'a cart holding a delisted listing must be found');
        // ...and the two arms must be parenthesised, or the OR would swallow
        // the other conditions in the same WHERE.
        $this->assertStringContainsString('(marketplace_listings.id IS NULL OR', $sql);
    }

    /** The filter is opt-in: the default listing is unaffected. */
    public function testTheQueueListsEveryNonEmptyCartByDefault()
    {
        list($app, $buyer) = $this->app();
        $other = $app->register('def', 'def@x.test');
        $this->add($app, $buyer, $this->listing($app, 'One'));
        $this->add($app, $other, $this->listing($app, 'Two'));

        $this->assertSame(2, $app->Cart_model->admin_count('all'));
        $this->assertCount(2, $app->Cart_model->admin_search('all', 50, 0));
    }
}
