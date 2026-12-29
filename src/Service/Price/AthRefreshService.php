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
     * @return AthInfo[]
     */
    public function refreshAll(): array
    {
        $athByPair = $this->client->fetchAthForAll(Pair::cases());
        if ([] === $athByPair) {
            $this->logger->error('No all-time high could be refreshed.');
        }

        foreach ($athByPair as $ath) {
            $this->cache->write($ath);
        }

        return array_values($athByPair);
    }
}
