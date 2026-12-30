<?php

namespace App\Tests\Service\Price;

use App\Dto\AthInfo;
use App\Enum\Pair;
use App\Service\Exchange\CoinGeckoClient;
use App\Service\Exchange\CoinGeckoIdMapper;
use App\Service\Price\AthCacheService;
use App\Service\Price\AthRefreshService;
use App\Tests\Support\Upstream;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AthRefreshServiceTest extends TestCase
{
    public function testRefreshAllWritesEveryReturnedAthToTheCache(): void
    {
        $cache = new AthCacheService(new ArrayAdapter());
        $service = new AthRefreshService($this->coinGeckoReturning([
            ['id' => 'bitcoin', 'ath' => 126080.0, 'ath_date' => '2025-10-06T10:57:42.000Z', 'market_cap' => 1000],
            ['id' => 'ethereum', 'ath' => 4946.05, 'ath_date' => '2025-08-24T00:00:00.000Z', 'market_cap' => 500],
        ]), $cache, new NullLogger());

        $refreshed = $service->refreshAll();

        self::assertCount(2, $refreshed);
        self::assertSame(126080.0, $cache->read(Pair::BTC_USD)?->athPrice);
        self::assertSame(4946.05, $cache->read(Pair::ETH_USD)?->athPrice);
    }

    public function testRefreshAllLeavesCacheUntouchedWhenTheApiFails(): void
    {
        $cache = new AthCacheService(new ArrayAdapter());
        $httpClient = new MockHttpClient(fn () => new MockResponse('', ['http_code' => 500]));
        $service = new AthRefreshService($this->coinGeckoWith($httpClient), $cache, new NullLogger());

        self::assertSame([], $service->refreshAll());
        self::assertNull($cache->read(Pair::BTC_USD));
    }

    public function testAnAthOutlivesSeveralFailedNights(): void
    {
        $redis = new Client($_ENV['REDIS_URL']);
        $redis->flushdb();
        (new AthCacheService(new RedisAdapter($redis)))->write(new AthInfo(Pair::BTC_USD, 126080.0, new \DateTimeImmutable('2025-10-06'), new \DateTimeImmutable()));
        $keys = $redis->keys('*');

        self::assertCount(1, $keys);
        self::assertEqualsWithDelta(7 * 86400, $redis->ttl($keys[0]), 5);
        $redis->flushdb();
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function coinGeckoReturning(array $rows): CoinGeckoClient
    {
        return $this->coinGeckoWith(new MockHttpClient(
            fn () => new MockResponse((string) json_encode($rows)),
        ));
    }

    private function coinGeckoWith(MockHttpClient $httpClient): CoinGeckoClient
    {
        return new CoinGeckoClient($httpClient, Upstream::unlimited(), Upstream::throttle(), new CoinGeckoIdMapper(), new NullLogger());
    }
}
