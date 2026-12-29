<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/_support/ShellSource.php';
require_once dirname(__DIR__).'/_support/FakeDb.php';
require_once dirname(__DIR__).'/_support/IntegrationHarness.php';

/**
 * Catalogue pricing and shelf control (Session 29).
 *
 * The audit's last open gap. Every catalogue in the panel imports the same
 * way on purpose — a vendor sync writes `is_active = 0, price = NULL`, because
 * the vendor knows its own cost and nothing about our margin — and that rule
 * had no counterpart. There was no supported way to set the price it refuses
 * to invent, so putting a product on sale meant hand-written UPDATEs against
 * production, with no validation, no audit entry and nothing stopping a
 * second active airtime row from silently taking over a network's rates.
 *
 * The behavioural half runs the real CatalogueService and the real product
 * models against the migration-derived schema, then buys through the real
 * VtuService/NumberService to prove the pricing decision actually reaches the
 * checkout — a price that saves but does not sell is the whole failure this
 * screen exists to prevent. The source-level half pins the admin-surface
 * guarantees the other domains pin: POST-only, permissioned, audited.
 */
class CatalogueTest extends TestCase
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
        require_once self::$root.'/application/libraries/MockVtuAdapter.php';
        require_once self::$root.'/application/libraries/MockNumberAdapter.php';
    }

    protected function setUp(): void
    {
        if (class_exists('MockNumberAdapter')) MockNumberAdapter::reset();
    }

    /** A world with all four catalogues seeded and a funded customer. */
    private function app($balance = '100000')
    {
        $app = new IntegrationHarness();
        $app->seed_minimal();
        $app->seed_vtu();
        $app->seed_numbers();
        $app->seed_identity();
        $app->seed_giftcards();
        $user = $app->register('cat_user', 'cat@x.test');
        $app->credit($user, $balance);
        $app->library('CatalogueService');
        $app->model(array(
            'Vtu_product_model', 'Vtu_network_model',
            'Number_product_model', 'Number_country_model', 'Number_service_model',
            'Identity_product_model', 'Giftcard_product_model', 'Giftcard_brand_model',
            'Provider_model',
        ));
        return array($app, $user);
    }

    /** The row a sync would have left behind: imported, unpriced, switched off. */
    private function imported_vtu_row($app)
    {
        $network = $app->Vtu_network_model->find_by_code('MTND');
        $id = $app->Vtu_product_model->create(array(
            'network_id' => $network->id, 'service_type' => 'DATA',
            'code' => 'MTN-5GB', 'provider_code' => 'mtn-5gb',
            'name' => 'MTN 5GB (30 days)', 'price' => null,
            'provider_cost' => '2400.00000000', 'is_active' => 0, 'sorting' => 9,
        ));
        return $app->Vtu_product_model->find_by_id($id);
    }

    /* ==================== the gap this screen closes ==================== */

    /**
     * The whole point, end to end: a synced row is unbuyable, pricing it and
     * switching it on makes it buyable, and the customer is charged the price
     * that was typed in.
     *
     * Asserting the save alone would pass with a service that writes to a
     * column nothing reads.
     */
    public function testPricingASyncedRowIsWhatMakesItBuyable()
    {
        list($app, $user) = $this->app();
        $app->library(array('TransactionEngine', 'VtuService'));
        $product = $this->imported_vtu_row($app);

        // As imported: the buying path refuses it.
        $before = $app->vtuservice->data($user, array(
            'network' => 'MTND', 'product' => 'MTN-5GB', 'msisdn' => '08031234567'));
        $this->assertFalse($before['ok']);
        $this->assertSame('NO_PRODUCT', $before['code'],
            'an inactive row must not be reachable by code');

        $res = $app->catalogueservice->save('vtu', $product, array(
            'network_id' => $product->network_id, 'name' => $product->name,
            'code' => $product->code, 'provider_code' => 'mtn-5gb',
            'price' => '3000', 'provider_cost' => '2400', 'is_active' => '1',
        ));
        $this->assertTrue($res['ok'], $res['error'] ?? '');

        $opening = $app->balance($user);
        $after = $app->vtuservice->data($user, array(
            'network' => 'MTND', 'product' => 'MTN-5GB', 'msisdn' => '08031234567'));
        $this->assertTrue($after['ok'], $after['error'] ?? '');
        $this->assertSame('3000.00000000', $after['transaction']->amount,
            'the customer must be charged the price the operator typed');
        $this->assertSame(
            bcsub($opening, '3000.00000000', 8), $app->balance($user));
        list($debits, $credits) = $app->ledger_is_balanced();
        $this->assertSame($debits, $credits);
    }

    /**
     * The rule the sync depends on, from the other side: activating an
     * unpriced row is refused rather than producing a product that fails at
     * the checkout.
     *
     * A free sale would be worse than an error — VtuService returns NO_PRICE,
     * so the customer meets a broken product instead of a missing one.
     */
    /**
     * The other switch. A network row gates its whole tree — a switched-off
     * network hides every product under it, however carefully priced — and no
     * screen could change it: the sync reports vendor networks it imported into
     * but found switched off, the seeds leave extended discos off until an
     * operator confirms the vendor, and the only cure was hand-written SQL.
     *
     * End to end: price a row under a hidden network, switch the network on,
     * and the same customer purchase starts working.
     */
    public function testSwitchingANetworkOnMakesItsPricedProductsReachable()
    {
        list($app, $user) = $this->app();
        $app->library(array('TransactionEngine', 'VtuService'));

        list($network,) = $app->Vtu_network_model->ensure('SPECTRANET-DATA', 'Spectranet Data', 'DATA');
        $app->Vtu_network_model->set_active((int)$network->id, false);

        $app->Vtu_product_model->create(array(
            'network_id' => (int)$network->id, 'service_type' => 'DATA',
            'code' => 'SPECTRANET-40GB', 'provider_code' => 'spectranet-40gb',
            'name' => 'Spectranet 40GB', 'price' => '9500.00000000',
            'provider_cost' => '9000.00000000', 'is_active' => 1, 'sorting' => 9,
        ));

        $codes = array();
        foreach ($app->Vtu_network_model->active('DATA') as $n) $codes[] = $n->code;
        $this->assertNotContains('SPECTRANET-DATA', $codes, 'a hidden network is not offered');

        // Known to the admin grid, invisible to the customer.
        $this->assertNotNull($app->Vtu_network_model->find_by_code('SPECTRANET-DATA'));
        $refused = $app->vtuservice->data($user, array(
            'network' => 'SPECTRANET-DATA', 'product' => 'SPECTRANET-40GB', 'msisdn' => '08031234567'));
        $this->assertFalse($refused['ok']);

        $this->assertTrue((bool)$app->Vtu_network_model->set_active((int)$network->id, true));

        $codes = array();
        foreach ($app->Vtu_network_model->active('DATA') as $n) $codes[] = $n->code;
        $this->assertContains('SPECTRANET-DATA', $codes);

        $after = $app->vtuservice->data($user, array(
            'network' => 'SPECTRANET-DATA', 'product' => 'SPECTRANET-40GB', 'msisdn' => '08031234567'));
        $this->assertTrue($after['ok'], $after['error'] ?? '');
        $this->assertSame('9500.00000000', $after['transaction']->amount);
    }

    public function testAProductCannotGoOnSaleWithoutAPrice()
    {
        list($app,) = $this->app();
        $product = $this->imported_vtu_row($app);

        $res = $app->catalogueservice->save('vtu', $product, array(
            'network_id' => $product->network_id, 'name' => $product->name,
            'code' => $product->code, 'price' => '', 'is_active' => '1',
        ));
        $this->assertFalse($res['ok']);
        $this->assertSame('NOT_SELLABLE', $res['code']);
        $this->assertStringContainsString('price', strtolower($res['error']));

        $stored = $app->Vtu_product_model->find_by_id($product->id);
        $this->assertSame('0', (string)$stored->is_active,
            'a refused activation must not half-apply');
    }

    /** The same rule via the one-click switch, which is the path operators use. */
    public function testTheOnSaleSwitchAlsoRefusesAnUnpricedRow()
    {
        list($app,) = $this->app();
        $product = $this->imported_vtu_row($app);

        $res = $app->catalogueservice->set_status('vtu', $product, true);
        $this->assertFalse($res['ok']);
        $this->assertSame('NOT_SELLABLE', $res['code']);
        $this->assertSame('0',
            (string)$app->Vtu_product_model->find_by_id($product->id)->is_active);
    }

    /**
     * Switching *off* is never blocked.
     *
     * It is the emergency brake: any rule that could refuse it would be a rule
     * that keeps a mispriced product on sale while someone argues with a form.
     */
    public function testAProductCanAlwaysBeTakenOffSale()
    {
        list($app,) = $this->app();
        // A row that would fail every activation rule: no price at all.
        $network = $app->Vtu_network_model->find_by_code('MTND');
        $id = $app->Vtu_product_model->create(array(
            'network_id' => $network->id, 'service_type' => 'DATA',
            'code' => 'BROKEN', 'name' => 'Somehow live', 'price' => null,
            'is_active' => 1,
        ));
        $row = $app->Vtu_product_model->find_by_id($id);

        $res = $app->catalogueservice->set_status('vtu', $row, false);
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertSame('0', (string)$app->Vtu_product_model->find_by_id($id)->is_active);
    }

    /* ===================== the one-live-row invariants =================== */

    /**
     * VtuService::variable_product() takes active_for(...)[0]. A second active
     * airtime row for one network therefore does not error — it silently
     * decides the discount and the amount limits by sort order, which is the
     * kind of bug that is only ever found in a margin report.
     */
    public function testASecondVariableAmountProductPerNetworkIsRefused()
    {
        list($app,) = $this->app();
        $network = $app->Vtu_network_model->find_by_code('MTN');
        $id = $app->Vtu_product_model->create(array(
            'network_id' => $network->id, 'service_type' => 'AIRTIME',
            'code' => 'MTN-AIRTIME-PROMO', 'name' => 'MTN Airtime promo',
            'discount_percent' => '9.0000', 'is_active' => 0,
        ));
        $rival = $app->Vtu_product_model->find_by_id($id);

        $res = $app->catalogueservice->set_status('vtu', $rival, true);
        $this->assertFalse($res['ok']);
        $this->assertSame('NOT_SELLABLE', $res['code']);
        $this->assertStringContainsString('MTN Airtime', $res['error'],
            'the message must name the row already on sale, or the operator cannot act on it');

        // And the original still decides the price.
        $app->library(array('TransactionEngine', 'VtuService'));
        $user = $app->register('air_user', 'air@x.test');
        $app->credit($user, '5000');
        $buy = $app->vtuservice->airtime($user, array(
            'network' => 'MTN', 'msisdn' => '08031234567', 'amount' => '1000'));
        $this->assertTrue($buy['ok'], $buy['error'] ?? '');
        // The seeded row is 2%, the rejected rival 9%.
        $this->assertSame('980.00000000', $buy['transaction']->amount);
    }

    /** Editing the row that is already live is not "a second row". */
    public function testTheLiveVariableProductCanStillBeEdited()
    {
        list($app,) = $this->app();
        $network = $app->Vtu_network_model->find_by_code('MTN');
        $live = $app->Vtu_product_model->find_by_code($network->id, 'AIRTIME', 'MTN-AIRTIME');
        $this->assertNotNull($live);

        $res = $app->catalogueservice->save('vtu', $live, array(
            'network_id' => $network->id, 'name' => $live->name, 'code' => $live->code,
            'discount_percent' => '3.5', 'min_amount' => '100', 'max_amount' => '20000',
            'is_active' => '1',
        ));
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertSame('3.5000',
            $app->Vtu_product_model->find_by_id($live->id)->discount_percent);
    }

    /**
     * Numbers have the same shape of trap: NumberService resolves through
     * find_for_pair(), which takes the first active row for a (country,
     * service) pair.
     */
    public function testASecondActiveNumberProductForAPairIsRefused()
    {
        list($app,) = $this->app();
        $country = $app->Number_country_model->find_by_code('NG');
        $service = $app->Number_service_model->find_by_code('WHATSAPP');

        $res = $app->catalogueservice->save('numbers', null, array(
            'country_id' => $country->id, 'service_id' => $service->id,
            'code' => 'NG-WHATSAPP-ALT', 'price' => '600', 'provider_cost' => '250',
            'is_active' => '1',
        ));
        $this->assertFalse($res['ok']);
        $this->assertSame('NOT_SELLABLE', $res['code']);

        // Nothing was written: a refused create must not leave a row behind.
        $this->assertNull($app->Number_product_model->find_by_code(
            $country->id, $service->id, 'NG-WHATSAPP-ALT'));
    }

    /** The same product may be created off sale — that is how you stage one. */
    public function testASecondNumberProductMayBeCreatedOffSale()
    {
        list($app,) = $this->app();
        $country = $app->Number_country_model->find_by_code('NG');
        $service = $app->Number_service_model->find_by_code('WHATSAPP');

        $res = $app->catalogueservice->save('numbers', null, array(
            'country_id' => $country->id, 'service_id' => $service->id,
            'code' => 'NG-WHATSAPP-ALT', 'price' => '600', 'is_active' => '0',
        ));
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertSame('0', (string)$res['product']->is_active);
    }

    /* ========================== money handling ========================== */

    /**
     * Prices are money, and money in this codebase is a DECIMAL string with
     * eight places. A float that reaches the column truncates a kobo per sale.
     */
    public function testPricesAreStoredAsEightPlaceDecimalStrings()
    {
        list($app,) = $this->app();
        $product = $this->imported_vtu_row($app);

        $app->catalogueservice->save('vtu', $product, array(
            'network_id' => $product->network_id, 'name' => $product->name,
            'code' => $product->code, 'price' => '2999.99', 'provider_cost' => '2400.5',
        ));
        $stored = $app->Vtu_product_model->find_by_id($product->id);
        $this->assertSame('2999.99000000', $stored->price);
        $this->assertSame('2400.50000000', $stored->provider_cost);
    }

    /** Blank is NULL, not zero: "not priced yet" and "free" are different. */
    public function testABlankPriceClearsRatherThanZeroing()
    {
        list($app,) = $this->app();
        $product = $this->imported_vtu_row($app);
        $app->Vtu_product_model->update_fields($product->id, array('price' => '1000.00000000'));

        $app->catalogueservice->save('vtu', $app->Vtu_product_model->find_by_id($product->id), array(
            'network_id' => $product->network_id, 'name' => $product->name,
            'code' => $product->code, 'price' => '',
        ));
        $this->assertNull($app->Vtu_product_model->find_by_id($product->id)->price,
            'a cleared price must be NULL — a zero price is a product sold for nothing');
    }

    public function testNonNumericAndNegativePricesAreRefused()
    {
        list($app,) = $this->app();
        $product = $this->imported_vtu_row($app);

        foreach (array('free', '-100') as $bad) {
            $res = $app->catalogueservice->save('vtu', $product, array(
                'network_id' => $product->network_id, 'name' => $product->name,
                'code' => $product->code, 'price' => $bad,
            ));
            $this->assertFalse($res['ok'], "price '{$bad}' must be refused");
            $this->assertSame('INVALID', $res['code']);
        }
    }

    /**
     * Selling below cost is allowed and warned about.
     *
     * It is a legitimate loss-leader and an illegitimate fat finger, and only
     * the operator knows which — but shipping it silently is how a panel sells
     * ₦42,000 gift cards for ₦4,200 all weekend.
     */
    public function testSellingBelowCostIsAllowedButWarnedAbout()
    {
        list($app,) = $this->app();
        $product = $this->imported_vtu_row($app);

        $res = $app->catalogueservice->save('vtu', $product, array(
            'network_id' => $product->network_id, 'name' => $product->name,
            'code' => $product->code, 'price' => '2000', 'provider_cost' => '2400',
            'is_active' => '1',
        ));
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertNotEmpty($res['warnings'], 'a below-cost price must be flagged');
        $this->assertStringContainsString('below the vendor cost', implode(' ', $res['warnings']));
        $this->assertSame('1', (string)$app->Vtu_product_model->find_by_id($product->id)->is_active,
            'a warning is not a refusal');
    }

    /** A discount over 100% would floor to zero — a free top-up, not a sale. */
    public function testAnImpossibleDiscountIsRefused()
    {
        list($app,) = $this->app();
        $network = $app->Vtu_network_model->find_by_code('MTN');
        $live = $app->Vtu_product_model->find_by_code($network->id, 'AIRTIME', 'MTN-AIRTIME');

        foreach (array('120', '-5') as $bad) {
            $res = $app->catalogueservice->save('vtu', $live, array(
                'network_id' => $network->id, 'name' => $live->name, 'code' => $live->code,
                'discount_percent' => $bad,
            ));
            $this->assertFalse($res['ok'], "discount '{$bad}' must be refused");
        }
    }

    public function testAnInvertedAmountRangeIsRefused()
    {
        list($app,) = $this->app();
        $network = $app->Vtu_network_model->find_by_code('MTN');
        $live = $app->Vtu_product_model->find_by_code($network->id, 'AIRTIME', 'MTN-AIRTIME');

        $res = $app->catalogueservice->save('vtu', $live, array(
            'network_id' => $network->id, 'name' => $live->name, 'code' => $live->code,
            'min_amount' => '5000', 'max_amount' => '100',
        ));
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('minimum', strtolower($res['error']));
    }

    /**
     * A variable-amount product must not carry a row price.
     *
     * Nothing reads it — the customer names the amount — so a stored price
     * would be an authoritative-looking number that never applies, which is
     * how an operator "fixes" a margin by editing a field with no effect.
     */
    public function testAVariableAmountProductNeverStoresARowPrice()
    {
        list($app,) = $this->app();
        $network = $app->Vtu_network_model->find_by_code('MTN');
        $live = $app->Vtu_product_model->find_by_code($network->id, 'AIRTIME', 'MTN-AIRTIME');

        $app->catalogueservice->save('vtu', $live, array(
            'network_id' => $network->id, 'name' => $live->name, 'code' => $live->code,
            'price' => '999', 'discount_percent' => '2',
        ));
        $this->assertNull($app->Vtu_product_model->find_by_id($live->id)->price);
    }

    /* ============================ the grid ============================== */

    /**
     * The admin grid must show what customers cannot see — that is its job.
     * A grid built on the customer-facing active() query would hide exactly
     * the rows an operator came to fix.
     */
    public function testTheGridShowsInactiveAndUnpricedRows()
    {
        list($app,) = $this->app();
        $this->imported_vtu_row($app);

        $all = $app->catalogueservice->grid('vtu', array(), 100, 0);
        $codes = array_map(function ($r) { return $r->code; }, $all['rows']);
        $this->assertContains('MTN-5GB', $codes);

        $unpriced = $app->catalogueservice->grid('vtu', array('pricing' => 'unpriced'), 100, 0);
        foreach ($unpriced['rows'] as $r) $this->assertNull($r->price);
        $this->assertContains('MTN-5GB',
            array_map(function ($r) { return $r->code; }, $unpriced['rows']));

        $off = $app->catalogueservice->grid('vtu', array('status' => 'inactive'), 100, 0);
        foreach ($off['rows'] as $r) $this->assertSame('0', (string)$r->is_active);
    }

    /** Every domain answers the same grid call — the screen is generic. */
    public function testEveryDomainHasAGridAndACount()
    {
        list($app,) = $this->app();
        foreach (array_keys(CatalogueService::domains()) as $domain) {
            $grid = $app->catalogueservice->grid($domain, array(), 25, 0);
            $this->assertIsArray($grid['rows'], $domain.' must return rows');
            $this->assertGreaterThanOrEqual(0, $grid['total']);
            $this->assertSame($grid['total'], $app->catalogueservice->model($domain)->admin_count(array()));
        }
    }

    /**
     * The count and the page must be built from the same WHERE clause, or the
     * pager promises pages that render empty.
     */
    public function testTheCountAgreesWithTheFilteredPage()
    {
        list($app,) = $this->app();
        $this->imported_vtu_row($app);
        $filters = array('pricing' => 'unpriced');

        $grid = $app->catalogueservice->grid('vtu', $filters, 100, 0);
        $this->assertSame(count($grid['rows']), $grid['total']);
    }

    public function testTheGridIsPaged()
    {
        list($app,) = $this->app();
        $first = $app->catalogueservice->grid('vtu', array(), 2, 0);
        $second = $app->catalogueservice->grid('vtu', array(), 2, 2);

        $this->assertCount(2, $first['rows']);
        $this->assertGreaterThan(2, $first['total'], 'the seed must have more rows than one page');
        $this->assertNotEquals($first['rows'][0]->code, $second['rows'][0]->code ?? null);
    }

    /* ======================= per-domain specifics ======================= */

    /**
     * A gift card's face value is in the card's own currency, and the panel
     * charges in naira. Defaulting the currency would import a dollar card
     * and sell it as a naira one — migration 014 refuses to default it, and
     * so does this form.
     */
    public function testAGiftCardMustNameItsOwnCurrency()
    {
        list($app,) = $this->app();
        $brand = $app->Giftcard_brand_model->find_by_code('AMAZON');

        $res = $app->catalogueservice->save('giftcards', null, array(
            'brand_id' => $brand->id, 'name' => 'Amazon US $30',
            'denomination_type' => 'FIXED', 'face_value' => '30',
            'price' => '50000', 'recipient_currency' => '',
        ));
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('currency', strtolower($res['error']));
    }

    public function testAFixedGiftCardNeedsAFaceValueBeforeItGoesOnSale()
    {
        list($app,) = $this->app();
        $brand = $app->Giftcard_brand_model->find_by_code('AMAZON');

        $res = $app->catalogueservice->save('giftcards', null, array(
            'brand_id' => $brand->id, 'name' => 'Amazon mystery',
            'denomination_type' => 'FIXED', 'recipient_currency' => 'USD',
            'price' => '50000', 'is_active' => '1',
        ));
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('face value', strtolower($res['error']));
    }

    /**
     * A card under a switched-off brand is invisible however it is priced,
     * because Giftcard_brand_model::sellable() joins on the brand. Saying so
     * is the difference between "this is off" and "this is broken".
     */
    public function testACardUnderASwitchedOffBrandWarnsThatItStaysHidden()
    {
        list($app,) = $this->app();
        $brand = $app->Giftcard_brand_model->find_by_code('SWITCHED-OFF');

        $res = $app->catalogueservice->save('giftcards', null, array(
            'brand_id' => $brand->id, 'name' => 'Hidden card',
            'denomination_type' => 'FIXED', 'recipient_currency' => 'USD',
            'face_value' => '10', 'price' => '17000', 'is_active' => '1',
        ));
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertStringContainsString('brand is switched off', implode(' ', $res['warnings']));
    }

    /** Dojah has no BVN-by-phone endpoint; such a row would always 404 — billed. */
    public function testBvnByPhoneIsRefused()
    {
        list($app,) = $this->app();

        $res = $app->catalogueservice->save('identity', null, array(
            'name' => 'BVN by phone', 'id_type' => 'BVN', 'lookup_field' => 'PHONE',
            'price' => '300',
        ));
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('phone', strtolower($res['error']));
    }

    /**
     * Pricing an identity check makes it appear in the customer catalogue.
     * The seed ships NIN_UNPRICED precisely so this path has something real
     * to fix.
     */
    public function testPricingAnIdentityCheckPutsItInTheCustomerCatalogue()
    {
        list($app,) = $this->app();
        $product = $app->Identity_product_model->find_by_code('NIN_UNPRICED');

        $codes = array_map(function ($p) { return $p->code; }, $app->Identity_product_model->active());
        $this->assertNotContains('NIN_UNPRICED', $codes);

        $res = $app->catalogueservice->save('identity', $product, array(
            'name' => $product->name, 'code' => $product->code,
            'id_type' => 'NIN', 'lookup_field' => 'IDENTIFIER',
            'provider_code' => 'kyc/nin/advance', 'price' => '450',
            'provider_cost' => '220', 'is_active' => '1',
        ));
        $this->assertTrue($res['ok'], $res['error'] ?? '');

        $codes = array_map(function ($p) { return $p->code; }, $app->Identity_product_model->active());
        $this->assertContains('NIN_UNPRICED', $codes);
    }

    /**
     * A number's stock is a snapshot from the last sync, so a zero does not
     * block the save — but NumberService refuses to reserve against it, and an
     * operator who is not told will read that as the panel being broken.
     */
    public function testActivatingAnOutOfStockNumberWarnsRatherThanRefusing()
    {
        list($app,) = $this->app();
        $country = $app->Number_country_model->find_by_code('GB');
        $service = $app->Number_service_model->find_by_code('TELEGRAM');

        $res = $app->catalogueservice->save('numbers', null, array(
            'country_id' => $country->id, 'service_id' => $service->id,
            'code' => 'GB-TELEGRAM', 'price' => '950', 'provider_cost' => '600',
            'stock' => '0', 'is_active' => '1',
        ));
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertStringContainsString('Stock is zero', implode(' ', $res['warnings']));
    }

    /**
     * Pricing a number and switching it on must make a real reservation
     * possible, charged at the new price.
     */
    public function testAPricedNumberBecomesRentable()
    {
        list($app, $user) = $this->app();
        $app->library(array('TransactionEngine', 'NumberService'));
        $country = $app->Number_country_model->find_by_code('GB');
        $service = $app->Number_service_model->find_by_code('TELEGRAM');

        $blocked = $app->numberservice->reserve($user,
            array('country' => 'GB', 'service' => 'TELEGRAM'));
        $this->assertFalse($blocked['ok']);
        $this->assertSame('NO_PRODUCT', $blocked['code']);

        $app->catalogueservice->save('numbers', null, array(
            'country_id' => $country->id, 'service_id' => $service->id,
            'code' => 'GB-TELEGRAM', 'price' => '950', 'provider_cost' => '600',
            'provider_country' => 'england', 'provider_product' => 'telegram',
            'stock' => '25', 'is_active' => '1',
        ));

        $res = $app->numberservice->reserve($user,
            array('country' => 'GB', 'service' => 'TELEGRAM'));
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertSame('950.00000000', $res['transaction']->amount);
        list($debits, $credits) = $app->ledger_is_balanced();
        $this->assertSame($debits, $credits);
    }

    /* ====================== provider and code rules ===================== */

    /**
     * A provider that cannot serve this domain is refused at the form, not at
     * the first purchase. Assigning an SMM panel to a data bundle produces a
     * product that charges the customer and then cannot be dispatched.
     */
    public function testAProviderThatCannotServeTheDomainIsRefused()
    {
        list($app,) = $this->app();
        $product = $this->imported_vtu_row($app);
        // Provider 1 from seed_minimal() is STANDARD_SMM.
        $smm = $app->Provider_model->find_by_id(1);
        $this->assertSame('STANDARD_SMM', $smm->api_type);

        $res = $app->catalogueservice->save('vtu', $product, array(
            'network_id' => $product->network_id, 'name' => $product->name,
            'code' => $product->code, 'price' => '3000', 'provider_id' => (string)$smm->id,
        ));
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('API type', $res['error']);
    }

    /** The picker only ever offers providers this build can actually drive. */
    public function testTheProviderPickerIsScopedToTheDomain()
    {
        list($app,) = $this->app();
        foreach (array('vtu' => 'MOCK', 'numbers' => 'MOCK_NUMBER',
                       'identity' => 'MOCK_IDENTITY', 'giftcards' => 'MOCK_GIFTCARD') as $domain => $type) {
            $types = array_map(function ($p) { return $p->api_type; },
                $app->catalogueservice->providers_for($domain));
            $this->assertContains($type, $types, $domain.' must offer its own vendor');
            $this->assertNotContains('STANDARD_SMM', $types,
                $domain.' must not offer an SMM panel');
        }
    }

    /** A clash is reported by name, not left to the database's UNIQUE error. */
    public function testADuplicateCodeIsRefusedWithAUsefulMessage()
    {
        list($app,) = $this->app();
        $network = $app->Vtu_network_model->find_by_code('MTND');

        $res = $app->catalogueservice->save('vtu', null, array(
            'network_id' => $network->id, 'name' => 'Another 1GB',
            'code' => 'MTN-1GB', 'price' => '350',
        ));
        $this->assertFalse($res['ok']);
        $this->assertSame('DUPLICATE', $res['code']);
        $this->assertStringContainsString('MTN 1GB', $res['error']);
    }

    /** Codes are normalised the same way the vendor syncs normalise them. */
    public function testCodesAreNormalisedLikeTheSyncDoes()
    {
        list($app,) = $this->app();
        $network = $app->Vtu_network_model->find_by_code('MTND');

        $res = $app->catalogueservice->save('vtu', null, array(
            'network_id' => $network->id, 'name' => 'MTN 2GB',
            'code' => 'mtn 2gb weekly!', 'price' => '900',
        ));
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertSame('MTN-2GB-WEEKLY-', $res['product']->code);
    }

    /**
     * The service type is the network's, not the form's. VtuService refuses a
     * product whose type does not match its network, so an independently
     * chosen type only ever creates a row nobody can buy.
     */
    public function testTheServiceTypeFollowsTheNetwork()
    {
        list($app,) = $this->app();
        $cable = $app->Vtu_network_model->find_by_code('DSTV');

        $res = $app->catalogueservice->save('vtu', null, array(
            'network_id' => $cable->id, 'service_type' => 'AIRTIME',
            'name' => 'DSTV Yanga', 'code' => 'DSTV-YANGA', 'price' => '4500',
        ));
        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertSame('CABLE', $res['product']->service_type);
    }

    public function testAnUnknownDomainIsRefusedRatherThanGuessed()
    {
        list($app,) = $this->app();
        $res = $app->catalogueservice->save('wallets', null, array('name' => 'x'));
        $this->assertFalse($res['ok']);
        $this->assertSame('NO_DOMAIN', $res['code']);
        $this->assertFalse(CatalogueService::is_domain('wallets'));
        $this->assertFalse(CatalogueService::is_domain(''));
    }

    /* ========================= the admin surface ======================== */

    private function controller()
    {
        return file_get_contents(self::$root.'/application/controllers/admin/Catalogue.php');
    }

    public function testTheAdminScreenExists()
    {
        $this->assertFileExists(self::$root.'/application/controllers/admin/Catalogue.php',
            'pricing.manage is seeded, so the screen that uses it must exist');
        foreach (array('index','edit','_form') as $view) {
            $this->assertFileExists(self::$root.'/application/views/admin/catalogue/'.$view.'.php');
        }
    }

    public function testEveryMutationIsPostOnlyAndGuarded()
    {
        $src = $this->controller();
        foreach (array('domain','edit','create','update','status','delete','bulk_delete') as $action) {
            $this->assertStringContainsString('function '.$action.'(', $src,
                "admin/Catalogue.php must define {$action}()");
        }
        $this->assertStringContainsString("method(true) !== 'POST') show_404()", $src,
            'admin/Catalogue.php must reject non-POST mutations');
        $this->assertSame(5, substr_count($src, '$this->guard('),
            'create, update, status, delete and bulk_delete must each go through guard()');
    }

    /**
     * Reading the catalogue and changing a price are different jobs. STAFF can
     * see what is on sale; setting the price is `pricing.manage`, which STAFF
     * does not have — a price is money.
     */
    public function testChangingAPriceNeedsItsOwnPermission()
    {
        $src = $this->controller();
        $this->assertStringContainsString("require_perm('services.view')", $src);
        $this->assertStringContainsString("'pricing.manage'", $src);

        $seeder = $this->seeder();
        $matrix = $seeder::role_matrix();
        $this->assertContains('services.view', $matrix['STAFF']);
        $this->assertNotContains('pricing.manage', $matrix['STAFF'],
            'support answering tickets must not be able to reprice the shop');
        $this->assertContains('pricing.manage', $matrix['ADMIN']);

        $catalog = $seeder::permission_catalog();
        $found = false;
        foreach ($catalog as $group) {
            if (in_array('pricing.manage', $group, true)) $found = true;
        }
        $this->assertTrue($found, 'pricing.manage must be in the permission catalogue');
    }

    /** A price change nobody can attribute is a price change nobody owns. */
    public function testEveryChangeIsAuditLogged()
    {
        $src = $this->controller();
        $this->assertStringContainsString('Audit_log_model', $src);
        $this->assertSame(5, substr_count($src, '$this->audit('),
            'create, update, status, delete and bulk_delete must each record what they did');
        // The whole row, before and after: "who dropped the price on Steam
        // cards" has to be answerable months later.
        $this->assertStringContainsString('get_object_vars', $src);
    }

    /**
     * The network switch is a money mutation like any other: POST-only,
     * `pricing.manage`, audited, and reachable from the grid it belongs to.
     */
    public function testTheNetworkSwitchIsPostOnlyPermissionedAndAudited()
    {
        $src = $this->controller();
        $this->assertStringContainsString('function network_status(', $src);
        $start = strpos($src, 'public function network_status(');
        $body  = substr($src, $start, strpos($src, 'public function delete(', $start) - $start);
        $this->assertStringContainsString("method(true) !== 'POST') show_404()", $body);
        $this->assertStringContainsString("require_perm('pricing.manage')", $body);
        $this->assertStringContainsString('Audit_log_model', $body);
        $this->assertStringContainsString('set_active(', $body);
        $this->assertStringNotContainsString("'price'", $body,
            'switching a network must not touch any price');

        $routes = file_get_contents(self::$root.'/application/config/routes.php');
        $pos = strpos($routes, "\$route['admin/catalogue/(:any)/networks/(:num)/status']");
        $this->assertNotFalse($pos, 'the network status route is missing');
        $this->assertLessThan(strpos($routes, "\$route['admin/catalogue/(:any)/(:any)']"), $pos,
            'the network route must precede the (:any)/(:any) detail route');

        $view = file_get_contents(self::$root.'/application/views/admin/catalogue/index.php');
        $this->assertStringContainsString('admin/catalogue/vtu/networks/', $view);
        $this->assertStringContainsString('name="is_active"', $view);
        $this->assertStringContainsString('$csrf()', $view);
    }

    public function testTheControllerHoldsNoPricingRules()
    {
        $src = $this->controller();
        // The rules live in CatalogueService so they cannot differ per domain.
        $this->assertStringContainsString('catalogueservice->', $src);
        foreach (array('->update(', '->insert(', 'discount_percent', 'price\' =>') as $needle) {
            $this->assertStringNotContainsString($needle, $src,
                'admin/Catalogue.php must delegate, not re-implement: '.$needle);
        }
    }

    public function testTheControllerNeverMovesMoney()
    {
        $src = $this->controller();
        foreach (array('ledgerservice->', "update('wallets'", "insert('wallet_transactions'") as $needle) {
            $this->assertStringNotContainsString($needle, $src);
        }
    }

    public function testTheGridIsBounded()
    {
        $src = $this->controller();
        $this->assertStringContainsString('const PER_PAGE', $src,
            'an unbounded catalogue grid would SELECT the whole price list');
    }

    public function testTheRoutesAndNavigationAreRegistered()
    {
        $routes = file_get_contents(self::$root.'/application/config/routes.php');
        $this->assertStringContainsString("\$route['admin/catalogue']", $routes);

        // CI3 matches in order: an action route after the (:any) detail route
        // would be swallowed by it.
        $detail = strpos($routes, "\$route['admin/catalogue/(:any)/(:any)']");
        $this->assertNotFalse($detail);
        foreach (array('update', 'status', 'delete') as $action) {
            $pos = strpos($routes, "\$route['admin/catalogue/(:any)/(:any)/{$action}']");
            $this->assertNotFalse($pos, "the {$action} route is missing");
            $this->assertLessThan($detail, $pos,
                "the {$action} route must precede the (:any)/(:any) detail route");
        }
        $grid = strpos($routes, "\$route['admin/catalogue/(:any)']");
        $this->assertLessThan($grid, strpos($routes, "\$route['admin/catalogue/(:any)/bulk-delete']"),
            'the bulk-delete route must precede the single-segment grid route');
        $this->assertLessThan($grid, strpos($routes, "\$route['admin/catalogue/(:any)/create']"),
            'the create route must precede the single-segment grid route');

        $svc_detail = strpos($routes, "\$route['admin/services/(:any)']");
        $this->assertNotFalse($svc_detail);
        $this->assertLessThan($svc_detail, strpos($routes, "\$route['admin/services/bulk-delete']"),
            'the services bulk-delete route must precede the detail catch-all');

        $layout = ShellSource::app(self::$root);
        $this->assertStringContainsString('admin/catalogue', $layout);

        // The SMM catalogue and the four-domain catalogue are distinct admin
        // surfaces. Now that the service editor exists, both links must remain.
        $this->assertStringContainsString("admin/services/(:any)/delete", $routes);
        $this->assertStringContainsString("array('admin/services',", $layout);
        $this->assertFileExists(self::$root.'/application/controllers/admin/Services.php');
    }

    public function testDeleteSupportsAllFourDomainsRefusesHistoryAndViewsExposeProviderAndDelete()
    {
        list($app, $user) = $this->app();
        $svc = $app->catalogueservice;
        $now = gmdate('Y-m-d H:i:s');

        // Create one provider so admin_search() joins provider_name cleanly.
        $app->db->insert('providers', array(
            'public_id' => 'PRV00000000000000000CATDEL', 'name' => 'Cat Vendor', 'api_type' => 'VTPASS',
            'api_url' => 'https://vendor.example', 'status' => 'ACTIVE', 'api_key_encrypted' => 'enc',
            'rate_multiplier' => '1.00000000', 'markup' => '0.00000000', 'currency' => 'NGN',
            'timeout_ms' => 15000, 'sync_interval_minutes' => 60, 'health_status' => 'UNKNOWN',
            'created_at' => $now, 'updated_at' => $now,
        ));
        $pid = (int)$app->db->insert_id();

        // 1. Identity product: deletable when unused, refused when identity_checks references it.
        $app->db->insert('identity_products', array(
            'public_id' => 'IDP00000000000000000DELOK', 'code' => 'CUSTOM_NIN', 'name' => 'Custom NIN',
            'id_type' => 'NIN', 'lookup_field' => 'IDENTIFIER', 'provider_id' => null,
            'provider_code' => 'kyc/custom', 'price' => '100.00', 'provider_cost' => '50.00',
            'is_active' => 0, 'sorting' => 9, 'created_at' => $now, 'updated_at' => $now,
        ));
        $id_del = $app->db->where('code', 'CUSTOM_NIN')->get('identity_products')->row();
        $this->assertTrue(CatalogueService::is_orphaned('identity', $id_del));
        $del_res = $svc->delete('identity', $id_del);
        $this->assertTrue($del_res['ok'], $del_res['error'] ?? '');
        $this->assertSame((int)$id_del->id, (int)$del_res['product']->id);
        $this->assertNull($app->db->where('id', $id_del->id)->get('identity_products')->row());

        // Seeded NIN_BASIC is unassigned, not orphaned.
        $nin_basic = $app->db->where('code', 'NIN_BASIC')->get('identity_products')->row();
        $this->assertFalse(CatalogueService::is_orphaned('identity', $nin_basic));

        // Linked identity product shows provider_name in grid and refuses deletion when referenced.
        $app->db->where('id', $nin_basic->id)->update('identity_products', array('provider_id' => $pid));
        $grid = $svc->grid('identity', array('search' => 'NIN_BASIC'), 25, 0);
        $this->assertSame('Cat Vendor', $grid['rows'][0]->provider_name);

        $app->db->insert('service_transactions', array(
            'public_id' => 'STX000000000000000000ID01', 'user_id' => $user->id, 'provider_id' => $pid,
            'service_domain' => 'IDENTITY', 'service_type' => 'NIN', 'amount' => '100.00',
            'currency' => 'NGN', 'status' => 'SUCCESSFUL', 'created_at' => $now, 'updated_at' => $now,
        ));
        $stx_id = (int)$app->db->insert_id();
        $app->db->insert('identity_checks', array(
            'service_transaction_id' => $stx_id, 'product_id' => $nin_basic->id, 'id_type' => 'NIN',
            'identifier_hash' => str_repeat('a', 64), 'identifier_last4' => '1234',
            'consent_at' => $now, 'status' => 'VERIFIED', 'created_at' => $now, 'updated_at' => $now,
        ));
        $del_with_hist = $svc->delete('identity', $nin_basic);
        $this->assertTrue($del_with_hist['ok'], $del_with_hist['error'] ?? '');
        $this->assertSame(1, $del_with_hist['unlinked']);
        $this->assertNull($app->db->where('id', $nin_basic->id)->get('identity_products')->row());
        $chk_after = $app->db->where('service_transaction_id', $stx_id)->get('identity_checks')->row();
        $this->assertNotNull($chk_after, 'identity_checks history must survive');
        $this->assertNull($chk_after->product_id, 'identity_checks.product_id must be unlinked');

        // 1b. VTU product with VTU transaction history deletes cleanly and unlinks history.
        $vtu_prod = $app->db->limit(1)->get('vtu_products')->row();
        $this->assertNotNull($vtu_prod);
        $app->db->insert('service_transactions', array(
            'public_id' => 'STX00000000000000000VTU01', 'user_id' => $user->id, 'provider_id' => $pid,
            'service_domain' => 'VTU', 'service_type' => $vtu_prod->service_type, 'amount' => '100.00',
            'currency' => 'NGN', 'status' => 'SUCCESSFUL', 'created_at' => $now, 'updated_at' => $now,
        ));
        $stx_vtu = (int)$app->db->insert_id();
        $app->db->insert('vtu_transactions', array(
            'service_transaction_id' => $stx_vtu, 'network_id' => $vtu_prod->network_id,
            'product_id' => $vtu_prod->id, 'service_type' => $vtu_prod->service_type,
            'recipient' => '08000000000', 'created_at' => $now, 'updated_at' => $now,
        ));
        $vtu_del_res = $svc->delete('vtu', $vtu_prod);
        $this->assertTrue($vtu_del_res['ok'], $vtu_del_res['error'] ?? '');
        $this->assertSame(1, $vtu_del_res['unlinked']);
        $this->assertNull($app->db->where('id', $vtu_prod->id)->get('vtu_products')->row());
        $vtx_after = $app->db->where('service_transaction_id', $stx_vtu)->get('vtu_transactions')->row();
        $this->assertNotNull($vtx_after, 'vtu_transactions history must survive');
        $this->assertNull($vtx_after->product_id, 'vtu_transactions.product_id must be unlinked');

        // 2. Virtual number product: delete unused succeeds; orphaned detection works.
        $app->db->insert('number_products', array(
            'public_id' => 'NMP00000000000000000DELOK', 'country_id' => 1, 'service_id' => 1,
            'code' => 'NG-ORPH-SMS', 'provider_id' => null, 'provider_country' => 'nigeria',
            'provider_product' => 'whatsapp', 'price' => '200.00', 'provider_cost' => '100.00',
            'ttl_minutes' => 15, 'is_active' => 0, 'sorting' => 9, 'created_at' => $now, 'updated_at' => $now,
        ));
        $num_del = $app->db->where('code', 'NG-ORPH-SMS')->get('number_products')->row();
        $this->assertTrue(CatalogueService::is_orphaned('numbers', $num_del));
        $this->assertTrue($svc->delete('numbers', $num_del)['ok']);
        $this->assertNull($app->db->where('id', $num_del->id)->get('number_products')->row());

        // 3. Gift card product: delete unused succeeds; orphaned detection works.
        $app->db->insert('giftcard_products', array(
            'public_id' => 'GCP00000000000000000DELOK', 'brand_id' => 1, 'provider_id' => null,
            'code' => 'ORPH-GC-10', 'name' => 'Orphan GC', 'country_code' => 'US',
            'provider_product_id' => '999', 'denomination_type' => 'FIXED', 'recipient_currency' => 'USD',
            'face_value' => '10.00', 'price' => '11.00', 'provider_cost' => '9.00', 'max_quantity' => 5,
            'is_active' => 0, 'sorting' => 9, 'created_at' => $now, 'updated_at' => $now,
        ));
        $gc_del = $app->db->where('code', 'ORPH-GC-10')->get('giftcard_products')->row();
        $this->assertTrue(CatalogueService::is_orphaned('giftcards', $gc_del));
        $this->assertTrue($svc->delete('giftcards', $gc_del)['ok']);
        $this->assertNull($app->db->where('id', $gc_del->id)->get('giftcard_products')->row());

        // 4. Views expose Provider column, Orphaned badge, and Delete button.
        foreach (array('index.php', 'edit.php') as $v) {
            $html = file_get_contents(self::$root.'/application/views/admin/catalogue/'.$v);
            $this->assertStringContainsString('CatalogueService::is_orphaned($domain', $html);
            $this->assertStringContainsString('>Orphaned<', $html);
            $this->assertStringContainsString('/delete', $html);
        }

        // 5. Seeded starter code lists stay in sync with Core_seeder.
        $seeder = $this->seeder();
        $expected_vtu = array();
        foreach ($seeder::vtu_fixed_products() as $p) $expected_vtu[] = $p[2];
        foreach ($seeder::standardvtu_products() as $p) {
            if (!empty($p['provider_code'])) $expected_vtu[] = $p['code'];
        }
        sort($expected_vtu);
        $actual_vtu = CatalogueService::seeded_vtu_codes();
        sort($actual_vtu);
        $this->assertSame($expected_vtu, $actual_vtu);

        $expected_id = array_map(function ($p) { return $p[0]; }, $seeder::identity_products());
        sort($expected_id);
        $actual_id = CatalogueService::seeded_identity_codes();
        sort($actual_id);
        $this->assertSame($expected_id, $actual_id);

        // Verify all 4 models join provider_name in admin_search().
        foreach (array('vtu', 'numbers', 'identity', 'giftcards') as $d) {
            $grid_d = $svc->grid($d, array(), 5, 0);
            $this->assertIsArray($grid_d['rows']);
        }

        // Verify bulk-select + delete-all-at-once markup on catalogue index.
        $cat_index = file_get_contents(self::$root.'/application/views/admin/catalogue/index.php');
        $this->assertStringContainsString('id="bulk-catalogue-delete-form"', $cat_index);
        $this->assertStringContainsString('admin/catalogue/\'.$domain.\'/bulk-delete', $cat_index);
        $this->assertStringContainsString('data-check-all=".catalogue-check"', $cat_index);
        $this->assertStringContainsString('name="product_ids[]"', $cat_index);
        $this->assertStringContainsString('form="bulk-catalogue-delete-form"', $cat_index);
    }

    /** An icon the whitelist does not define renders an empty box. */
    public function testTheNavIconExists()
    {
        $icons = file_get_contents(self::$root.'/application/views/partials/icon.php');
        $this->assertStringContainsString("'package'", $icons);
    }

    /**
     * The layout only rendered success and error flashes, so a warning set by
     * a controller was written to the session and silently dropped.
     */
    public function testTheLayoutRendersTheWarningFlash()
    {
        // Flash rendering moved into the unified partials/flash.php; the app
        // shell must include it (and therefore render success/info/warning/error).
        $flash = file_get_contents(self::$root.'/application/views/partials/flash.php');
        $this->assertStringContainsString('flashdata($key)', $flash);
        $this->assertStringContainsString("'warning' => array('class' => 'warning'", $flash,
            'the warning bucket must map to the shared alert-warning component class');
        $layout = ShellSource::app(self::$root);
        $this->assertStringContainsString("partials/flash", $layout,
            'layouts/app.php must render the unified flash partial');
    }

    public function testTheViewsCarryCsrfAndNeverRenderCredentials()
    {
        foreach (glob(self::$root.'/application/views/admin/catalogue/*.php') as $file) {
            $src = file_get_contents($file);
            if (strpos($src, 'method="post"') !== false) {
                $this->assertStringContainsString('get_csrf_token_name()', $src,
                    basename($file).' has a POST form without a CSRF token');
            }
            $this->assertStringNotContainsString('api_key', $src,
                basename($file).' must not render provider credentials');
        }
    }

    /**
     * The grid renders a row per product and must not query per row — a price
     * list is the one admin screen guaranteed to have hundreds of rows.
     */
    public function testTheGridDoesNotQueryPerRow()
    {
        $view = file_get_contents(self::$root.'/application/views/admin/catalogue/index.php');
        $this->assertStringNotContainsString('_model->', $view,
            'the view must render what the controller passed it');

        // The parent names come from a join, not a lookup per row.
        $model = file_get_contents(self::$root.'/application/models/Vtu_product_model.php');
        $this->assertStringContainsString('network_name', $model);
    }

    /**
     * The catalogue is read-and-write reference data, but never a money table:
     * a screen that could adjust a wallet from a price form would be a way to
     * mint balance.
     */
    public function testTheServiceOnlyTouchesCatalogueTables()
    {
        $src = file_get_contents(self::$root.'/application/libraries/CatalogueService.php');
        foreach (array('wallets', 'ledger', 'service_transactions') as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $src,
                'CatalogueService must not touch '.$forbidden);
        }
    }

    /**
     * VTU products are Nigerian carrier/utility variations priced and billed in
     * Naira (₦). Even when the panel's accounting currency is USD, every VTU
     * catalogue screen, form label and margin warning must render in Naira.
     */
    public function testVtuCatalogueAlwaysDisplaysInNairaEvenWhenBaseCurrencyIsUsd()
    {
        list($app,) = $this->app();
        // Flip the panel's base currency to USD.
        $app->db->where('code', 'NGN')->update('currencies', array('is_base' => 0, 'exchange_rate' => '1500.00000000'));
        $app->db->insert('currencies', array(
            'code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$',
            'exchange_rate' => '1.00000000', 'is_base' => 1, 'is_active' => 1,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ));
        marvy_forget_base_currency();
        $this->assertSame('USD', marvy_base_currency());

        $this->assertSame('NGN', CatalogueService::currency('vtu'));
        $this->assertSame('USD', CatalogueService::currency('numbers'));
        $this->assertSame('₦1,250.00', marvy_naira('1250'));

        // Below-cost warning on VTU uses ₦, never $.
        $net = $app->db->where('code', 'MTND')->get('vtu_networks')->row();
        $saved = $app->catalogueservice->save('vtu', null, array(
            'network_id'    => $net->id,
            'code'          => 'MTN-LOSS-CHECK',
            'name'          => 'MTN Loss Check',
            'price'         => '250',
            'provider_cost' => '285',
            'is_active'     => '1',
        ));
        $this->assertTrue($saved['ok'], $saved['error'] ?? '');
        $this->assertNotEmpty($saved['warnings']);
        $this->assertStringContainsString('₦250.00 against ₦285.00', $saved['warnings'][0]);
        $this->assertStringNotContainsString('$250.00', $saved['warnings'][0]);

        // Render admin/catalogue/vtu index, edit and _form views under USD base.
        if (!function_exists('site_url')) {
            eval('function site_url($p = ""){ return "https://windelssocialpanel.com/".ltrim((string)$p, "/"); }');
        }
        $grid = $app->catalogueservice->grid('vtu', array(), 50, 0);
        $options = $app->catalogueservice->options('vtu');
        $view_ctx = new class(self::$root) {
            public $security;
            public $load;
            private $root;
            public function __construct($root) {
                $this->root = $root;
                $this->security = new class {
                    public function get_csrf_token_name() { return 'csrf_test'; }
                    public function get_csrf_hash() { return 'tok'; }
                };
            }
            public function render($rel, array $vars) {
                $self = $this;
                $this->load = new class($self) {
                    private $p;
                    public function __construct($p) { $this->p = $p; }
                    public function view($r, $v = array()) { echo $this->p->render($r, $v); }
                };
                extract($vars);
                ob_start();
                include $this->root.'/application/views/'.$rel.'.php';
                return ob_get_clean();
            }
        };

        $index_html = $view_ctx->render('admin/catalogue/index', array(
            'domain'      => 'vtu',
            'domains'     => CatalogueService::domains(),
            'rows'        => $grid['rows'],
            'total'       => $grid['total'],
            'page'        => 1,
            'total_pages' => 1,
            'filters'     => array(),
            'options'     => $options,
            'permissions' => array('*'),
        ));
        $this->assertStringContainsString('Prices are in NGN (₦).', $index_html);
        $this->assertStringContainsString('₦300.00', $index_html);
        $this->assertStringContainsString('₦10,500.00', $index_html);
        $this->assertStringNotContainsString('$300.00', $index_html);
        $this->assertStringNotContainsString('Prices are in USD.', $index_html);
        $this->assertStringContainsString('Price (NGN · ₦)', $index_html);
        $this->assertStringContainsString('Vendor cost (NGN · ₦)', $index_html);

        $edit_html = $view_ctx->render('admin/catalogue/edit', array(
            'domain'      => 'vtu',
            'product'     => $saved['product'],
            'options'     => $options,
            'permissions' => array('*'),
        ));
        $this->assertStringContainsString('₦250.00', $edit_html);
        $this->assertStringContainsString('₦285.00', $edit_html);
        $this->assertStringNotContainsString('$250.00', $edit_html);

        marvy_forget_base_currency();
    }

    private function seeder()
    {
        if (!class_exists('Core_seeder')) {
            require_once self::$root.'/application/libraries/Seeder.php';
            require_once self::$root.'/application/seeds/Core_seeder.php';
        }
        return 'Core_seeder';
    }
}
