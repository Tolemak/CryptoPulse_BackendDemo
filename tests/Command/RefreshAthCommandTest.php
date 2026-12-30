<?php

namespace App\Tests\Command;

use App\Command\RefreshAthCommand;
use App\Service\Exchange\CoinGeckoClient;
use App\Service\Exchange\CoinGeckoIdMapper;
use App\Service\Price\AthCacheService;
use App\Service\Price\AthRefreshService;
use App\Tests\Support\RefusingPool;
use App\Tests\Support\Upstream;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RefreshAthCommandTest extends TestCase
{
    public function testItPrintsEveryRefreshedPair(): void
    {
        $tester = new CommandTester($this->command([
            ['id' => 'bitcoin', 'ath' => 126080.0, 'ath_date' => '2025-10-06T10:57:42.000Z', 'market_cap' => 1000],
        ]));

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('BTC_USD: ATH 126080.00 (2025-10-06)', $tester->getDisplay());
    }

    public function testItFailsAndLogsAnErrorWhenNothingWasRefreshed(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $tester = new CommandTester($this->command([], $logger));

        self::assertSame(1, $tester->execute([]));
        self::assertStringNotContainsString('ATH', $tester->getDisplay());
    }

    public function testItFailsAndLogsAnErrorWhenTheCacheRefusesEveryAth(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::anything(), ['pairs' => ['BTC_USD']]);
        $rows = [['id' => 'bitcoin', 'ath' => 126080.0, 'ath_date' => '2025-10-06T10:57:42.000Z', 'market_cap' => 1000]];

        self::assertSame(1, (new CommandTester($this->command($rows, $logger, new RefusingPool())))->execute([]));
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function command(array $rows, ?LoggerInterface $logger = null, ArrayAdapter $pool = new ArrayAdapter()): RefreshAthCommand
    {
        $client = new CoinGeckoClient(
            new MockHttpClient(fn () => new MockResponse((string) json_encode($rows))),
            Upstream::unlimited(),
            Upstream::throttle(),
            new CoinGeckoIdMapper(),
            new NullLogger(),
        );

        return new RefreshAthCommand(new AthRefreshService($client, new AthCacheService($pool), $logger ?? new NullLogger()));
    }
}
