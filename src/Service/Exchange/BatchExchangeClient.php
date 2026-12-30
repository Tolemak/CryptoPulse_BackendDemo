<?php

namespace App\Service\Exchange;

use App\Dto\PriceQuote;
use App\Enum\Pair;
use App\Exception\UnknownSymbolException;
use Psr\Log\LoggerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * One throttled upstream round trip for every pair, more only when the exchange
 * does not know a symbol; subclasses only know how to ask their exchange and
 * how to read its answer.
 */
abstract class BatchExchangeClient implements BulkFetchingExchangeClientInterface
{
    /**
     * Enough to find two unknown symbols among 30 pairs; the limiters in
     * rate_limiter.yaml are sized for it.
     */
    private const int MAX_REQUESTS = 13;

    public function __construct(
        protected readonly HttpClientInterface $client,
        private readonly RateLimiterFactory $limiterFactory,
        private readonly UpstreamThrottle $throttle,
        protected readonly PairSymbolMapper $symbolMapper,
        protected readonly LoggerInterface $logger,
    ) {
    }

    public function fetchPrice(Pair $pair): ?PriceQuote
    {
        return $this->fetchPrices([$pair])[$pair->value] ?? null;
    }

    final public function fetchPrices(array $pairs): array
    {
        $quotes = array_fill_keys(array_map(static fn (Pair $pair) => $pair->value, $pairs), null);
        if ([] === $pairs || !$this->acquire()) {
            return $quotes;
        }

        $batch = array_values($pairs);
        try {
            $prices = $this->requestPrices($batch);
        } catch (UnknownSymbolException) {
            $prices = $this->requestAroundUnknownSymbols($batch);
        } catch (ExceptionInterface $e) {
            $this->logFailure($e);

            return $quotes;
        }

        $now = new \DateTimeImmutable();
        $missing = [];
        foreach ($pairs as $pair) {
            if (isset($prices[$pair->value])) {
                $quotes[$pair->value] = new PriceQuote($this->exchange(), $pair, $prices[$pair->value], $now);
            } else {
                $missing[] = $pair->value;
            }
        }

        if ([] !== $missing) {
            $this->logger->warning('Exchange returned no usable price.', ['exchange' => $this->exchange()->value, 'pairs' => $missing]);
        }

        return $quotes;
    }

    /**
     * @param non-empty-list<Pair> $pairs
     *
     * @return array<string, float> keyed by Pair::value, pairs without a usable price omitted
     *
     * @throws ExceptionInterface
     * @throws UnknownSymbolException only when the exchange names an unknown symbol as the reason
     */
    abstract protected function requestPrices(array $pairs): array;

    /**
     * Any other failure ends the search, keeping the prices collected so far.
     *
     * @param non-empty-list<Pair> $refused
     *
     * @return array<string, float> keyed by Pair::value
     */
    private function requestAroundUnknownSymbols(array $refused): array
    {
        $search = new UnknownSymbolSearch($refused);
        $prices = [];
        $requests = 1;

        while ([] !== $batch = $search->nextBatch()) {
            if (++$requests > self::MAX_REQUESTS || !$this->acquire()) {
                break;
            }

            try {
                $answer = $this->requestPrices($batch);
            } catch (UnknownSymbolException) {
                $search->batchRefused();
                continue;
            } catch (ExceptionInterface $e) {
                $this->logFailure($e);
                break;
            }

            // No price at all means throttling or another error, which says nothing about the symbols.
            if ([] === $answer) {
                break;
            }

            $search->batchAccepted();
            $prices += $answer;
        }

        $this->logger->error('Exchange refused unknown symbols.', [
            'exchange' => $this->exchange()->value,
            'symbols' => $this->symbols($search->unknown()),
            'unresolved' => $this->symbols($search->unresolved()),
        ]);

        return $prices;
    }

    /**
     * @param list<Pair> $pairs
     *
     * @return list<string>
     */
    private function symbols(array $pairs): array
    {
        return array_map(fn (Pair $pair) => $this->symbolMapper->toSymbol($this->exchange(), $pair), $pairs);
    }

    private function logFailure(ExceptionInterface $e): void
    {
        $this->logger->warning('Exchange price fetch failed.', ['exchange' => $this->exchange()->value, 'error' => $e->getMessage()]);
    }

    protected function acquire(int $tokens = 1): bool
    {
        return $this->throttle->tryAcquire($this->exchange()->value, $this->limiterFactory, $tokens);
    }

    protected function backOff(): void
    {
        $this->throttle->backOff($this->exchange()->value);
    }

    /**
     * @return array<mixed> empty when the exchange is throttling us
     *
     * @throws ExceptionInterface
     */
    protected function decode(ResponseInterface $response): array
    {
        if ($this->throttle->backOffIfThrottled($this->exchange()->value, $response)) {
            return [];
        }

        return $response->toArray();
    }
}
