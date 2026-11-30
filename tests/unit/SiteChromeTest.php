<?php
use PHPUnit\Framework\TestCase;

/**
 * Site chrome: the menu, the footer, the announcement bar and the pages that
 * carry them.
 *
 * All of this was reported by the operator, and each item is the kind of
 * defect that no functional test notices because every page still returns 200:
 *
 *  · the public site had TWO different headers — `partials/navbar` on some
 *    pages and a hand-written one inside `layouts/public_theme` on the rest,
 *    with a different link set, a hard-coded brand name and no mobile menu;
 *  · `/api/docs` had no navigation, no footer and no announcement bar at all,
 *    so a visitor arriving from a search result had no way into the site;
 *  · the brand name was hard-coded as WINDELSOCIALS in four places, so
 *    renaming the site in settings left the old name on screen;
 *  · the announcement strip could not be edited or recoloured by an operator;
 *  · the sign-in panel's copy was `aria-hidden`, which both hid it from screen
 *    readers and — because the logo's alt text sat inside it — made the brand
 *    name run into the sentence.
 */
class SiteChromeTest extends TestCase
{
    private static $root;

    public static function setUpBeforeClass(): void
    {
        self::$root = dirname(dirname(__DIR__));
    }

    private function view($rel)
    {
        $path = self::$root.'/application/views/'.$rel;
        $this->assertFileExists($path, $rel.' must exist');
        return file_get_contents($path);
    }

    /* ========================== one menu, everywhere ===================== */

    public function testEveryPublicShellUsesTheOneSharedNavigation()
    {
        foreach (array('layouts/main.php', 'layouts/public_theme.php') as $layout) {
            $src = $this->view($layout);
            $this->assertMatchesRegularExpression(
                "/partials\/(header|navbar)/", $src,
                $layout.' must render the shared navigation, not its own');
        }
        // The hand-written duplicate is gone for good.
        $this->assertStringNotContainsString('<header class="ws-public-header',
            $this->view('layouts/public_theme.php'),
            'a second hand-written public header is how the site ended up with two menus');
    }

    public function testTheApiReferenceCarriesTheSiteChrome()
    {
        $src = $this->view('api/docs.php');
        foreach (array('partials/navbar', 'partials/footer', 'partials/announcement') as $partial) {
            $this->assertStringContainsString($partial, $src,
                'the API reference is a public page and must not be a dead end');
        }
    }

    public function testEveryLayoutRendersAFooterAndTheAnnouncementBar()
    {
        foreach (array('main.php', 'public_theme.php', 'auth.php', 'app.php', 'app_theme.php') as $layout) {
            $src = $this->view('layouts/'.$layout);
            $this->assertMatchesRegularExpression('/partials\/(footer|app_footer)/', $src,
                $layout.' must end in a footer');
            // main.php reaches it through partials/header, which is the
            // shared "announcement + navigation" block.
            $reaches_announcement = strpos($src, 'partials/announcement') !== false
                || strpos($src, 'partials/header') !== false;
            $this->assertTrue($reaches_announcement,
                $layout.' must render the announcement bar');
        }
    }

    public function testHighContrastLogoIsSharedAcrossMenusAndStandalonePages()
    {
        $dark_logo = file_get_contents(self::$root.'/assets/brand/logo-dark.svg');
        $icon_logo = file_get_contents(self::$root.'/assets/brand/logo-icon.svg');
        $this->assertStringContainsString('fill="#ffffff"', $dark_logo,
            'the wordmark and tile must stay bright on the blue menu/footer');
        $this->assertStringContainsString('fill="#0b3f91"', $dark_logo,
            'the W mark must contrast against the white tile');
        $this->assertStringContainsString('fill="#ffffff"', $icon_logo,
            'the sidebar icon tile must be white for contrast');

        $logo_partial = $this->view('partials/brand_logo.php');
        $this->assertStringContainsString("'dark'       => array('logo-dark.png', 'logo-dark.svg')", $logo_partial);
        $this->assertStringContainsString("'icon'       => array('logo-icon.png', 'logo-icon.svg')", $logo_partial);

        foreach (array('partials/navbar.php', 'partials/footer.php', 'layouts/auth.php',
                       'partials/navigation/sidebar.php', 'partials/theme/sidebar.php') as $rel) {
            $this->assertStringContainsString('partials/brand_logo', $this->view($rel),
                $rel.' must use the shared, high-contrast mark');
        }
        foreach (array('setup/index.php', 'errors/html/error_404.php', 'errors/html/error_general.php',
                       'errors/html/error_db.php', 'errors/html/error_exception.php',
                       'errors/html/error_php.php', 'errors/html/maintenance.php') as $rel) {
            $this->assertStringContainsString('assets/brand/logo-icon.svg', $this->view($rel),
                $rel.' must include the site mark even without a standard layout');
        }
    }

    /* ============================ the navy chrome ======================== */

    public function testTheNavyTreatmentIsDefinedOnceForMenuAndFooter()
    {
        $css = file_get_contents(self::$root.'/assets/css/design-system.css');
        $this->assertStringContainsString('--ws-navy-900', $css, 'the palette must be a variable');

        // Each surface has to actually take the navy background, or "the menu"
        // means something different depending on which page you are on.
        foreach (array('.ws-public-nav', '.ws-auth-header', '.ws-sidebar', '.ws-footer') as $selector) {
            $this->assertMatchesRegularExpression(
                '/'.preg_quote($selector, '/').'[^{]*\{[^}]*--ws-navy-900|'
                .preg_quote($selector, '/').',[\s\S]{0,120}\{[^}]*--ws-navy-900/',
                $css, $selector.' must use the navy background');
        }
        $this->assertStringContainsString('--ws-navy-ink:#ffffff', $css,
            'white ink on navy is the whole point');
    }

    /* ======================== the brand name is settings ================= */

    public function testNoHardCodedLegacyBrandNameSurvives()
    {
        $offenders = array();
        $rii = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(self::$root.'/application'));
        foreach ($rii as $file) {
            if ($file->isDir() || substr($file->getFilename(), -4) !== '.php') continue;
            $src = file_get_contents($file->getPathname());
            if (stripos($src, 'WINDELSOCIALS') !== false) {
                $offenders[] = str_replace(self::$root.'/', '', $file->getPathname());
            }
        }
        $this->assertSame(array(), $offenders,
            'the brand name comes from settings; a hard-coded one survives a rename');
    }

    public function testTheShellsPrintTheConfiguredSiteName()
    {
        foreach (array('partials/theme/sidebar.php', 'partials/theme/dashboard_header.php') as $partial) {
            $this->assertStringContainsString('marvy_site_name', $this->view($partial),
                $partial.' must print the configured name');
        }
    }

    /* ====================== the announcement bar is data ================= */

    public function testTheAnnouncementBarIsOperatorControlled()
    {
        $src = $this->view('partials/announcement_bar.php');
        foreach (array('announcement_enabled', 'announcement_text', 'announcement_bg_color',
                       'announcement_text_color', 'announcement_speed_seconds') as $key) {
            $this->assertStringContainsString($key, $src, $key.' must be read by the bar');
        }

        $settings = file_get_contents(self::$root.'/application/libraries/SettingsService.php');
        foreach (array('announcement_enabled', 'announcement_text', 'announcement_bg_color',
                       'announcement_text_color', 'announcement_speed_seconds') as $key) {
            $this->assertStringContainsString("'".$key."'", $settings,
                $key.' must be in the settings catalogue, or no screen can edit it');
        }
        $this->assertStringContainsString("'color', 'branding'", $settings,
            'colours need the colour type so they can be validated');
    }

    /** A colour lands in a style attribute, so anything odd must be refused. */
    public function testColourSettingsAreValidatedNotEscapedAndHoped()
    {
        $src = file_get_contents(self::$root.'/application/libraries/SettingsService.php');
        $this->assertMatchesRegularExpression('/case \'color\':/', $src);
        $this->assertStringContainsString('#[0-9a-f]{6}', $src,
            'only a full hex colour may be stored');
    }

    /* ===================== the sign-in panel's arrangement =============== */

    public function testTheSignInPanelCopyIsReadableAndNotHiddenFromScreenReaders()
    {
        $src = $this->view('layouts/auth.php');
        $this->assertStringContainsString('<aside class="ws-auth-visual">', $src,
            'the panel carries real content and must not be aria-hidden');
        $this->assertStringNotContainsString('<aside class="ws-auth-visual" aria-hidden="true">', $src);
        $this->assertStringContainsString('auth_visual_title', $src,
            'the copy must be overridable so the staff door does not read as a sales pitch');

        $css = file_get_contents(self::$root.'/assets/css/design-system.css');
        $this->assertMatchesRegularExpression('/\.ws-auth-visual\{[^}]*flex-direction:column/', $css,
            'the panel stacks the heading and line as blocks');
        $this->assertMatchesRegularExpression('/\.ws-auth-visual img\{\s*display:none/',
            preg_replace('/\s+/', ' ', substr($css, strpos($css, '@media(max-width:880px)'))) ?: '',
            'below 880px the photo is dropped rather than squeezed behind the words');
    }

    public function testThePanelCarriesTheWriteUpAloneAndCentred()
    {
        $src = $this->view('layouts/auth.php');
        $this->assertStringNotContainsString('ws-auth-visual-brand', $src,
            'the logo was removed from the write-up panel; the header above carries the mark');
        $aside = substr($src, (int)strpos($src, '<aside class="ws-auth-visual">'));
        $aside = substr($aside, 0, (int)strpos($aside, '</aside>'));
        $this->assertStringNotContainsString('brand_logo', $aside,
            'no brand mark may be loaded inside the write-up panel');
        $this->assertStringContainsString('ws-auth-visual-copy', $src,
            'the heading, the line and the highlights are wrapped as one write-up block');
        $this->assertStringContainsString('ws-auth-visual-points', $src,
            'the panel carries more than one line — the pitch is followed by the highlights');
        $this->assertStringContainsString('auth_visual_points', $src,
            'the highlights are overridable so the staff door never reads as a sales pitch');

        $css = preg_replace('/\s+/', ' ',
            file_get_contents(self::$root.'/assets/css/design-system.css'));
        $this->assertMatchesRegularExpression('/\.ws-auth-visual\{[^}]*justify-content:center/', $css,
            'the write-up sits in the vertical middle of the panel, not pinned to an edge');
        $this->assertMatchesRegularExpression('/\.ws-auth-visual\{[^}]*text-align:center/', $css,
            'the write-up is centred on the page');
        $this->assertMatchesRegularExpression('/\.ws-auth-visual-copy\{[^}]*align-items:center/', $css,
            'heading, line and highlights stack as one centred group');
        $this->assertMatchesRegularExpression('/\.ws-auth-visual-points\{[^}]*list-style:none/', $css,
            'the highlights are styled paragraphs, not raw bullets');
    }

    /* ================= the staff door is not advertised ================== */

    public function testCustomersAreNotShownTheAdminSignInDoor()
    {
        $login = $this->view('auth/login.php');
        $this->assertStringNotContainsString('admin/login', $login,
            'the customer sign-in form must not link the back-office door');
        $this->assertStringNotContainsString('admin sign-in', $login);

        $announce = $this->view('partials/announcement_bar.php');
        $this->assertStringNotContainsString('Staff sign in at Admin login', $announce,
            'the default ticker no longer points visitors at the staff door');

        // The footer keeps the route (staff still need it once signed in) but
        // only renders it for a back-office role.
        $footer = $this->view('partials/footer.php');
        $this->assertStringContainsString('admin/login', $footer);
        $this->assertMatchesRegularExpression(
            "/SUPER_ADMIN[^)]*ADMIN[^)]*STAFF.*?admin\/login/s", $footer,
            'the staff login link is gated behind a staff role');
    }

    public function testTheStaffDoorHasItsOwnWords()
    {
        $src = file_get_contents(self::$root.'/application/controllers/Auth.php');
        $this->assertStringContainsString("'auth_visual_title' => 'Staff sign-in.'", $src);
        // Both render paths (GET and validation failure) must override the
        // highlights, or the staff panel inherits the customer bullet list.
        $this->assertSame(2, substr_count($src, "'auth_visual_points' => array("),
            'the staff door overrides the highlight list on every path that renders it');
    }

    /* ============================= the artwork =========================== */

    /**
     * The logo files themselves carried the old name. Renaming the words in
     * the markup and leaving `logo.png` reading WINDELSOCIALS is the version
     * of this fix that looks done and is not.
     */
    public function testTheBrandArtworkWasRedrawn()
    {
        $svgs = array('logo.svg', 'logo-dark.svg', 'logo-horizontal.svg',
                      'logo-icon.svg', 'favicon.svg');
        foreach ($svgs as $file) {
            $path = self::$root.'/assets/brand/'.$file;
            $this->assertFileExists($path);
            $src = file_get_contents($path);
            $this->assertStringNotContainsStringIgnoringCase('WINDELSOCIALS', $src, $file);
            if (strpos($file, 'icon') === false && strpos($file, 'favicon') === false) {
                $this->assertStringContainsString('Windels Social Panel', $src,
                    $file.' must carry the current wordmark');
            }
        }

        // The rasterised set has to exist and be a plausible wordmark/mark,
        // because that is what actually renders in a browser and in email.
        $expect = array(
            'logo.png' => array(4.5, 6.0), 'logo-dark.png' => array(4.5, 6.0),
            'logo-horizontal.png' => array(4.5, 6.0), 'logo-white.png' => array(4.5, 6.0),
            'logo-icon.png' => array(0.9, 1.1),
        );
        foreach ($expect as $file => $ratio) {
            $path = self::$root.'/assets/brand/'.$file;
            $this->assertFileExists($path);
            $info = getimagesize($path);
            $this->assertNotFalse($info, $file.' must decode');
            $actual = $info[0] / max(1, $info[1]);
            $this->assertGreaterThanOrEqual($ratio[0], $actual, $file.' aspect');
            $this->assertLessThanOrEqual($ratio[1], $actual, $file.' aspect');
        }

        foreach (array('favicon-16.png', 'favicon-32.png', 'favicon-48.png',
                       'icon-192.png', 'icon-512.png', 'apple-touch-icon.png',
                       'favicon.ico') as $file) {
            $this->assertFileExists(self::$root.'/assets/brand/'.$file);
        }
    }

    /**
     * A logo must render at the height its caller asked for. `.ws-logo` used
     * to pin only `max-height:2.25rem`, so the 40px footer mark drew at 36px
     * and an uploaded wordmark with small intrinsic pixels drew smaller still
     * — the same footer looking tiny on some pages.
     */
    public function testTheLogoRendersAtTheHeightItWasAskedFor()
    {
        $src = $this->view('partials/brand_logo.php');
        $this->assertMatchesRegularExpression(
            '/\$style\s*=\s*\'--ws-logo-h:\'\s*\.\s*\$h/', $src,
            'the requested height must travel to CSS, not just to the attribute');
        $this->assertStringContainsString('style="<?=htmlspecialchars($style)?>"', $src);

        $css = preg_replace('/\s+/', ' ',
            file_get_contents(self::$root.'/assets/css/design-system.css'));
        $this->assertMatchesRegularExpression(
            '/\.ws-logo[^{]*\{[^}]*height:var\(--ws-logo-h/', $css,
            'the stylesheet turns the requested height into a real height');
        $this->assertDoesNotMatchRegularExpression(
            '/\.ws-logo\{[^}]*max-height:2\.25rem/', $css,
            'the old cap silently shrank every mark taller than 36px');

        $footer = $this->view('partials/footer.php');
        $this->assertMatchesRegularExpression("/'height'\s*=>\s*44/", $footer,
            'the footer sign-off mark is the full-size placement');
        $this->assertStringContainsString('ws-footer-logo', $footer);
        $this->assertMatchesRegularExpression('/\.ws-footer-logo\{--ws-logo-h:44px\}/', $css,
            'and the footer size is stated once, in the stylesheet');
    }

    /** The declared aspect ratio must match the file, or the page jumps. */
    public function testTheLogoRatiosMatchTheShippedArtwork()
    {
        $src = $this->view('partials/brand_logo.php');
        $this->assertSame(1, preg_match('/\$ratios = array\(([^)]*)\)/', $src, $m));
        $this->assertMatchesRegularExpression("/'horizontal' => 5\.0625/", $m[1]);

        $info = getimagesize(self::$root.'/assets/brand/logo-horizontal.png');
        $this->assertLessThan(0.02, abs(5.0625 - ($info[0] / $info[1])),
            'the declared ratio and the artwork have drifted apart');
    }

    /* ============================ review photos ========================== */

    public function testTheReviewAvatarsArePhotographs()
    {
        for ($i = 1; $i <= 4; $i++) {
            $path = self::$root.'/assets/images/reviews/reviewer-'.$i.'.jpg';
            $this->assertFileExists($path);
            // The illustrated avatars were tiny flat-colour SVG exports; a
            // photograph carries far more entropy. 40 kB is comfortably above
            // the old files (7–10 kB) and below any real photo.
            $this->assertGreaterThan(40000, filesize($path),
                'reviewer-'.$i.'.jpg looks like the old illustration, not a photo');
            $info = getimagesize($path);
            $this->assertNotFalse($info, 'must decode as an image');
            $this->assertSame('image/jpeg', $info['mime']);
            $this->assertGreaterThanOrEqual(400, $info[0], 'a review photo should not be a thumbnail');
        }
    }

    public function testTheReviewAvatarNamesTheReviewer()
    {
        $src = $this->view('public/shop/product.php');
        $this->assertStringContainsString('alt="<?=htmlspecialchars($r->username)?>"', $src,
            'a review photo with an empty alt tells a screen-reader user nothing');
    }

    /**
     * Both footers credit the designer as "WIL", linked to the WhatsApp chat.
     */
    public function testTheFooterCreditNamesWilAndOpensWhatsApp()
    {
        foreach (array('partials/footer.php', 'partials/app_footer.php') as $file) {
            $src = $this->view($file);
            $this->assertMatchesRegularExpression('#Proudly designed by\s*<a href="https://wa\.me/2348032603032"[^>]*><strong>WIL</strong></a>\.#', $src, $file);
            $this->assertStringContainsString('aria-label="Chat with WIL on WhatsApp', $src, $file);
            $this->assertStringNotContainsString('WINDELS INNOVATIONS LIMITED', $src, $file);
        }
    }

    public function testDashboardMockupCarriesWindelsSocialPanelBranding()
    {
        $legacy = 'Active'.' Digital'.' Hub';
        $svg_path = self::$root.'/assets/images/home/dashboard-mockup.svg';
        $png_path = self::$root.'/assets/images/home/dashboard-mockup.png';
        $this->assertFileExists($svg_path);
        $this->assertFileExists($png_path);

        $svg = file_get_contents($svg_path);
        $this->assertStringContainsString('Windels Social Panel', $svg);
        $this->assertStringContainsString('>W</text>', $svg);
        $this->assertStringContainsString('#WSP-10248', $svg);
        $this->assertStringNotContainsStringIgnoringCase($legacy, $svg);
        $this->assertStringNotContainsString('#ADH-', $svg);
        $this->assertStringNotContainsString('>AD</text>', $svg);

        $info = getimagesize($png_path);
        $this->assertNotFalse($info, 'dashboard-mockup.png must decode');
        $this->assertSame(1280, $info[0]);
        $this->assertSame(800, $info[1]);
        $this->assertSame('image/png', $info['mime']);

        $aurora = $this->view('homepages/aurora/index.php');
        $this->assertSame(2, substr_count($aurora, "dashboard-mockup.png')?>?v=wsp2"),
            'both Aurora mockup placements must carry the cache-busting query');
        $this->assertStringContainsString("?v=wsp2", $this->view('partials/brand_logo.php'));
        $this->assertStringContainsString("?v=wsp2", $this->view('partials/icons_meta.php'));
    }

    public function testNoRetiredBrandRemainsInRepository()
    {
        $legacy = 'Active'.' Digital'.' Hub';
        $legacy_slug = 'active-'.'digital-'.'hub';
        $dirs = array('application', 'assets', 'database', 'docs', 'tools', 'tests', 'cron');
        $text_exts = array('php', 'sql', 'md', 'txt', 'js', 'mjs', 'css', 'svg', 'html', 'json', 'webmanifest', 'xml', 'yml', 'yaml', 'example', 'sh');

        $this->assertFileExists(self::$root.'/docs/windels-social-panel-concept.png');
        $this->assertFileDoesNotExist(self::$root.'/docs/'.$legacy_slug.'-concept.png');

        foreach ($dirs as $dir) {
            if (!is_dir(self::$root.'/'.$dir)) continue;
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(self::$root.'/'.$dir, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $file) {
                $rel = substr($file->getPathname(), strlen(self::$root) + 1);
                $this->assertStringNotContainsStringIgnoringCase($legacy, $rel, 'Retired brand in path '.$rel);
                $this->assertStringNotContainsStringIgnoringCase($legacy_slug, $rel, 'Retired brand slug in path '.$rel);
                if (!$file->isFile()) continue;
                $ext = strtolower($file->getExtension());
                if (!in_array($ext, $text_exts, true)) continue;
                $contents = file_get_contents($file->getPathname());
                $this->assertStringNotContainsStringIgnoringCase(
                    $legacy,
                    $contents,
                    'Retired brand found in '.$rel
                );
                $this->assertStringNotContainsStringIgnoringCase(
                    $legacy_slug,
                    $contents,
                    'Retired brand slug found in '.$rel
                );
            }
        }
    }

    public function testLegacyDatabaseStringsNormaliseToWindelsSocialPanelAtRuntime()
    {
        $legacy = 'Active'.' Digital'.' Hub';
        if (!defined('BASEPATH')) define('BASEPATH', self::$root.'/system/');
        require_once self::$root.'/application/helpers/marvy_helper.php';

        $this->assertSame(
            'What is Windels Social Panel?',
            marvy_replace_legacy_brand('What is '.$legacy.'?')
        );
        $row = (object)array(
            'question' => 'What is '.$legacy.'?',
            'answer'   => $legacy.' is a prepaid digital commerce platform.',
        );
        marvy_replace_legacy_brand_row($row, array('question', 'answer'));
        $this->assertSame('What is Windels Social Panel?', $row->question);
        $this->assertSame('Windels Social Panel is a prepaid digital commerce platform.', $row->answer);

        $sql = file_get_contents(self::$root.'/database/upgrade-branding-windels-social-panel.sql');
        foreach (array('UPDATE settings', 'UPDATE faqs', 'UPDATE managed_pages',
                       'UPDATE announcements', 'UPDATE blog_posts', 'UPDATE email_templates') as $stmt) {
            $this->assertStringContainsString($stmt, $sql);
        }
        $this->assertStringNotContainsString('@legacy_brand', $sql,
            'upgrade SQL statements must be self-contained without session variables that evaluate to NULL when pasted one by one');
    }
}
