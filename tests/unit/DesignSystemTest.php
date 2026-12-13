<?php
use PHPUnit\Framework\TestCase;

/**
 * Design-system guards (Session 04) — validate token/stylesheet wiring without
 * a browser or Node toolchain.
 */
class DesignSystemTest extends TestCase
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

    public function testTailwindConfigDefinesBrandTokens()
    {
        $cfg = $this->get('tailwind.config.js');
        foreach (array('brand:', 'accent:', 'success:', 'warning:', 'danger:', 'info:') as $token) {
            $this->assertStringContainsString($token, $cfg, "missing token group: {$token}");
        }
        // Core brand colors used across views must be present.
        $this->assertStringContainsString("#1664cc", $cfg); // brand-600
        $this->assertStringContainsString("#1877f2", $cfg); // brand-500
        // Inter + Fraunces are the design-system families.
        $this->assertStringContainsString('Inter', $cfg);
        $this->assertStringContainsString('Fraunces', $cfg);
    }

    public function testDesignSystemCssMirrorsBrandTokens()
    {
        $css = $this->get('assets/css/design-system.css');
        foreach (array('--brand-500', '--brand-600', '--brand-700', '--accent-500',
                        '--success-500', '--warning-500', '--danger-500', '--info-500',
                        '--font-sans', '--font-display', '--shadow-card', '--radius') as $var) {
            $this->assertStringContainsString($var.':', $css, "missing CSS variable {$var}");
        }
        // Component classes the views rely on must exist.
        foreach (array('.btn', '.btn-primary', '.card', '.input', '.badge', '.alert', '.table',
                        '.container', '.nav-link', '.badge-brand', '.btn-secondary') as $cls) {
            $this->assertStringContainsString($cls, $css, "missing component class {$cls}");
        }
    }

    public function testBrandColorsMatchBetweenTailwindAndCss()
    {
        $cfg = $this->get('tailwind.config.js');
        $css = $this->get('assets/css/design-system.css');
        // The brand ramp values must not drift between the two sources.
        foreach (array('1877f2', '1664cc', '1453a8') as $hex) {
            $this->assertStringContainsString('#'.$hex, strtolower($cfg));
            $this->assertStringContainsString('#'.$hex, strtolower($css));
        }
    }

    public function testEveryLayoutLinksBothStylesheets()
    {
        // The canonical head partial owns metadata, the two stylesheets and the
        // font stack so no page can accidentally load a third CSS file. The
        // authenticated shell (layouts/app.php) carries its own <head> for the
        // admin/customer chrome and repeats the same three links.
        $head = $this->get('application/views/partials/head.php');
        foreach (array('assets/css/tailwind.css', 'assets/css/design-system.css', 'partials/web_fonts') as $needle) {
            $this->assertStringContainsString($needle, $head, 'partials/head.php must link '.$needle);
        }
        foreach (array('main', 'auth') as $layout) {
            $src = $this->get("application/views/layouts/{$layout}.php");
            $this->assertStringContainsString('partials/head', $src, "{$layout} must render through partials/head.php");
        }
        $app = $this->get('application/views/layouts/app.php');
        foreach (array('assets/css/tailwind.css', 'assets/css/design-system.css', 'partials/web_fonts') as $needle) {
            $this->assertStringContainsString($needle, $app, 'layouts/app.php must link '.$needle);
        }
        $appTheme = $this->get('application/views/layouts/app_theme.php');
        $this->assertStringContainsString('partials/web_fonts', $appTheme);

        $fonts = $this->get('application/views/partials/web_fonts.php');
        $this->assertStringContainsString('document.createElement', $fonts);
        $this->assertStringContainsString('csp_nonce_attr()', $fonts);
        $this->assertStringNotContainsString('onload=', $fonts,
            'inline HTML event handlers are blocked by the application CSP');
        $this->assertStringContainsString("link.media = 'print'", $fonts);
    }

    public function testStyleguideIsRoutedAndRendered()
    {
        $routes = $this->get('application/config/routes.php');
        $this->assertStringContainsString("'design-system'", $routes);
        $this->assertStringContainsString('home/styleguide', $routes);

        $home = $this->get('application/controllers/Home.php');
        $this->assertStringContainsString('function styleguide', $home);

        $view = $this->get('application/views/public/styleguide.php');
        // The styleguide should showcase the core component classes.
        foreach (array('btn-primary', 'card-title', 'badge-brand', 'alert-success', 'class="table"') as $needle) {
            $this->assertStringContainsString($needle, $view);
        }
    }

    public function testBuiltTailwindArtifactShipsWithTheRepo()
    {
        // The compiled Tailwind bundle ships in the repository (fresh checkouts
        // and no-Node deployments must never 404 the stylesheet the layouts
        // link). It is rebuilt at CI/deploy time with `npm run build:css` and
        // must stay in sync — design-system.css remains the component-level
        // fallback that keeps the shell usable even without it.
        $this->assertFileExists(self::$root.'/assets/css/tailwind.css');
        $css = $this->get('assets/css/tailwind.css');
        $this->assertGreaterThan(10000, strlen($css), 'tailwind.css looks empty/truncated');
        $this->assertStringContainsString('.bg-surface', $css,
            'tailwind.css must contain the utility classes the layouts use');
        $this->assertStringNotContainsString('@tailwind', $css,
            'tailwind.css must be the compiled output, not the source');
        // The tracked-file check needs a git binary; the WASM offline runner has
        // none. CI runs this test with git and enforces it.
        $is_wasm = function_exists('marvy_runtime_is_wasm') && marvy_runtime_is_wasm();
        if (function_exists('exec') && !$is_wasm) {
            exec('git -C '.escapeshellarg(self::$root).' ls-files --error-unmatch assets/css/tailwind.css 2>/dev/null', $out, $rc);
            $this->assertSame(0, $rc, 'assets/css/tailwind.css must be tracked in git');
        }
    }

    public function testPackageJsonExposesBuildScripts()
    {
        $pkg = json_decode($this->get('package.json'), true);
        $this->assertIsArray($pkg);
        $this->assertArrayHasKey('build:css', $pkg['scripts']);
        $this->assertArrayHasKey('watch:css', $pkg['scripts']);
        $this->assertSame('tailwindcss -i ./assets/css/app.css -o ./assets/css/tailwind.css --minify', $pkg['scripts']['build:css']);
        $this->assertArrayHasKey('tailwindcss', $pkg['devDependencies']);
    }

    public function testHomepagesUseDesignSystemAndRemainDistinct()
    {
        $aurora = $this->get('application/views/homepages/aurora/index.php');
        $nexus  = $this->get('application/views/homepages/nexus/index.php');
        $pulse  = $this->get('application/views/homepages/pulse/index.php');

        // Each uses shared component classes.
        foreach (array($aurora, $nexus, $pulse) as $html) {
            $this->assertStringContainsString('btn', $html);
            $this->assertStringContainsString('container', $html);
        }
        // Distinct identities preserved.
        $this->assertStringContainsString('gradient-text', $aurora);
        $this->assertStringContainsString('#0b0f1a', $nexus);
        $this->assertStringContainsString('22d3ee', $nexus);
        $this->assertStringContainsString('ws-pulse-search', $pulse);
        $this->assertStringContainsString('btn-danger', $pulse);
    }

    public function testMarketplaceGridIsFourAcrossOnDesktopAndTwoOnMobile()
    {
        $css = $this->get('assets/css/design-system.css');

        // Four products per row on desktop and laptop. The column count is not
        // left to auto-fit: an auto-fit track count changes with the viewport
        // and the browser's zoom, so the shop row would silently become three.
        $this->assertMatchesRegularExpression(
            '/\.ws-product-grid\s*\{[^}]*grid-template-columns:\s*repeat\(4,\s*minmax\(0,\s*1fr\)\)/',
            $css,
            'the product grid must put four products on one desktop row'
        );
        $this->assertMatchesRegularExpression(
            '/@media\s*\(max-width:\s*1023px\)\s*\{\s*\.ws-product-grid\s*\{[^}]*repeat\(2,/',
            $css,
            'the product grid must drop to two per row on phones and tablets'
        );

        // The shop and the vendor catalogue used the marketing card grid, whose
        // breakpoint belongs to the landing pages. They must use the product
        // grid so the four/two rule is the one that applies.
        foreach (array(
            'application/views/public/shop/index.php',
            'application/views/public/shop/gift_cards.php',
            'application/views/dashboard/marketplace/index.php',
        ) as $rel) {
            $src = $this->get($rel);
            $this->assertStringContainsString('ws-product-grid', $src, $rel.' must use the product grid');
            $this->assertStringContainsString('ws-product-card', $src, $rel.' cards must carry the product-card class');
            $this->assertStringNotContainsString('ws-landing-cards', $src, $rel.' must not use the marketing card grid');
        }
    }

    public function testNothingMovesOnHover()
    {
        // Hover feedback is colour, border and shadow only. A card, tile, link
        // or icon that translates, scales, rotates or gains a perspective on
        // :hover shifts out from under the pointer, so the click lands where
        // the control used to be — that is what made the marketplace listing
        // editor feel like it was fighting the vendor.
        foreach (array('assets/css/design-system.css', 'assets/css/marketing.css') as $file) {
            $css = $this->get($file);
            preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
            foreach ($rules as $rule) {
                if (strpos($rule[1], ':hover') === false) {
                    continue;
                }
                $moves = preg_match(
                    '/transform\s*:\s*(?!none\b)[^;]*(translate|scale|rotate|perspective)/i',
                    $rule[2]
                );
                $this->assertSame(0, $moves, $file.' still moves on hover: '
                    .trim(preg_replace('/\s+/', ' ', $rule[1])));
            }
        }
    }

    public function testSharedDepthCoversEveryAreaWithoutMovingControls()
    {
        $css = $this->get('assets/css/design-system.css');
        $marketing = $this->get('assets/css/marketing.css');
        $auth = $this->get('application/views/layouts/auth.php');

        // All authenticated pages use one shell; public and auth layouts also
        // load the design system. Depth is a box-shadow, never motion: a card
        // that translates or tilts on hover drags its buttons out from under
        // the pointer, which is exactly what obstructed the marketplace
        // listing editor's Save control.
        foreach (array('.ws-app-content .card:hover', '.ws-public-shell main .card:hover') as $needle) {
            $this->assertStringContainsString($needle, $css);
        }
        $this->assertStringNotContainsString('rotateX(.55deg)', $css,
            'hovering a card must not tilt it in 3D');
        $this->assertStringNotContainsString('perspective(1100px)', $css,
            'hovering a card must not put it in a 3D perspective');
        $this->assertStringContainsString('Staff screens never move', $css,
            'the staff opt-out must stay explicit');
        $this->assertStringContainsString('transform: none !important', $css,
            'staff cards must be pinned, not merely left untransitioned');
        $this->assertStringContainsString('ws-no-motion', $css,
            'marketplace staff screens must opt out of all motion');
        foreach (array('app', 'app_theme') as $layout) {
            $src = $this->get('application/views/layouts/'.$layout.'.php');
            $this->assertStringContainsString('admin/marketplace|dashboard/marketplace', $src,
                "layouts/{$layout}.php must flag both marketplace editors as motion-free");
            $this->assertStringContainsString('ws-no-motion', $src,
                "layouts/{$layout}.php must add the ws-no-motion body class");
        }
        // The submit spinner is the one animation the pin must not freeze: a
        // still spinner on a saving form reads as a hung save.
        $this->assertStringContainsString('.ws-app-content *:not(.spinner)', $css);
        $this->assertStringContainsString('animation: ws-spin', $css);
        $this->assertStringContainsString('.ws-landing-hero-visual img', $marketing);
        $this->assertStringContainsString('rotateY(-6deg)', $marketing);
        $this->assertStringContainsString('ws-auth-form-card', $auth);
        $this->assertStringContainsString('prefers-reduced-motion', $css);
        $this->assertStringContainsString('prefers-reduced-motion', $marketing);
    }

    public function testReducedMotionIsRespected()
    {
        $css = $this->get('assets/css/design-system.css');
        $this->assertStringContainsString('prefers-reduced-motion', $css);
    }
}
