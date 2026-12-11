<?php
/**
 * Exercise the application's shared rate limiter against a disposable Redis.
 *
 *   php tools/redis_limiter_check.php [autoload.php] [host] [port]
 *
 * CI uses the production Composer autoloader and its Redis service. The test
 * creates and deletes one random key; never point it at a production server.
 */
$root = dirname(__DIR__);
$autoload = $argv[1] ?? $root.'/vendor/autoload.php';
$host = $argv[2] ?? '127.0.0.1';
$port = isset($argv[3]) ? (int)$argv[3] : 6379;
if (!is_file($autoload)) {
    fwrite(STDERR, "Composer autoloader not found: {$autoload}\n");
    exit(1);
}
require_once $autoload;
define('BASEPATH', $root.'/system/');
define('APPPATH', $root.'/application/');

class RedisLimiterTestConfig {
    private $host;
    private $port;
    public function __construct($host, $port) { $this->host = $host; $this->port = $port; }
    public function item($key) {
        return $key === 'redis' ? array('enabled' => true, 'host' => $this->host, 'port' => $this->port) : null;
    }
}
function &get_instance() { return $GLOBALS['redis_limiter_test_ci']; }
function log_message($level, $message) { fwrite(STDERR, "{$level}: {$message}\n"); }
function verify_redis_limiter($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

require_once $root.'/application/libraries/ApiRateLimiter.php';
$GLOBALS['redis_limiter_test_ci'] = (object)array('config' => new RedisLimiterTestConfig($host, $port));
$dir = sys_get_temp_dir().'/marvy-redis-limiter-'.bin2hex(random_bytes(8));
putenv('VP_RATELIMIT_PATH='.$dir);
$bucket = 'integration:'.bin2hex(random_bytes(16));
$key = 'marvy:rl:60:'.md5($bucket);
$client = null;
$status = 0;

try {
    $client = new Predis\Client(array('scheme' => 'tcp', 'host' => $host, 'port' => $port, 'timeout' => 1.0));
    $client->ping(); // an absent server must fail this check, not fall back
    $first = new ApiRateLimiter();
    $second = new ApiRateLimiter();
    $one = $first->check($bucket, 2, 60);
    $two = $second->check($bucket, 2, 60);
    $peek = $first->peek($bucket, 2, 60);
    $three = $second->check($bucket, 2, 60);
    verify_redis_limiter($one['allowed'] && $one['remaining'] === 1, 'first request should be allowed');
    verify_redis_limiter($two['allowed'] && $two['remaining'] === 0, 'second instance must share the counter');
    verify_redis_limiter(!$peek['allowed'], 'peek must see the shared counter without consuming it');
    verify_redis_limiter(!$three['allowed'] && $three['retry_after'] > 0, 'third request must be rate limited');
    verify_redis_limiter((int)$client->get($key) === 3, 'the counter must be in Redis, not a local fallback file');
    $ttl = (int)$client->ttl($key);
    verify_redis_limiter($ttl > 0 && $ttl <= 60, 'the shared counter must expire');
    echo "Redis rate limiter: shared counter, peek and expiry passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Redis rate limiter check failed: ".$e->getMessage()."\n");
    $status = 1;
} finally {
    if ($client !== null) {
        try { $client->del(array($key)); } catch (Throwable $e) { /* disposable server */ }
    }
    foreach (glob($dir.'/*') ?: array() as $file) @unlink($file);
    @rmdir($dir);
}
exit($status);
