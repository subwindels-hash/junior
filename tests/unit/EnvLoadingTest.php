<?php
use PHPUnit\Framework\TestCase;
require_once dirname(__DIR__, 2).'/application/core/Env.php';

class EnvLoadingTest extends TestCase
{
    private function boot($text, array $process, callable $check) {
        $savedEnv = $_ENV; $savedServer = $_SERVER; $savedProcess = getenv();
        $reflection = new ReflectionClass('Env'); $savedProperties = array();
        foreach (array('booted', 'root', 'load_report') as $name) {
            $p = $reflection->getProperty($name); $p->setAccessible(true);
            $savedProperties[$name] = $p->getValue();
            $p->setValue(null, $name === 'booted' ? false : ($name === 'load_report' ? array() : null));
        }
        $root = sys_get_temp_dir().'/env-loading-'.bin2hex(random_bytes(6));
        mkdir($root, 0700);
        if ($text !== null) file_put_contents($root.'/.env', $text);
        try {
            foreach (array_keys(getenv()) as $name) putenv($name);
            $_ENV = array(); $_SERVER = array();
            foreach ($process as $name => $value) {
                putenv($name.'='.$value); $_ENV[$name] = $_SERVER[$name] = $value;
            }
            Env::bootstrap($root);
            $check();
        } finally {
            foreach (array_keys(getenv()) as $name) putenv($name);
            foreach ($savedProcess as $name => $value) putenv($name.'='.$value);
            $_ENV = $savedEnv; $_SERVER = $savedServer;
            foreach ($savedProperties as $name => $value) {
                $p = $reflection->getProperty($name); $p->setAccessible(true); $p->setValue(null, $value);
            }
            $this->removeFixture($root);
        }
    }
    private function removeFixture($path) {
        if (!is_dir($path)) { unlink($path); return; }
        foreach (scandir($path) as $entry) if ($entry !== '.' && $entry !== '..') $this->removeFixture($path.'/'.$entry);
        rmdir($path);
    }
    public function testBlankPortableHostingSecretsDoNotSuppressPopulatedDotEnv() {
        $key = str_repeat('k', 64); $auth = str_repeat('a', 64);
        $this->boot('VP_ENCRYPTION_KEY='.$key."\nVP_AUTH_SECRET=".$auth, array('VP_ENCRYPTION_KEY' => '', 'VP_AUTH_SECRET' => ''), function () use ($key, $auth) {
            $this->assertSame($key, Env::get('ENCRYPTION_KEY'));
            $this->assertSame($key, getenv('ENCRYPTION_KEY'));
            $this->assertSame($auth, getenv('APP_KEY'));
        });
    }
    public function testBlankCanonicalHostingSecretsDoNotBlockPortableAliases() {
        $key = str_repeat('k', 64); $auth = str_repeat('a', 64);
        $this->boot('VP_ENCRYPTION_KEY='.$key."\nVP_AUTH_SECRET=".$auth."\nVP_SETUP_TOKEN=".str_repeat('s', 64),
            array('ENCRYPTION_KEY' => '', 'APP_KEY' => '', 'SETUP_TOKEN' => ''), function () use ($key, $auth) {
                $this->assertSame($key, getenv('ENCRYPTION_KEY'));
                $this->assertSame($auth, getenv('APP_KEY'));
                $this->assertSame(str_repeat('s', 64), getenv('SETUP_TOKEN'));
            });
    }
    public function testBlankCanonicalHostingValueCanBeFilledFromCanonicalDotEnv() {
        $this->boot('ENCRYPTION_KEY='.str_repeat('c', 64), array('ENCRYPTION_KEY' => ''), function () {
            $this->assertSame(str_repeat('c', 64), Env::get('ENCRYPTION_KEY'));
        });
    }
    public function testNonemptyServerSecretsAreNeverReplacedByFileValues() {
        $this->boot('VP_ENCRYPTION_KEY='.str_repeat('f', 64)."\nVP_AUTH_SECRET=".str_repeat('g', 64),
            array('VP_ENCRYPTION_KEY' => str_repeat('p', 64), 'VP_AUTH_SECRET' => str_repeat('q', 64)), function () {
                $this->assertSame(str_repeat('p', 64), Env::get('ENCRYPTION_KEY'));
                $this->assertSame(str_repeat('q', 64), getenv('APP_KEY'));
            });
    }
    public function testNonemptyCanonicalServerSecretRetainsItsValue() {
        $this->boot('ENCRYPTION_KEY='.str_repeat('f', 64)."\nAPP_KEY=".str_repeat('g', 64),
            array('ENCRYPTION_KEY' => str_repeat('p', 64), 'APP_KEY' => str_repeat('q', 64)), function () {
                $this->assertSame(str_repeat('p', 64), Env::get('ENCRYPTION_KEY'));
                $this->assertSame(str_repeat('q', 64), getenv('APP_KEY'));
            });
    }
    public function testEmptyDatabasePasswordRetainsItsExistingPrecedence() {
        $this->boot("DB_PASSWORD=file-password\nVP_DB_NAME=file-name", array('DB_PASSWORD' => '', 'DB_NAME' => 'server-name'), function () {
            $this->assertSame('', getenv('DB_PASSWORD'));
            $this->assertSame('server-name', getenv('DB_NAME'));
        });
    }
    public function testUtf8BomDoesNotHideTheFirstEncryptionKey() {
        $this->boot("\xef\xbb\xbfVP_ENCRYPTION_KEY=".str_repeat('b', 64), array(), function () {
            $this->assertSame(str_repeat('b', 64), Env::get('ENCRYPTION_KEY'));
        });
    }
    public function testWhitespaceOnlyPortableHostingSecretDoesNotHideFileKey() {
        $this->boot('VP_ENCRYPTION_KEY='.str_repeat('w', 64), array('VP_ENCRYPTION_KEY' => " \t "), function () {
            $this->assertSame(str_repeat('w', 64), Env::get('ENCRYPTION_KEY'));
        });
    }
    public function testWhitespacePortableAliasDoesNotHideValidCanonicalKey() {
        $this->boot('ENCRYPTION_KEY='.str_repeat('c', 64), array('VP_ENCRYPTION_KEY' => " \t "), function () {
            $this->assertSame(str_repeat('c', 64), Env::get('ENCRYPTION_KEY'));
        });
    }
    public function testWhitespaceCanonicalSecretsCanBeFilledFromAliases() {
        $this->boot('VP_ENCRYPTION_KEY='.str_repeat('w', 64)."\nVP_AUTH_SECRET=".str_repeat('a',64)."\nVP_SETUP_TOKEN=".str_repeat('s',64),
            array('ENCRYPTION_KEY' => '   ', 'APP_KEY' => '   ', 'SETUP_TOKEN' => '   '), function () {
                $this->assertSame(str_repeat('w', 64), getenv('ENCRYPTION_KEY'));
                $this->assertSame(str_repeat('a', 64), getenv('APP_KEY'));
                $this->assertSame(str_repeat('s', 64), getenv('SETUP_TOKEN'));
            });
    }
    public function testWhitespaceDatabasePasswordIsNotReplacedOrTrimmed() {
        $this->boot("DB_PASSWORD=file-password", array('DB_PASSWORD' => '   '), function () {
            $this->assertSame('   ', getenv('DB_PASSWORD'));
            $this->assertSame('   ', Env::get('DB_PASSWORD'));
        });
    }
    public function testUserProductionConfigShapePassesWithoutChangingKeys() {
        // Same setting names, quoting, punctuation and key lengths as supplied
        // by the operator; deliberately NOT their live credentials.
        $key = hash('sha256', 'synthetic-install-encryption');
        $auth = hash('sha256', 'synthetic-install-auth');
        $text = "CI_ENV=production\nVP_BASE_URL=https://panel.example.test/\n"
            ."VP_DB_HOST=localhost\nVP_DB_NAME=account_panel\nVP_DB_USER=account_panel\n"
            ."VP_DB_PASS='synthetic;+password;N'\nVP_ENCRYPTION_KEY=".$key."\nVP_AUTH_SECRET=".$auth."\n";
        if (!defined('BASEPATH')) define('BASEPATH', dirname(__DIR__, 2).'/system/');
        if (!defined('APPPATH')) define('APPPATH', dirname(__DIR__, 2).'/application/');
        require_once APPPATH.'libraries/EncryptionService.php';
        $this->boot($text, array(), function () use ($key, $auth) {
            $this->assertSame($key, EncryptionService::resolve_key('production'));
            $this->assertSame($auth, getenv('APP_KEY'));
            $this->assertSame('synthetic;+password;N', getenv('DB_PASSWORD'));
            $this->assertSame('production', getenv('APP_ENV'));
        });
    }
    public function testMissingFileStatusComesFromTheActualBootstrap() {
        $this->boot(null, array(), function () {
            $r = Env::configuration_status();
            $this->assertTrue($r['bootstrap_ran']);
            $this->assertSame('missing', $r['env_file']);
            $this->assertFalse($r['file_encryption_key_present']);
            $this->assertFalse($r['effective_encryption_key_present']);
            $this->assertStringContainsString('domain document root', Env::configuration_guidance());
        });
    }
    public function testBootstrapStatusDoesNotExposeCredentialsPathsOrLengths() {
        $key = str_repeat('private-test-key-', 4);
        $this->boot('VP_ENCRYPTION_KEY='.$key."\nVP_DB_PASS=private-db-password\nVP_SETUP_TOKEN=private-setup-token", array(), function () use ($key) {
            $r = Env::configuration_status();
            $this->assertSame('env-loader-2', $r['loader_revision']);
            $this->assertSame('readable', $r['env_file']);
            $this->assertTrue($r['file_encryption_key_present']);
            $this->assertTrue($r['effective_encryption_key_present']);
            $json = json_encode($r);
            foreach (array($key, 'private-db-password', 'private-setup-token', Env::root(), 'length') as $secret) {
                $this->assertStringNotContainsString($secret, $json);
            }
        });
    }
    public function testBadEncodingAndEscapedNamesHaveSpecificBootGuidance() {
        $this->boot("\xff\xfeV\0P\0", array(), function () {
            $this->assertTrue(Env::configuration_status()['unsupported_encoding']);
            $this->assertStringContainsString('UTF-8', Env::configuration_guidance());
        });
        $this->boot('VP\\_ENCRYPTION\\_KEY='.str_repeat('w',64), array(), function () {
            $this->assertTrue(Env::configuration_status()['escaped_setting_names']);
            $this->assertStringContainsString('backslashes', Env::configuration_guidance());
            $this->assertFalse(Env::configuration_status()['effective_encryption_key_present']);
        });
    }
    public function testMissingFileDoesNotOverrideARealInjectedKey() {
        $key = str_repeat('p', 64);
        $this->boot(null, array('ENCRYPTION_KEY' => $key), function () use ($key) {
            $this->assertSame($key, Env::get('ENCRYPTION_KEY'));
            $this->assertSame('missing', Env::configuration_status()['env_file']);
            $this->assertTrue(Env::configuration_status()['effective_encryption_key_present']);
        });
    }
    public function testMissingSecretIsStillRefusedInProductionRatherThanGenerated() {
        if (!defined('BASEPATH')) define('BASEPATH', dirname(__DIR__, 2).'/system/');
        if (!defined('APPPATH')) define('APPPATH', dirname(__DIR__, 2).'/application/');
        require_once APPPATH.'libraries/EncryptionService.php';
        $this->boot("VP_ENCRYPTION_KEY=\n", array('VP_ENCRYPTION_KEY' => ''), function () {
            $refused = false;
            try { EncryptionService::resolve_key('production'); } catch (RuntimeException $e) { $refused = true; }
            $this->assertTrue($refused);
            $this->assertNull(Env::get('ENCRYPTION_KEY'));
        });
    }
    public function testPopulatedKeyActuallyPassesProductionEncryptionValidation() {
        if (!defined('BASEPATH')) define('BASEPATH', dirname(__DIR__, 2).'/system/');
        if (!defined('APPPATH')) define('APPPATH', dirname(__DIR__, 2).'/application/');
        require_once APPPATH.'libraries/EncryptionService.php';
        $this->boot('VP_ENCRYPTION_KEY='.str_repeat('z', 64), array('VP_ENCRYPTION_KEY' => ''), function () {
            $this->assertSame(str_repeat('z', 64), EncryptionService::resolve_key('production'));
        });
    }
}
