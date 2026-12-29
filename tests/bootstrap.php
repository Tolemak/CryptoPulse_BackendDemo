<?php

use Predis\Client;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

// Never REDIS_URL from the environment: that is the application's database, and this one gets flushed.
$redisUrl = $_SERVER['TEST_REDIS_URL'] ?? $_ENV['TEST_REDIS_URL'] ?? 'redis://localhost:6379/1';
$database = (int) ltrim((string) parse_url($redisUrl, PHP_URL_PATH), '/');
if (0 === $database) {
    throw new RuntimeException('Tests need a dedicated non-zero Redis database in TEST_REDIS_URL.');
}
$_ENV['REDIS_URL'] = $_SERVER['REDIS_URL'] = $redisUrl;
putenv('REDIS_URL='.$redisUrl);
(new Client($redisUrl))->flushdb();

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}
