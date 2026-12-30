<?php

namespace App\Tests\Service\Exchange;

use App\Enum\Exchange;
use App\Enum\Pair;
use App\Service\Exchange\BinanceClient;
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
use Symfony\Component\RateLimiter\RateLimiterFactory;

final class BinanceClientTest extends TestCase
{
    public function testFetchPricesAsksForEveryPairInOneRequest(): void
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) {
            self::assertSame('GET', $method);
            self::assertStringContainsString('symbols=["BTCUSDT","ETHUSDT"]', urldecode($url));

            return new MockResponse((string) json_encode([
                ['symbol' => 'ETHUSDT', 'price' => '3200.50'],
                ['symbol' => 'BTCUSDT', 'price' => '65432.10'],
            ]));
        });

        $quotes = $this->client($httpClient)->fetchPrices([Pair::BTC_USD, Pair::ETH_USD]);

        self::assertSame(1, $httpClient->getRequestsCount());
        self::assertSame(Exchange::Binance, $quotes['BTC_USD']?->exchange);
        self::assertSame(65432.10, $quotes['BTC_USD']->price);
        self::assertSame(3200.50, $quotes['ETH_USD']?->price);
    }

    public function testFetchPriceDelegatesToTheBatch(): void
    {
        $httpClient = new MockHttpClient(new MockResponse((string) json_encode([['symbol' => 'BTCUSDT', 'price' => '65432.10']])));

        self::assertSame(65432.10, $this->client($httpClient)->fetchPrice(Pair::BTC_USD)?->price);
    }

    public function testMalformedRowsAreSkipped(): void
    {
        $httpClient = new MockHttpClient(new MockResponse((string) json_encode([
            ['symbol' => 'BTCUSDT', 'price' => 'not-a-number'],
            ['symbol' => 'ETHUSDT', 'price' => '-1'],
            ['symbol' => 'SOLUSDT'],
            'garbage',
            ['symbol' => 'XRPUSDT', 'price' => '0.52'],
        ])));

        $quotes = $this->client($httpClient)->fetchPrices([Pair::BTC_USD, Pair::ETH_USD, Pair::SOL_USD, Pair::XRP_USD]);

        self::assertNull($quotes['BTC_USD']);
        self::assertNull($quotes['ETH_USD']);
        self::assertNull($quotes['SOL_USD']);
        self::assertSame(0.52, $quotes['XRP_USD']?->price);
    }

    public function testUnexpectedTopLevelShapeYieldsNoQuotes(): void
    {
        $httpClient = new MockHttpClient(new MockResponse((string) json_encode(['symbol' => 'BTCUSDT', 'price' => '1'])));

        self::assertSame(['BTC_USD' => null], $this->client($httpClient)->fetchPrices([Pair::BTC_USD]));
    }

    public function testTransportFailureYieldsNoQuotes(): void
    {
        $httpClient = new MockHttpClient(new MockResponse('', ['http_code' => 500]));

        self::assertNull($this->client($httpClient)->fetchPrice(Pair::BTC_USD));
    }

    public function testRateLimitedResponseStartsABackOff(): void
    {
        $throttle = Upstream::throttle();
        $httpClient = new MockHttpClient(new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => '120']]));

        self::assertNull($this->client($httpClient, throttle: $throttle)->fetchPrice(Pair::BTC_USD));
        self::assertTrue($throttle->isBackingOff('binance'));
    }

    public function testNoRequestIsMadeWhileBackingOff(): void
    {
        $throttle = Upstream::throttle();
        $throttle->backOff('binance');
        $httpClient = new MockHttpClient(fn () => self::fail('No request should be made while backing off.'));

        self::assertSame(['BTC_USD' => null], $this->client($httpClient, throttle: $throttle)->fetchPrices([Pair::BTC_USD]));
    }

    public function testNoRequestIsMadeOnceTheLocalLimitIsSpent(): void
    {
        $httpClient = new MockHttpClient(fn () => self::fail('The rate limiter should block the request.'));

        self::assertNull($this->client($httpClient, Upstream::exhausted())->fetchPrice(Pair::BTC_USD));
    }

    public function testEmptyPairListMakesNoRequest(): void
    {
        $httpClient = new MockHttpClient(fn () => self::fail('No request should be made for an empty pair list.'));

        self::assertSame([], $this->client($httpClient)->fetchPrices([]));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function unknownSymbolProvider(): iterable
    {
        yield 'first' => [['BTCUSDT'], ['BTC_USD']];
        yield 'middle' => [['LINKUSDT'], ['LINK_USD']];
        yield 'last' => [['INJUSDT'], ['INJ_USD']];
        yield 'two in different halves' => [['ETHUSDT', 'AAVEUSDT'], ['ETH_USD', 'AAVE_USD']];
    }

    /**
     * @param list<string> $symbols
     * @param list<string> $pairs
     */
    #[DataProvider('unknownSymbolProvider')]
    public function testAnUnknownSymbolCostsOnlyItsOwnPair(array $symbols, array $pairs): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with(self::anything(), ['exchange' => 'binance', 'symbols' => $symbols, 'unresolved' => []]);

        $quotes = $this->client(PickyExchange::binance($symbols), logger: $logger)->fetchPrices(Pair::cases());

        self::assertSame($pairs, array_keys($quotes, null, true));
    }

    public function testTheSearchForUnknownSymbolsStopsAtTheRequestLimit(): void
    {
        $mapper = new PairSymbolMapper();
        $httpClient = PickyExchange::binance(array_map($mapper->toBinanceSymbol(...), Pair::cases()));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $this->client($httpClient, logger: $logger)->fetchPrices(Pair::cases());

        self::assertSame(13, $httpClient->getRequestsCount());
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function otherFailureProvider(): iterable
    {
        yield 'too many requests' => [429, '{"code":-1003,"msg":"Too many requests."}'];
        yield 'ip ban' => [418, '{"code":-1003,"msg":"Banned."}'];
        yield 'server error' => [503, '{"code":-1121,"msg":"Invalid symbol."}'];
        yield 'another bad request' => [400, '{"code":-1100,"msg":"Illegal characters."}'];
        yield 'bad request without json' => [400, '<html></html>'];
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

    #[DataProvider('otherFailureProvider')]
    public function testAFailureDuringTheSearchEndsItWithoutBlamingAPair(int $status, string $body): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse('{"code":-1121,"msg":"Invalid symbol."}', ['http_code' => 400]),
            new MockResponse($body, ['http_code' => $status]),
        ]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with(self::anything(), ['exchange' => 'binance', 'symbols' => [], 'unresolved' => ['BTCUSDT', 'ETHUSDT']]);

        $quotes = $this->client($httpClient, logger: $logger)->fetchPrices([Pair::BTC_USD, Pair::ETH_USD]);

        self::assertSame(['BTC_USD' => null, 'ETH_USD' => null], $quotes);
        self::assertSame(2, $httpClient->getRequestsCount());
    }

    private function client(MockHttpClient $httpClient, ?RateLimiterFactory $limiter = null, ?UpstreamThrottle $throttle = null, ?LoggerInterface $logger = null): BinanceClient
    {
        return new BinanceClient($httpClient, $limiter ?? Upstream::unlimited(), $throttle ?? Upstream::throttle(), new PairSymbolMapper(), $logger ?? new NullLogger());
    }
}
