<?php

namespace App\Service\Price;

use App\Dto\AthInfo;
use App\Enum\Pair;
use App\Service\Exchange\CoinGeckoClient;
use Psr\Log\LoggerInterface;

final class AthRefreshService
{
    public function __construct(
        private readonly CoinGeckoClient $client,
        private readonly AthCacheService $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return AthInfo[] only those the cache took
     */
    public function refreshAll(): array
    {
        $athByPair = $this->client->fetchAthForAll(Pair::cases());
        if ([] === $athByPair) {
            $this->logger->error('No all-time high could be refreshed.');
        }

        $stored = array_filter($athByPair, $this->cache->write(...));
        $refused = array_keys(array_diff_key($athByPair, $stored));
        if ([] !== $refused) {
            $this->logger->error('The cache refused refreshed all-time highs.', ['pairs' => $refused]);
        }

        return array_values($stored);
    }
}
