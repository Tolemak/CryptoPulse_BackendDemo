<?php

namespace App\Tests;

use PHPUnit\Framework\TestCase;
use Predis\Client;

/**
 * The bootstrap flushes a Redis database, so it must never pick the one the application uses.
 */
final class BootstrapTest extends TestCase
{
    public function testTheApplicationsRedisDatabaseSurvivesTheBootstrap(): void
    {
        $testDatabase = (int) ltrim((string) parse_url($_ENV['REDIS_URL'], PHP_URL_PATH), '/');
        $applicationUrl = (string) preg_replace('#/\d+$#', '/'.($testDatabase % 15 + 1), $_ENV['REDIS_URL']);
        $application = new Client($applicationUrl);
        $application->set('alert:canary', '1');

        try {
            $process = proc_open([PHP_BINARY, __DIR__.'/bootstrap.php'], [], $pipes, env_vars: ['REDIS_URL' => $applicationUrl] + getenv());
            self::assertIsResource($process);
            self::assertSame(0, proc_close($process));

            self::assertSame('1', $application->get('alert:canary'));
        } finally {
            $application->del('alert:canary');
        }
    }
}
