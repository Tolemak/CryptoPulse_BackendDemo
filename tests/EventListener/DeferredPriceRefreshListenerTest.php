<?php

namespace App\Tests\EventListener;

use App\Dto\AlertView;
use App\Enum\AlertCondition;
use App\Enum\Exchange;
use App\Enum\Pair;
use App\EventListener\DeferredPriceRefreshListener;
use App\Service\Alert\AlertEvaluatorService;
use App\Service\Alert\AlertRepository;
use App\Service\Alert\WebhookNotifier;
use App\Service\Price\PriceAggregatorService;
use App\Service\Price\PriceCacheService;
use App\Service\Price\PriceRefreshService;
use App\Tests\Service\Price\StubExchangeClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class DeferredPriceRefreshListenerTest extends TestCase
{
    public function testAManualRefreshEvaluatesAlertsAgainstTheNewPrices(): void
    {
        $alert = new AlertView('a1', Pair::BTC_USD, AlertCondition::Above, 100.0, 'https://example.test/hook', new \DateTimeImmutable(), new \DateTimeImmutable('+1 day'), false);
        $repo = $this->createStub(AlertRepository::class);
        $repo->method('findByPair')->willReturnCallback(fn (Pair $pair) => Pair::BTC_USD === $pair ? [$alert] : []);
        $repo->method('claimDelivery')->willReturn('token');
        $notifier = $this->createMock(WebhookNotifier::class);
        $notifier->expects(self::once())->method('notifyAll')->willReturn(['a1' => true]);

        $this->listener($repo, $notifier, new PriceCacheService(new ArrayAdapter()))($this->event(refresh: true));
    }

    public function testAnErrorDuringTheEvaluationIsLoggedAndKeepsThePrices(): void
    {
        $repo = $this->createStub(AlertRepository::class);
        $repo->method('findByPair')->willThrowException(new \RuntimeException('Redis is gone.'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $cache = new PriceCacheService(new ArrayAdapter());

        $this->listener($repo, $this->createStub(WebhookNotifier::class), $cache, $logger)($this->event(refresh: true));

        self::assertSame(101.0, $cache->read(Pair::BTC_USD)?->median);
    }

    public function testNoOtherRefreshStartsWhileAlertsAreEvaluated(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $free = null;
        $repo = $this->createStub(AlertRepository::class);
        $repo->method('findByPair')->willReturnCallback(function () use ($locks, &$free): array {
            $free ??= $locks->createLock('app:poll-prices')->acquire();

            return [];
        });

        $this->listener($repo, $this->createStub(WebhookNotifier::class), new PriceCacheService(new ArrayAdapter()), locks: $locks)($this->event(refresh: true));

        self::assertFalse($free);
    }

    public function testOtherRequestsDoNotEvaluateAlerts(): void
    {
        $repo = $this->createMock(AlertRepository::class);
        $repo->expects(self::never())->method('findByPair');

        $this->listener($repo, $this->createStub(WebhookNotifier::class), new PriceCacheService(new ArrayAdapter()))($this->event(refresh: false));
    }

    private function listener(AlertRepository $repo, WebhookNotifier $notifier, PriceCacheService $cache, LoggerInterface $logger = new NullLogger(), LockFactory $locks = new LockFactory(new InMemoryStore())): DeferredPriceRefreshListener
    {
        $aggregator = new PriceAggregatorService([
            new StubExchangeClient(Exchange::Binance, 100.0),
            new StubExchangeClient(Exchange::Kraken, 102.0),
        ]);
        $refresh = new PriceRefreshService($aggregator, $cache, $locks, new NullLogger());

        return new DeferredPriceRefreshListener($refresh, new AlertEvaluatorService($repo, $notifier, new NullLogger()), $logger);
    }

    private function event(bool $refresh): TerminateEvent
    {
        $request = new Request(attributes: [DeferredPriceRefreshListener::REQUEST_ATTRIBUTE => $refresh]);

        return new TerminateEvent($this->createStub(HttpKernelInterface::class), $request, new Response());
    }
}
