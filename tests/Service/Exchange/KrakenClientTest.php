<?php

namespace App\Tests\Service\Exchange;

use App\Enum\Exchange;
use App\Enum\Pair;
use App\Service\Exchange\KrakenClient;
use App\Service\Exchange\PairSymbolMapper;
use App\Service\Exchange\UpstreamThrottle;
use App\Tests\Support\PickyExchange;
use App\Tests\Support\Upstream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class KrakenClientTest extends TestCase
{
    public function testFetchPricesMatchesRenamedAndPlainResultKeys(): void
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) {
            self::assertStringContainsString('pair='.rawurlencode('XBTUSD,XDGUSD,SOLUSD'), $url);

            return new MockResponse((string) json_encode([
                'error' => [],
                'result' => [
                    'SOLUSD' => ['c' => ['116.38', '1.0']],
                    'XDGUSD' => ['c' => ['0.0951', '100']],
                    'XXBTZUSD' => ['c' => ['65000.50', '0.001']],
                ],
            ]));
        });

        $quotes = $this->client($httpClient)->fetchPrices([Pair::BTC_USD, Pair::DOGE_USD, Pair::SOL_USD]);

        self::assertSame(1, $httpClient->getRequestsCount());
        self::assertSame(Exchange::Kraken, $quotes['BTC_USD']?->exchange);
        self::assertSame(65000.50, $quotes['BTC_USD']->price);
        self::assertSame(0.0951, $quotes['DOGE_USD']?->price);
        self::assertSame(116.38, $quotes['SOL_USD']?->price);
    }

    public function testKrakenErrorYieldsNoQuotes(): void
    {
        $httpClient = new MockHttpClient(new MockResponse((string) json_encode([
            'error' => ['EQuery:Unknown asset pair'],
            'result' => [],
        ])));
        $throttle = Upstream::throttle();

        self::assertNull($this->client($httpClient, $throttle)->fetchPrice(Pair::BTC_USD));
        self::assertFalse($throttle->isBackingOff('kraken'));
    }

    public function testAnUnknownPairCostsOnlyItsOwnQuote(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with(self::anything(), ['exchange' => 'kraken', 'symbols' => ['XDGUSD'], 'unresolved' => []]);

        $quotes = $this->client(PickyExchange::kraken(['XDGUSD']), logger: $logger)->fetchPrices(Pair::cases());

        self::assertSame(['DOGE_USD'], array_keys($quotes, null, true));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function otherFailureProvider(): iterable
    {
        yield 'rate limit error' => [200, '{"error":["EAPI:Rate limit exceeded"]}'];
        yield 'service error' => [200, '{"error":["EService:Unavailable"]}'];
        yield 'too many requests' => [429, ''];
        yield 'server error' => [503, '{"error":["EQuery:Unknown asset pair"]}'];
    }

    #[DataProvider('otherFailureProvider')]
    public function testOtherFailuresNeverSplitTheBatch(int $status, string $body): void
    {
        $httpClient = new MockHttpClient(fn () => new MockResponse($body, ['http_code' => $status]));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        $quotes = $this->client($httpClient, logger: $logger)->fetchPrices(Pair::cases());

        self::assertSame([], array_filter($quotes));
        self::assertSame(1, $httpClient->getRequestsCount());
    }

    public function testRateLimitErrorStartsABackOff(): void
    {
        $httpClient = new MockHttpClient(new MockResponse((string) json_encode(['error' => ['EAPI:Rate limit exceeded']])));
        $throttle = Upstream::throttle();

        self::assertNull($this->client($httpClient, $throttle)->fetchPrice(Pair::BTC_USD));
        self::assertTrue($throttle->isBackingOff('kraken'));
    }

    public function testMalformedTickersAreSkipped(): void
    {
        $httpClient = new MockHttpClient(new MockResponse((string) json_encode([
            'error' => [],
            'result' => [
                'XXBTZUSD' => ['c' => 'oops'],
                'XETHZUSD' => ['a' => ['1', '1']],
                'SOLUSD' => ['c' => [null]],
                'ADAUSD' => ['c' => ['0.25', '10']],
            ],
        ])));

        $quotes = $this->client($httpClient)->fetchPrices([Pair::BTC_USD, Pair::ETH_USD, Pair::SOL_USD, Pair::ADA_USD]);

        self::assertNull($quotes['BTC_USD']);
        self::assertNull($quotes['ETH_USD']);
        self::assertNull($quotes['SOL_USD']);
        self::assertSame(0.25, $quotes['ADA_USD']?->price);
    }

    public function testMissingResultYieldsNoQuotes(): void
    {
        $httpClient = new MockHttpClient(new MockResponse((string) json_encode(['error' => [], 'result' => 'nope'])));

        self::assertNull($this->client($httpClient)->fetchPrice(Pair::BTC_USD));
    }

    public function testNonArrayErrorFieldIsTreatedAsAnError(): void
    {
        $httpClient = new MockHttpClient(new MockResponse((string) json_encode([
            'error' => 'something broke',
            'result' => ['XXBTZUSD' => ['c' => ['65000.50', '0.001']]],
        ])));

        self::assertNull($this->client($httpClient)->fetchPrice(Pair::BTC_USD));
    }

    private function client(MockHttpClient $httpClient, ?UpstreamThrottle $throttle = null, ?LoggerInterface $logger = null): KrakenClient
    {
        return new KrakenClient($httpClient, Upstream::unlimited(), $throttle ?? Upstream::throttle(), new PairSymbolMapper(), $logger ?? new NullLogger());
    }
}
