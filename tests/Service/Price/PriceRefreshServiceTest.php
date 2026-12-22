<?php

namespace App\Tests\Service\Price;

use App\Dto\AggregatedPrice;
use App\Dto\PriceQuote;
use App\Enum\Exchange;
use App\Enum\Pair;
use App\Service\Price\PriceAggregatorService;
use App\Service\Price\PriceCacheService;
use App\Service\Price\PriceRefreshService;
use PHPUnit\Framework\TestCase;
use Predis\Client;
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

        $prices = $service->refreshAll();

        self::assertCount(count(Pair::cases()), $prices);
        self::assertSame(101.0, $cache->read(Pair::BTC_USD)?->median);
    }

    public function testRefreshAllFallsBackToTheCacheWhileAnotherRunHoldsTheLock(): void
    {
        $cache = new PriceCacheService(new ArrayAdapter());
        $cache->write(new AggregatedPrice(
            Pair::BTC_USD,
            42.0,
            [new PriceQuote(Exchange::Binance, Pair::BTC_USD, 42.0, new \DateTimeImmutable())],
            new \DateTimeImmutable(),
        ));

        $lockFactory = new LockFactory(new InMemoryStore());
        $lockFactory->createLock('app:poll-prices', ttl: 300.0, autoRelease: false)->acquire();

        $prices = $this->service($cache, $lockFactory)->refreshAll();

        self::assertCount(1, $prices);
        self::assertSame(42.0, $prices[0]->median);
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

        self::assertSame([], $service->refreshAll());
        self::assertSame(42.0, $cache->read(Pair::BTC_USD)?->median);
        self::assertEquals($updatedAt, $cache->read(Pair::BTC_USD)->updatedAt);
    }

    public function testTheLockedFallbackLeavesOutStaleValues(): void
    {
        $cache = new PriceCacheService(new ArrayAdapter());
        $cache->write(new AggregatedPrice(Pair::BTC_USD, 42.0, [], new \DateTimeImmutable('-2 hours')));
        $cache->write(new AggregatedPrice(Pair::ETH_USD, 7.0, [], new \DateTimeImmutable()));
        $lockFactory = new LockFactory(new InMemoryStore());
        $lockFactory->createLock('app:poll-prices', ttl: 300.0, autoRelease: false)->acquire();

        $prices = $this->service($cache, $lockFactory)->refreshAll();

        self::assertSame([Pair::ETH_USD], array_map(static fn (AggregatedPrice $price) => $price->pair, $prices));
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

    private function service(PriceCacheService $cache, LockFactory $lockFactory): PriceRefreshService
    {
        $aggregator = new PriceAggregatorService([
            new StubExchangeClient(Exchange::Binance, 100.0),
            new StubExchangeClient(Exchange::Kraken, 102.0),
            new StubExchangeClient(Exchange::Coinbase, 101.0),
        ]);

        return new PriceRefreshService($aggregator, $cache, $lockFactory, new NullLogger());
    }
}
