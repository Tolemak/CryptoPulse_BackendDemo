<?php

namespace App\Service\Price;

use App\Dto\AggregatedPrice;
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
     * @return AggregatedPrice[] verified prices, or the still fresh cached ones while another refresh runs
     */
    public function refreshAll(): array
    {
        $lock = $this->lockFactory->createLock('app:poll-prices', ttl: 300.0, autoRelease: true);
        if (!$lock->acquire()) {
            $this->logger->info('Refresh already in progress, returning current cache instead.');

            $freshSince = time() - PriceCacheService::FRESH_SECONDS;

            return array_values(array_filter(
                $this->cache->readMany(Pair::cases()),
                static fn (AggregatedPrice $price) => $price->updatedAt->getTimestamp() >= $freshSince,
            ));
        }

        try {
            $prices = $this->aggregator->aggregateAll(Pair::cases());
            $pairsWithAPrice = array_map(static fn ($price) => $price->pair, $prices);

            foreach (Pair::cases() as $pair) {
                if (!in_array($pair, $pairsWithAPrice, true)) {
                    $this->logger->warning('Fewer than two exchanges returned a price, keeping the previous value.', ['pair' => $pair->value]);
                }
            }

            foreach ($prices as $price) {
                $this->cache->write($price);
            }

            return $prices;
        } finally {
            $lock->release();
        }
    }
}
