<?php
use PHPUnit\Framework\TestCase;

/**
 * Public-site content and navigation contracts.
 */
class PublicSiteContentTest extends TestCase
{
    private static $root;

    public static function setUpBeforeClass(): void
    {
        self::$root = dirname(dirname(__DIR__));
    }

    private function view($rel)
    {
        return file_get_contents(self::$root.'/application/views/'.$rel);
    }

    /**
     * Contact details come from Admin → Settings, never from the template.
     *
     * /about printed four hardcoded strings — business name, email, a fixed
     * "Ibadan, Oyo State, Nigeria" address and a fixed "8am - 10pm Daily"
     * hours line. Changing the address in Settings updated /contact and left
     * /about advertising the old one, which is the reported bug. Both pages
     * must read the operator's values through contact_details().
     */
    public function testContactDetailsAreNeverHardcodedInTheAboutPage()
    {
        $html = $this->view('public/about.php');

        // The specific values that were baked in and went stale.
        $this->assertStringNotContainsString('Ibadan', $html,
            'the About page must not name a fixed city');
        $this->assertStringNotContainsString('8am - 10pm', $html,
            'the About page must not print fixed support hours');
        $this->assertStringNotContainsString('admin@windelssocialpanel.com', $html,
            'the About page must not hardcode the support address');

        // ...and it must actually read the operator's settings instead.
        $this->assertStringContainsString('$contact_details', $html,
            'the About page must render the settings-driven contact details');
        $this->assertStringContainsString("\$cd['address']", $html);
        $this->assertStringContainsString("\$cd['hours']", $html);
        $this->assertStringContainsString('$support_email', $html);
    }

    /** The About page is given those values by its controller. */
    public function testTheAboutControllerPassesContactDetails()
    {
        $src = file_get_contents(self::$root.'/application/controllers/Home.php');
        $this->assertMatchesRegularExpression(
            '/function about\(\).*?contact_details/s',
            $src,
            'about() must pass contact_details() to the view, or the view has nothing to read'
        );
        // The style of bug this replaces: about() calling render_page() with a
        // static meta line and no variables at all.
        $this->assertDoesNotMatchRegularExpression(
            '/function about\(\).*?render_page\(\'about\'/s',
            $src
        );
    }

    /** A stale city must not survive in the contact page's search snippet. */
    public function testTheContactMetaDescriptionIsNotPinnedToACity()
    {
        $src = file_get_contents(self::$root.'/application/controllers/Home.php');
        $this->assertStringNotContainsString('Based in Ibadan', $src,
            'the contact meta description must follow the configured address');
    }

    public function testLegalPagesAreNoLongerStubs()
    {
        foreach (array('public/terms.php', 'public/privacy.php', 'public/refund_policy.php', 'public/acceptable_use.php', 'public/about.php', 'public/pricing.php') as $rel) {
            $html = $this->view($rel);
            $this->assertGreaterThan(800, strlen($html), $rel.' is still a stub');
            $this->assertStringNotContainsString('lorem ipsum', strtolower($html), $rel);
        }
        $this->assertStringContainsString('id="acceptance"', $this->view('public/terms.php'));
        $this->assertStringContainsString('Information collected', $this->view('public/privacy.php'));
        $this->assertStringContainsString('Contact sales', $this->view('public/pricing.php'));
        $this->assertStringContainsString('spending balance', strtolower($this->view('public/refund_policy.php')));
    }

    public function testWindelsCompanyAndComplianceContentIsPublishedAcrossPublicPages()
    {
        $home_controller = file_get_contents(self::$root.'/application/controllers/Home.php');
        $home_title = 'Windels Social Panel - Airtime, Data, Bills, Gift Cards & Crypto, All In One Place';
        $home_lede = 'Windels Social Panel is a trusted digital services platform in Nigeria. Buy airtime, data bundles, pay electricity bills, trade gift cards, and buy/sell crypto quickly and securely. Fast. Safe. Reliable.';
        $this->assertStringContainsString($home_title, $home_controller);
        $this->assertStringContainsString($home_lede, $home_controller);
        foreach (array('aurora', 'nexus', 'pulse') as $theme) {
            $home = $this->view('homepages/'.$theme.'/index.php');
            foreach (array('Buy Airtime', 'Trade Gift Card', 'Buy Data') as $label) {
                $this->assertStringContainsString($label, $home, $theme.' missing '.$label);
            }
        }

        $services = $this->view('public/services/index.php');
        foreach (array('Airtime Top-Up', 'Data Bundles', 'Utility Bills Payment', 'Gift Card Trading',
                       'Cryptocurrency Exchange', 'Why choose us') as $label) {
            $this->assertStringContainsString($label, $services);
        }
        $contact = $this->view('public/contact.php');
        $this->assertStringContainsString('admin@windelssocialpanel.com', $contact);
        $this->assertStringContainsString('Message us on WhatsApp', $contact);
        $this->assertStringContainsString('Ibadan, Oyo State, Nigeria', $home_controller);
        $this->assertStringContainsString('8am - 10pm Daily', $home_controller);
        require_once self::$root.'/application/libraries/SettingsService.php';
        $contact_phone_setting = SettingsService::schema()['contact_phone'];
        $this->assertSame('WhatsApp / public phone number', $contact_phone_setting[2]);
        $this->assertStringContainsString('+234...', $contact_phone_setting[3]);

        $terms = $this->view('public/terms.php');
        $privacy = $this->view('public/privacy.php');
        $this->assertStringContainsString('Quick summary.', $terms);
        $this->assertStringContainsString('Quick summary.', $privacy);
        $footer = $this->view('partials/footer.php');
        $this->assertStringContainsString('Your trusted partner for Airtime, Data, Bills, Gift Cards &amp; Crypto.', $footer);
        $this->assertStringContainsString('© 2026 Windels Social Panel. All Rights Reserved.', $footer);
    }

    public function testFaqKeepsTicketLinkAndDetails()
    {
        $faq = $this->view('public/faq.php');
        $this->assertStringContainsString('dashboard/tickets', $faq);
        $this->assertStringContainsString('<details', $faq);
        $this->assertStringContainsString('ws-faq-search', $faq);
    }

    /**
     * The FAQ intro used to sit in a two-column `.ws-hero-split` grid whose
     * second cell was empty, so the kicker, heading, lede and search box hugged
     * the left edge — and the grid's two wrappers were never closed, leaving
     * the browser to guess where the hero ended. It is now one centred column.
     */
    public function testFaqIntroIsACentredBalancedBlock()
    {
        $faq = $this->view('public/faq.php');
        $this->assertStringContainsString('ws-faq-hero', $faq);
        $this->assertStringNotContainsString('ws-hero-split', $faq,
            'a split grid with one child left half the hero empty');

        $start = strpos($faq, '<section class="ws-page-hero">');
        $end   = strpos($faq, '<section class="ws-section-sm">');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $hero = substr($faq, $start, $end - $start);
        $this->assertSame(substr_count($hero, '<div'), substr_count($hero, '</div>'),
            'every wrapper in the FAQ hero must be closed');
        $this->assertSame(substr_count($hero, '<section'), substr_count($hero, '</section>'));

        $css = preg_replace('/\s+/', ' ',
            file_get_contents(self::$root.'/assets/css/design-system.css'));
        $this->assertMatchesRegularExpression('/\.ws-faq-hero\{[^}]*margin-inline:auto/', $css);
        $this->assertMatchesRegularExpression('/\.ws-faq-hero\{[^}]*text-align:center/', $css);
        $this->assertMatchesRegularExpression(
            '/\.ws-faq-hero \.ws-searchwrap\{[^}]*margin-inline:auto/', $css,
            'the search box centres with the words above it');
    }

    public function testNavAndFooterHaveNoHashPlaceholders()
    {
        // partials/public_nav.php is a backward-compatible wrapper for the
        // canonical navbar partial, so the source contract lives in navbar.php.
        foreach (array('partials/navbar.php', 'partials/footer.php') as $rel) {
            $html = $this->view($rel);
            $this->assertStringNotContainsString('href="#"', $html, $rel);
            $this->assertStringContainsString('site_url(', $html);
        }
        $footer = $this->view('partials/footer.php');
        foreach (array('terms', 'privacy', 'contact', 'faq', 'services', 'admin/login') as $path) {
            $this->assertStringContainsString($path, $footer, 'footer missing '.$path);
        }
    }

    public function testPublicLayoutHasSeoTagsAndAssistant()
    {
        // layouts/public.php is a compat wrapper around layouts/main.php, the
        // real public shell: SEO lives in partials/head.php, the assistant in
        // partials/chatbot.php (-> site_operator.php), nav in partials/header.
        $wrapper = $this->view('layouts/public.php');
        $this->assertStringContainsString('layouts/main', $wrapper);
        $layout = $this->view('layouts/main.php');
        $this->assertStringContainsString('partials/head', $layout);
        $this->assertStringContainsString('partials/chatbot', $layout);
        $this->assertStringContainsString('partials/header', $layout);
        $this->assertStringContainsString('partials/footer', $layout);
        $head = $this->view('partials/head.php');
        $this->assertStringContainsString('og:title', $head);
        $this->assertStringContainsString('canonical', $head);
    }

    public function testAuthPagesHavePasswordToggleAndTerms()
    {
        $this->assertStringContainsString('data-password-toggle', $this->view('auth/login.php'));
        $this->assertStringContainsString('remember', $this->view('auth/login.php'));
        $this->assertStringContainsString('name="terms"', $this->view('auth/register.php'));
        $this->assertFileExists(self::$root.'/application/views/auth/admin_login.php');
        $admin = $this->view('auth/admin_login.php');
        $this->assertStringContainsString('Staff', $admin);
    }

    public function testHomepagesDoNotInventCustomerCounts()
    {
        foreach (array('aurora', 'nexus', 'pulse') as $name) {
            $html = $this->view('homepages/'.$name.'/index.php');
            $this->assertStringNotContainsString('50,000+', $html, $name);
            $this->assertStringNotContainsString('12,000+', $html, $name);
            $this->assertStringNotContainsString('2M+', $html, $name);
            $this->assertStringNotContainsString('99.8%', $html, $name);
        }
    }

    public function testDesignSystemDocumentsLiveClasses()
    {
        $page = $this->view('public/styleguide.php');
        $css  = file_get_contents(self::$root.'/assets/css/design-system.css');
        foreach (array('btn-primary', 'card-title', 'alert-danger', 'badge-success', 'ws-assistant') as $cls) {
            $this->assertStringContainsString($cls, $page);
            $this->assertStringContainsString('.'.$cls, $css);
        }
    }

    public function testFourOhFourOverrideAndAssistantRoutes()
    {
        $routes = file_get_contents(self::$root.'/application/config/routes.php');
        $this->assertStringContainsString("'home/not_found'", $routes);
        $this->assertStringContainsString("'assistant'", $routes);
        $this->assertStringContainsString("['admin/login'] = 'auth/admin_login'", $routes);
        $home = file_get_contents(self::$root.'/application/controllers/Home.php');
        $this->assertStringContainsString('function not_found', $home);
        $this->assertStringContainsString('Faq_model', $home);
        $auth = file_get_contents(self::$root.'/application/controllers/Auth.php');
        $this->assertStringContainsString('function admin_login', $auth);
    }
}
