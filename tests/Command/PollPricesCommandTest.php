<?php

namespace App\Tests\Command;

use App\Command\PollPricesCommand;
use App\Dto\AlertView;
use App\Enum\AlertCondition;
use App\Enum\Exchange;
use App\Enum\Pair;
use App\Service\Alert\AlertEvaluatorService;
use App\Service\Alert\AlertRepository;
use App\Service\Alert\WebhookNotifier;
use App\Service\Price\PriceAggregatorService;
use App\Service\Price\PriceCacheService;
use App\Service\Price\PriceRefreshService;
use App\Tests\Service\Price\StubExchangeClient;
use App\Tests\Support\BusyStore;
use App\Tests\Support\RefusingPool;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bridge\PhpUnit\Attribute\TimeSensitive;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

final class PollPricesCommandTest extends TestCase
{
    public function testItPrintsTheMedianAndExchangeCountPerPair(): void
    {
        $tester = new CommandTester($this->command($this->createStub(AlertRepository::class), $this->createStub(WebhookNotifier::class)));

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('BTC_USD: 101.00 (from 3 exchange(s))', $tester->getDisplay());
    }

    public function testItEvaluatesAlertsAgainstThePolledPrices(): void
    {
        $alert = new AlertView('a1', Pair::BTC_USD, AlertCondition::Above, 100.0, 'https://example.test/hook', new \DateTimeImmutable(), new \DateTimeImmutable('+1 day'), false);
        $repo = $this->createStub(AlertRepository::class);
        $repo->method('findByPair')->willReturnCallback(fn (Pair $pair) => Pair::BTC_USD === $pair ? [$alert] : []);
        $repo->method('claimDelivery')->willReturn('token');

        $notifier = $this->createMock(WebhookNotifier::class);
        $notifier->expects(self::once())->method('notifyAll')->willReturn(['a1' => true]);

        self::assertSame(0, (new CommandTester($this->command($repo, $notifier)))->execute([]));
    }

    public function testItFailsAndLogsAnErrorWhenNoPairCouldBeRefreshed(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $command = $this->command($this->createStub(AlertRepository::class), $this->createStub(WebhookNotifier::class), price: null, logger: $logger);

        self::assertSame(1, (new CommandTester($command))->execute([]));
    }

    #[TimeSensitive(PriceRefreshService::class)]
    public function testItWaitsForARunningRefreshAndThenPolls(): void
    {
        $command = $this->command($this->createStub(AlertRepository::class), $this->createStub(WebhookNotifier::class), new BusyStore(3));
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('BTC_USD: 101.00', $tester->getDisplay());
    }

    #[TimeSensitive(PriceRefreshService::class)]
    public function testARunSkippedBecauseTheRefreshNeverEndsIsNotAFailure(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $repo = $this->createMock(AlertRepository::class);
        $repo->expects(self::never())->method('findByPair');
        $started = ClockMock::time();
        $command = $this->command($repo, $this->createStub(WebhookNotifier::class), new BusyStore(\PHP_INT_MAX), logger: $logger);

        self::assertSame(0, (new CommandTester($command))->execute([]));
        self::assertEqualsWithDelta(60, ClockMock::time() - $started, 2);
    }

    public function testItEvaluatesAlertsAndThenFailsWhenTheCacheRefusesThePrices(): void
    {
        $repo = $this->createMock(AlertRepository::class);
        $repo->expects(self::exactly(count(Pair::cases())))->method('findByPair')->willReturn([]);
        $command = $this->command($repo, $this->createStub(WebhookNotifier::class), pool: new RefusingPool());

        self::assertSame(1, (new CommandTester($command))->execute([]));
    }

    private function command(AlertRepository $repo, WebhookNotifier $notifier, ?PersistingStoreInterface $store = null, ?float $price = 100.0, ?LoggerInterface $logger = null, ArrayAdapter $pool = new ArrayAdapter()): PollPricesCommand
    {
        $aggregator = new PriceAggregatorService([
            new StubExchangeClient(Exchange::Binance, $price),
            new StubExchangeClient(Exchange::Kraken, null === $price ? null : $price + 2),
            new StubExchangeClient(Exchange::Coinbase, null === $price ? null : $price + 1),
        ]);

        $refresh = new PriceRefreshService(
            $aggregator,
            new PriceCacheService($pool),
            new LockFactory($store ?? new InMemoryStore()),
            new NullLogger(),
        );

        return new PollPricesCommand($refresh, new AlertEvaluatorService($repo, $notifier, new NullLogger()), $logger ?? new NullLogger());
    }
}
