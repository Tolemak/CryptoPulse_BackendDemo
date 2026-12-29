<?php

namespace App\Service\Price;

use App\Dto\AggregatedPrice;
use App\Enum\Pair;
use App\Service\Exchange\BulkFetchingExchangeClientInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class PriceAggregatorService
{
    private const int MIN_QUOTES = 2;

    /**
     * @param iterable<BulkFetchingExchangeClientInterface> $clients
     */
    public function __construct(
        #[AutowireIterator('app.exchange_client')]
        private readonly iterable $clients,
    ) {
    }

    /**
     * Fetches every pair from every exchange client, batching per client
     * (see BulkFetchingExchangeClientInterface) so scaling the pair list
     * doesn't turn into a chain of sequential HTTP round-trips.
     *
     * @param Pair[] $pairs
     *
     * @return AggregatedPrice[] one per pair quoted by at least two exchanges, in no particular order
     */
    public function aggregateAll(array $pairs): array
    {
        $quotesByPair = array_fill_keys(array_map(static fn (Pair $p) => $p->value, $pairs), []);

        foreach ($this->clients as $client) {
            foreach ($client->fetchPrices($pairs) as $pairValue => $quote) {
                if (null !== $quote) {
                    $quotesByPair[$pairValue][] = $quote;
                }
            }
        }

        $results = [];
        foreach ($pairs as $pair) {
            $quotes = $quotesByPair[$pair->value];
            if (count($quotes) < self::MIN_QUOTES) {
                continue;
            }

            $results[] = new AggregatedPrice($pair, self::median($quotes), $quotes, new \DateTimeImmutable());
        }

        return $results;
    }

    /**
     * @param \App\Dto\PriceQuote[] $quotes
     */
    private static function median(array $quotes): float
    {
        $prices = array_map(static fn ($q) => $q->price, $quotes);
        sort($prices);
        $count = count($prices);
        $middle = intdiv($count, 2);

        return 0 === $count % 2
            ? ($prices[$middle - 1] + $prices[$middle]) / 2
            : $prices[$middle];
    }
}
