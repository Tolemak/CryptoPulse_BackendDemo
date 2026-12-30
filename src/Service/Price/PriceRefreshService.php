<?php

namespace App\Service\Price;

use App\Dto\AggregatedPrice;
use App\Dto\PriceRefresh;
use App\Enum\Pair;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

final class PriceRefreshService
{
    public function __construct(
        private readonly PriceAggregatorService $aggregator,
        private readonly PriceCacheService $cache,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param (\Closure(AggregatedPrice[]): void)|null $evaluate called under the lock, so that alerts see prices in the order they were read
     *
     * @return PriceRefresh|null null when another refresh still runs after the wait
     */
    public function refreshAll(int $waitSeconds = 0, ?\Closure $evaluate = null): ?PriceRefresh
    {
        $lock = $this->lockFactory->createLock('app:poll-prices', ttl: 300.0, autoRelease: true);
        $deadline = time() + $waitSeconds;
        while (!$lock->acquire()) {
            if (time() >= $deadline) {
                $this->logger->info('Refresh already in progress, skipping.');

                return null;
            }

            usleep(250_000);
        }

        try {
            $prices = $this->aggregator->aggregateAll(Pair::cases());
            $pairsWithAPrice = array_map(static fn ($price) => $price->pair, $prices);

            foreach (Pair::cases() as $pair) {
                if (!in_array($pair, $pairsWithAPrice, true)) {
                    $this->logger->warning('Fewer than two exchanges returned a price, keeping the previous value.', ['pair' => $pair->value]);
                }
            }

            $refreshed = new PriceRefresh($prices, $this->store($prices));
            if (null !== $evaluate && [] !== $prices) {
                $evaluate($prices);
            }

            return $refreshed;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param AggregatedPrice[] $prices
     */
    private function store(array $prices): bool
    {
        $refused = [];
        foreach ($prices as $price) {
            if (!$this->cache->write($price)) {
                $refused[] = $price->pair->value;
            }
        }

        if ([] !== $refused) {
            $this->logger->error('The cache refused refreshed prices.', ['pairs' => $refused]);
        }

        return [] === $refused;
    }
}
