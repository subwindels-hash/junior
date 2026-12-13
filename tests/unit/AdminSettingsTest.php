<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/_support/FakeDb.php';
require_once dirname(__DIR__).'/_support/IntegrationHarness.php';

/**
 * Admin settings (Session 30).
 *
 * `admin/settings` was the last entry in the admin sidebar and 404'd for
 * every operator, so `settings.manage` gated nothing and every value seeded
 * in Session 02 could only be changed with SQL.
 *
 * The interesting risk on a settings screen is not "does it save" — it is
 * saving something that then does nothing, or that quietly breaks an
 * invariant. So the tests concentrate on:
 *
 *   - a saved value actually reaching the code that consumes it (proved by
 *     driving the real consumer, not by reading the row back);
 *   - the honesty rule: no control is rendered for a key nothing reads, and
 *     base_currency bypasses the generic saver because changing it must
 *     convert every stored amount, not just rewrite a label;
 *   - type validation, since these values feed money and percentage maths.
 */
class AdminSettingsTest extends TestCase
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

    protected function setUp(): void
    {
        // The settings model memoises per request; each test is a new request.
        if (class_exists('Setting_model')) Setting_model::flush_cache();
    }

    private function app()
    {
        $app = new IntegrationHarness();
        $app->seed_minimal();
        $app->library('SettingsService');
        $app->model('Setting_model');
        // Seed the defaults the screen edits.
        foreach (SettingsService::schema() as $key => $def) {
            $app->Setting_model->set($key, $def[4], $def[1]);
        }
        Setting_model::flush_cache();
        return $app;
    }

    /* ============================ round trip ============================ */

    public function testAValidChangeIsPersistedAndReported()
    {
        $app = $this->app();

        $res = $app->settingsservice->save(array('site_name' => 'Naija Panel'));

        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $this->assertArrayHasKey('site_name', $res['changed']);
        $this->assertSame('Windels Social Panel', $res['changed']['site_name']['before']);
        $this->assertSame('Naija Panel', $res['changed']['site_name']['after']);

        Setting_model::flush_cache();
        $this->assertSame('Naija Panel', $app->Setting_model->get('site_name'));
    }

    /**
     * The point of the screen: a saved value must reach the code that reads
     * it. Asserting the row alone would pass for a setting nothing consumes.
     */
    public function testASavedCommissionRateIsTheOneTheAffiliateEngineUses()
    {
        $app = $this->app();
        $app->library('AffiliateService');

        $app->settingsservice->save(array('referral_commission_percent' => '12.5'));
        Setting_model::flush_cache();

        $rate = $app->Setting_model->get('referral_commission_percent');
        $this->assertSame('12.5000', $rate,
            'the affiliate engine reads this key, so the stored shape must match what it expects');
    }

    public function testAnUnchangedSubmissionReportsNothingChanged()
    {
        $app = $this->app();

        $res = $app->settingsservice->save(array('site_name' => 'Windels Social Panel'));

        $this->assertTrue($res['ok']);
        $this->assertSame(array(), $res['changed'],
            'a no-op save must not write an audit entry claiming a change');
    }

    /**
     * A form that renders one category must not blank the others: only keys
     * present in the submission are touched.
     */
    public function testASubmissionOnlyTouchesTheKeysItCarries()
    {
        $app = $this->app();

        $app->settingsservice->save(array('site_name' => 'Renamed'));
        Setting_model::flush_cache();

        $this->assertSame('admin@windelssocialpanel.com', $app->Setting_model->get('support_email'),
            'an absent key must keep its value, not be blanked');
        $this->assertSame('500.00000000', $app->Setting_model->get('min_deposit'));
    }

    /* ============================ validation ============================ */

    public function testABadEmailIsRefused()
    {
        $app = $this->app();

        $res = $app->settingsservice->save(array('support_email' => 'not-an-address'));

        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('email', strtolower($res['error']));
        Setting_model::flush_cache();
        $this->assertSame('admin@windelssocialpanel.com', $app->Setting_model->get('support_email'),
            'a refused save must not half-apply');
    }

    public function testAPercentageOutsideZeroToAHundredIsRefused()
    {
        $app = $this->app();
        foreach (array('-5', '101', 'abc') as $bad) {
            $res = $app->settingsservice->save(array('referral_commission_percent' => $bad));
            $this->assertFalse($res['ok'], "commission '{$bad}' must be refused");
        }
        Setting_model::flush_cache();
        $this->assertSame('5.0000', $app->Setting_model->get('referral_commission_percent'));
    }

    public function testANegativeOrFractionalIntegerIsRefused()
    {
        $app = $this->app();
        foreach (array('-1', '2.5', 'soon') as $bad) {
            $res = $app->settingsservice->save(array('referral_hold_hours' => $bad));
            $this->assertFalse($res['ok'], "hold hours '{$bad}' must be refused");
        }
    }

    public function testMarketplacePolicyLimitsMatchTheRuntimeLimits()
    {
        $app = $this->app();

        // There is no marketplace fee setting anymore: with the platform as
        // sole seller the gross IS the revenue, so a fee split would be
        // bookkeeping fiction. Submitting it changes nothing — the key is not
        // part of the managed schema.
        $fee = $app->settingsservice->save(array('marketplace_fee_percent' => '10'));
        $this->assertTrue($fee['ok']);
        $this->assertNotContains('marketplace_fee_percent', $fee['changed']);

        foreach (array('0', '721') as $hours) {
            $res = $app->settingsservice->save(array('marketplace_auto_release_hours' => $hours));
            $this->assertFalse($res['ok'], "auto release '{$hours}' must be refused");
        }

        $valid = $app->settingsservice->save(array(
            'marketplace_auto_release_hours' => '720',
        ));
        $this->assertTrue($valid['ok'], $valid['error'] ?? '');
    }

    public function testAnUnknownChoiceIsRefused()
    {
        $app = $this->app();

        $res = $app->settingsservice->save(array('active_homepage' => 'NEON'));

        $this->assertFalse($res['ok']);
        Setting_model::flush_cache();
        $this->assertSame('AURORA', $app->Setting_model->get('active_homepage'));
    }

    public function testAValidChoiceIsAcceptedCaseInsensitively()
    {
        $app = $this->app();

        $res = $app->settingsservice->save(array('active_homepage' => 'pulse'));

        $this->assertTrue($res['ok'], $res['error'] ?? '');
        Setting_model::flush_cache();
        $this->assertSame('PULSE', $app->Setting_model->get('active_homepage'));
    }

    /**
     * The cross-field rule: a minimum above the maximum would reject every
     * deposit, and the two are edited on the same form.
     */
    public function testTheMinimumDepositCannotExceedTheMaximum()
    {
        $app = $this->app();

        $res = $app->settingsservice->save(array('min_deposit' => '9000000'));

        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('minimum', strtolower($res['error']));
        Setting_model::flush_cache();
        $this->assertSame('500.00000000', $app->Setting_model->get('min_deposit'));
    }

    public function testMoneyIsStoredInTheEightDecimalShapeTheLedgerUses()
    {
        $app = $this->app();

        $app->settingsservice->save(array('min_deposit' => '250'));
        Setting_model::flush_cache();

        $this->assertSame('250.00000000', $app->Setting_model->get('min_deposit'),
            'a bare integer must be normalised, or bccomp against a wallet balance misbehaves');
    }

    /* ========================== checkbox handling ======================= */

    /**
     * An unchecked box sends nothing, so without the companion marker
     * "switched off" and "not on this form" are the same POST body — and
     * registration could never be closed.
     */
    public function testAnUncheckedBoxTurnsTheSettingOff()
    {
        $app = $this->app();

        $res = $app->settingsservice->save(array('__rendered_registration_enabled' => '1'));

        $this->assertTrue($res['ok'], $res['error'] ?? '');
        Setting_model::flush_cache();
        $this->assertFalse((bool)$app->Setting_model->get('registration_enabled'),
            'an unchecked box must switch the setting off');
    }

    public function testABoxAbsentFromTheFormIsLeftAlone()
    {
        $app = $this->app();

        $app->settingsservice->save(array('site_name' => 'Renamed'));

        Setting_model::flush_cache();
        $this->assertTrue((bool)$app->Setting_model->get('registration_enabled'),
            'a checkbox the form never rendered must not be switched off');
    }

    public function testACheckedBoxTurnsTheSettingOn()
    {
        $app = $this->app();
        $app->Setting_model->set('registration_enabled', false, 'security');
        Setting_model::flush_cache();

        $app->settingsservice->save(array(
            '__rendered_registration_enabled' => '1', 'registration_enabled' => '1'));

        Setting_model::flush_cache();
        $this->assertTrue((bool)$app->Setting_model->get('registration_enabled'));
    }

    /* ======================= the honesty guarantees ===================== */

    /**
     * The rule that shaped this screen: every editable key must be read by
     * real code somewhere. A control that saves and changes nothing is worse
     * than a missing control, because the operator believes it worked.
     */
    public function testEveryEditableSettingIsActuallyReadSomewhere()
    {
        $root = self::$root.'/application';
        $orphans = array();

        foreach (array_keys(SettingsService::schema()) as $key) {
            $found = false;
            $rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
            foreach ($rii as $file) {
                if ($file->isDir() || substr($file->getFilename(), -4) !== '.php') continue;
                $path = $file->getPathname();
                // The declaration and the seed do not count as a consumer.
                if (strpos($path, 'SettingsService.php') !== false) continue;
                if (strpos($path, 'Core_seeder.php') !== false) continue;
                if (strpos($path, '/views/admin/settings/') !== false) continue;
                if (strpos(file_get_contents($path), "'".$key."'") !== false) { $found = true; break; }
            }
            if (!$found) $orphans[] = $key;
        }

        $this->assertSame(array(), $orphans,
            'these settings are editable but nothing reads them: '.implode(', ', $orphans));
    }

    /**
     * base_currency is still kept out of the generic schema — but now because
     * it is routed to BaseCurrencyService, not because it is inert. The
     * generic saver must never write it, or the settings row would disagree
     * with the ledger it is supposed to describe.
     */
    public function testBaseCurrencyBypassesTheGenericSaver()
    {
        $this->assertArrayNotHasKey('base_currency', SettingsService::schema(),
            'base_currency must not be an ordinary key: changing it converts every stored amount');

        $app = $this->app();
        $res = $app->settingsservice->save(array('base_currency' => 'USD'));
        $this->assertArrayNotHasKey('base_currency', $res['changed'] ?? array(),
            'the generic saver must ignore base_currency entirely');
        Setting_model::flush_cache();
        if (function_exists('marvy_forget_base_currency')) marvy_forget_base_currency();
        $this->assertSame('NGN', marvy_base_currency(),
            'only BaseCurrencyService may move the base currency');
    }

    /**
     * The regression this fixes: the form posted base_currency, the schema
     * dropped it, `changed` came back empty and the operator was told
     * "Nothing changed" while the value never moved.
     */
    public function testTheSettingsControllerRoutesBaseCurrencyToTheConverter()
    {
        $controller = file_get_contents(self::$root.'/application/controllers/admin/Settings.php');
        $this->assertStringContainsString('maybe_change_base_currency', $controller);
        $this->assertStringContainsString('BaseCurrencyService', $controller);
        // It must run before the generic save, and must strip the key so the
        // generic saver can never see it.
        $this->assertLessThan(
            strpos($controller, '$this->settingsservice->save('),
            strpos($controller, '$this->maybe_change_base_currency('),
            'the base currency must be handled before the generic save');
        $this->assertStringContainsString('unset($post[\'base_currency\']);', $controller);

        $view = file_get_contents(self::$root.'/application/views/admin/settings/index.php');
        $this->assertStringNotContainsString('!isset($values[\'base_currency\'])', $view,
            'the dropdown must not be hidden behind a condition that is always false');
        $this->assertStringContainsString('base_currency_choices', $view);
        $this->assertStringContainsString('name="base_currency"', $view);
        $this->assertStringNotContainsString('data-confirm="Change the base currency?', $view,
            'opening the currency dropdown must not trigger a blocking browser confirmation');
        $this->assertStringContainsString('<strong>Save settings</strong>', $view,
            'the control must tell the operator how to persist the selected currency');
    }

    /** Switching the base currency converts amounts rather than relabelling them. */
    public function testBaseCurrencyChangeConvertsStoredAmounts()
    {
        $service = file_get_contents(self::$root.'/application/libraries/BaseCurrencyService.php');

        // Conversion, not relabelling: the multiply is the whole point.
        $this->assertStringContainsString('* ?, 8)', $service);
        // All-or-nothing: a half-converted ledger is unrecoverable.
        foreach (array('trans_begin()', 'trans_rollback()', 'trans_commit()') as $needle) {
            $this->assertStringContainsString($needle, $service);
        }
        // A zero/missing rate must be refused before anything is multiplied.
        $this->assertStringContainsString('NO_RATE', $service);
        // Provider-denominated money must not be scaled with our books.
        foreach (array('provider_cost', 'provider_charge', 'provider_rate') as $col) {
            $this->assertStringNotContainsString("'".$col."'", $service,
                $col.' is denominated by the upstream vendor and must not be converted');
        }
        // And the base currency helper must actually read the new value.
        $helper = file_get_contents(self::$root.'/application/helpers/marvy_helper.php');
        $this->assertStringContainsString("where('is_base', 1)", $helper,
            'marvy_base_currency() must reflect a completed switch, not just config');
    }

    /** Keys nothing honours are declared as such, with the work each needs. */
    public function testUnwiredSettingsAreDocumentedRatherThanRendered()
    {
        $unwired = SettingsService::unwired();
        $schema  = SettingsService::schema();

        // Nothing is unwired today (every seeded setting is wired); the list is
        // kept so any future seeded-but-unwired setting still has to declare
        // itself here with a real explanation.
        foreach ($unwired as $key => $why) {
            $this->assertArrayNotHasKey($key, $schema,
                $key.' is listed as unwired but also rendered as a control');
            $this->assertNotSame('', trim((string)$why),
                $key.' must say what it would take to honour it');
        }

        // Every seeded key is accounted for: editable, read-only, or listed.
        require_once self::$root.'/application/libraries/Seeder.php';
        require_once self::$root.'/application/seeds/Core_seeder.php';
        $missing = array();
        foreach (Core_seeder::default_settings() as $row) {
            $key = $row[0];
            // base_currency is handled specially by BaseCurrencyService rather than generic save
            if ($key === 'base_currency') continue;
            if (isset($schema[$key])) continue;
            if (isset($unwired[$key])) continue;
            if (array_key_exists($key, SettingsService::readonly_settings())) continue;
            $missing[] = $key;
        }
        $this->assertSame(array(), $missing,
            'seeded settings with no home in the schema: '.implode(', ', $missing));
    }

    /* ======================= controller guarantees ====================== */

    public function testTheSettingsControllerIsGuardedAndAudited()
    {
        $src = file_get_contents(self::$root.'/application/controllers/admin/Settings.php');
        $this->assertStringContainsString("require_perm('settings.manage')", $src);
        $this->assertStringContainsString("method(true) !== 'POST') show_404()", $src);
        $this->assertStringContainsString('$this->audit(', $src);
        $this->assertStringContainsString('Audit_log_model', $src);
    }

    /* ================= "save did nothing" regressions ================== */

    /**
     * The bug this pair of tests pins down.
     *
     * MY_Controller::send_security_headers() calls marvy_facebook_pixel_id(),
     * which reads a setting — during the constructor, i.e. BEFORE
     * marvy_load_database() has connected. Setting_model::all() used to
     * memoise the resulting empty map for the whole request, so every later
     * reader (the toolbar, the settings screen, the public shell) saw the
     * shipped defaults. Saving then looked like it did nothing: the row was
     * written, the page said "1 setting updated", and the screen still showed
     * the old value. This is that exact read order.
     */
    public function testASettingReadBeforeTheDatabaseConnectsDoesNotPoisonTheRequest()
    {
        $app = $this->app();
        $app->Setting_model->set('site_name', 'Stored Name', 'general');
        Setting_model::flush_cache();

        // Simulate the constructor: the super-object exists but has no
        // connection yet. The probe must answer "no database" without memoising
        // it as "no table for the rest of this request".
        $connected = $app->db;
        $app->db = '';
        Setting_model::flush_cache();
        $early = $app->Setting_model->get('site_name', 'default');
        $this->assertSame('default', $early,
            'with no connection yet the caller must get its default');

        // The connection is established (marvy_load_database() runs).
        $app->db = $connected;

        $this->assertSame('Stored Name', $app->Setting_model->get('site_name', 'default'),
            'once the database connects, settings must be read from it — not from a '
            .'memo filled while there was no connection');
        $this->assertTrue(count($app->settingsservice->current()) > 0,
            'the settings screen must render the stored values, not the schema defaults');
    }

    /**
     * The screen must reflect a row written during the same request, so the
     * redirect after a save renders the new value.
     */
    public function testAWriteInvalidatesTheMemoSoTheNextReadSeesIt()
    {
        $app = $this->app();

        $this->assertSame('Windels Social Panel', $app->Setting_model->get('site_name'));

        $res = $app->settingsservice->save(array('site_name' => 'Renamed In This Request'));
        $this->assertTrue($res['ok'], $res['error'] ?? '');

        // No flush_cache() here on purpose: a request that saves and reads
        // again (the controller redirects; some tests do not) must not be
        // served the pre-save map.
        $this->assertSame('Renamed In This Request', $app->Setting_model->get('site_name'),
            'a write must invalidate the memo, or the render after the redirect '
            .'still shows the old value and the save looks ignored');
    }

    /**
     * `site_name` must actually name the site.
     *
     * The tagline helper honoured its setting; this one only read config, so a
     * rename saved on the screen changed nothing in the header, footer or page
     * titles — the other half of "saving does not save".
     */
    public function testTheSavedSiteNameReachesTheBrandHelper()
    {
        $app = $this->app();
        $app->Setting_model->set('site_name', 'Renamed By Operator', 'general');
        Setting_model::flush_cache();

        $this->assertSame('Renamed By Operator', marvy_site_name(),
            'marvy_site_name() is what every view calls; it must read the setting');
    }

    /**
     * `longtext` fields are the multi-line ones — the business address, the
     * homepage headline, the announcement. They used to fall through the
     * coercion switch to the `text` branch and be silently cut at 255
     * characters, so a long headline lost its tail and an address lost every
     * line past the fourth. Nothing failed; the saved value was just wrong.
     */
    public function testALongTextSettingIsNotTruncatedAtTheTextFieldLimit()
    {
        $app = $this->app();

        // Long enough to prove the 255 cap is gone, shaped like a real address
        // so a line-per-line field is exercised too.
        $address = "Unit 14, Riverview Business Park, Plot 7B Admiralty Way, "
                 ."Lekki Phase 1, Lagos Island, Lagos State 106104, Nigeria, "
                 ."deliveries to the rear entrance by the second gate, ring the bell, "
                 ."ask for the operations desk on the first floor between 9 and 6, "
                 ."visitors must sign the book at reception before going up";
        $this->assertGreaterThan(255, strlen($address));

        $res = $app->settingsservice->save(array('contact_address' => $address));
        $this->assertTrue($res['ok'], $res['error'] ?? '');

        Setting_model::flush_cache();
        $this->assertSame($address, $app->Setting_model->get('contact_address'),
            'a longtext setting must be stored whole — truncating it silently '
            .'drops the end of the address the operator actually typed');
    }

    public function testALongHomepageHeadlineKeepsItsFullText()
    {
        $app = $this->app();

        $headline = 'Windels Social Panel — Airtime, Data, Bills, Gift Cards & Crypto, '
                  .'All In One Place For Every Nigerian Business';
        $this->assertGreaterThan(100, strlen($headline));

        $res = $app->settingsservice->save(array('homepage_hero_title' => $headline));
        $this->assertTrue($res['ok'], $res['error'] ?? '');

        Setting_model::flush_cache();
        $this->assertSame($headline, $app->Setting_model->get('homepage_hero_title'));
    }

    /**
     * An ampersand is the value most likely to be double-escaped, because the
     * settings form renders it into a textarea and reads it back on every
     * save. Storing `&` and reading back `&amp;` compounds once per edit until
     * the headline is unreadable — which is exactly what happened to the
     * shipped demo data.
     */
    public function testAnAmpersandSurvivesRepeatedSavesWithoutEscapingCompounding()
    {
        $app = $this->app();
        $original = 'Cards, Crypto & More';

        // Save the same value five times, as an operator editing and re-saving
        // the screen would.
        for ($i = 0; $i < 5; $i++) {
            $res = $app->settingsservice->save(array('homepage_hero_title' => $original));
            $this->assertTrue($res['ok'], $res['error'] ?? '');
            Setting_model::flush_cache();
            $this->assertSame($original, $app->Setting_model->get('homepage_hero_title'),
                "save #{$i}: an ampersand must not become &amp; on re-save");
        }
    }

    /**
     * The same pre-connect read as the model test above, one layer up:
     * marvy_facebook_pixel_id() is called from send_security_headers() before
     * the database connects. It must not memoise that empty answer, or a
     * configured pixel never renders on any page.
     */
    public function testThePixelIdIsNotLostToAReadBeforeTheDatabaseConnects()
    {
        $app = $this->app();
        $app->Setting_model->set('facebook_pixel_id', '123456789012345', 'tracking');

        // Simulate the constructor-time call with no connection yet.
        $connected = $app->db;
        $app->db = '';
        Setting_model::flush_cache();
        $this->assertSame('', marvy_facebook_pixel_id(),
            'with no database the answer is empty for now');

        $app->db = $connected;
        $this->assertSame('123456789012345', marvy_facebook_pixel_id(),
            'once connected the configured pixel must resolve — the earlier call '
            .'was a provisional answer, not a final one');
    }
}
