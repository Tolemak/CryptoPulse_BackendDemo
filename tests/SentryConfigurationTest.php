<?php

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * An alert request carries the webhook URL of a visitor, which often holds a secret token.
 */
final class SentryConfigurationTest extends KernelTestCase
{
    public function testRequestBodiesStayOutOfErrorReports(): void
    {
        $application = new Application(self::createKernel(['environment' => 'prod', 'debug' => false]));
        $command = new CommandTester($application->find('debug:config'));
        $command->execute(['name' => 'sentry', 'path' => 'options.data_collection', '--format' => 'json']);
        $command->assertCommandIsSuccessful();

        $dataCollection = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

        self::assertIsArray($dataCollection);
        self::assertSame([], $dataCollection['http_bodies']);
        self::assertFalse($dataCollection['user_info']);
    }
}
