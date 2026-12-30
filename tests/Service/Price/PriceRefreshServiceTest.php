<?php

namespace App\Tests\Service\Price;

use App\Dto\AggregatedPrice;
use App\Enum\Exchange;
use App\Enum\Pair;
use App\Service\Price\PriceAggregatorService;
use App\Service\Price\PriceCacheService;
use App\Service\Price\PriceRefreshService;
use App\Tests\Support\BusyStore;
use App\Tests\Support\RefusingPool;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class PriceRefreshServiceTest extends TestCase
{
    public function testRefreshAllCachesEveryAggregatedPrice(): void
    {
        $cache = new PriceCacheService(new ArrayAdapter());
        $service = $this->service($cache, new LockFactory(new InMemoryStore()));

        $refreshed = $service->refreshAll();

        self::assertNotNull($refreshed);
        self::assertTrue($refreshed->stored);
        self::assertCount(count(Pair::cases()), $refreshed->prices);
        self::assertSame(101.0, $cache->read(Pair::BTC_USD)?->median);
    }

    public function testRefusedWritesAreLoggedOnceAndReported(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::anything(), ['pairs' => array_column(Pair::cases(), 'value')]);
        $service = $this->service(new PriceCacheService(new RefusingPool()), new LockFactory(new InMemoryStore()), $logger);

        $refreshed = $service->refreshAll();

        self::assertNotNull($refreshed);
        self::assertFalse($refreshed->stored);
        self::assertCount(count(Pair::cases()), $refreshed->prices);
    }

    public function testRefreshAllSkipsWhileAnotherRunHoldsTheLock(): void
    {
        $cache = new PriceCacheService(new ArrayAdapter());

        self::assertNull($this->service($cache, new LockFactory(new BusyStore(1)))->refreshAll());
        self::assertNull($cache->read(Pair::BTC_USD));
    }

    public function testASingleQuoteKeepsThePreviousValueAndItsTimestamp(): void
    {
        $cache = new PriceCacheService(new ArrayAdapter());
        $updatedAt = new \DateTimeImmutable('-1 hour');
        $cache->write(new AggregatedPrice(Pair::BTC_USD, 42.0, [], $updatedAt));
        $service = new PriceRefreshService(
            new PriceAggregatorService([new StubExchangeClient(Exchange::Binance, 100.0)]),
            $cache,
            new LockFactory(new InMemoryStore()),
            new NullLogger(),
        );

        self::assertSame([], $service->refreshAll()?->prices);
        self::assertSame(42.0, $cache->read(Pair::BTC_USD)?->median);
        self::assertEquals($updatedAt, $cache->read(Pair::BTC_USD)->updatedAt);
    }

    public function testAPriceOutlivesSeveralMissedPolls(): void
    {
        $redis = new Client($_ENV['REDIS_URL']);
        $redis->flushdb();
        (new PriceCacheService(new RedisAdapter($redis)))->write(new AggregatedPrice(Pair::BTC_USD, 42.0, [], new \DateTimeImmutable()));
        $keys = $redis->keys('*');

        self::assertCount(1, $keys);
        self::assertEqualsWithDelta(21600, $redis->ttl($keys[0]), 5);
        $redis->flushdb();
    }

    private function service(PriceCacheService $cache, LockFactory $lockFactory, LoggerInterface $logger = new NullLogger()): PriceRefreshService
    {
        $aggregator = new PriceAggregatorService([
            new StubExchangeClient(Exchange::Binance, 100.0),
            new StubExchangeClient(Exchange::Kraken, 102.0),
            new StubExchangeClient(Exchange::Coinbase, 101.0),
        ]);

        return new PriceRefreshService($aggregator, $cache, $lockFactory, $logger);
    }
}
