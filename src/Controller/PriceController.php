<?php

namespace App\Controller;

use App\Dto\AggregatedPrice;
use App\Dto\AthInfo;
use App\Enum\Pair;
use App\EventListener\DeferredPriceRefreshListener;
use App\Service\Price\AthCacheService;
use App\Service\Price\PriceCacheService;
use Predis\ClientInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/prices')]
final class PriceController extends AbstractController
{
    public function __construct(
        private readonly PriceCacheService $cache,
        private readonly AthCacheService $athCache,
        #[Autowire(service: 'limiter.manual_refresh')]
        private readonly RateLimiterFactory $refreshLimiter,
        private readonly ClientInterface $redis,
    ) {
    }

    #[Route('', name: 'prices_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $pairs = Pair::cases();
        $pricesByPair = $this->cache->readMany($pairs);
        $athByPair = $this->athCache->readMany($pairs);

        $prices = [];
        foreach ($pairs as $pair) {
            $price = $pricesByPair[$pair->value] ?? null;
            if ($price !== null) {
                $prices[] = $this->withAth($price, $athByPair[$pair->value] ?? null);
            }
        }

        if ([] === $prices) {
            $this->assertRedisIsUp();
        }

        return $this->json($this->sortByMarketCap($prices));
    }

    #[Route('/{pair}', name: 'prices_show', methods: ['GET'])]
    public function show(string $pair): JsonResponse
    {
        $price = $this->cache->read(Pair::fromRouteParam($pair));

        if ($price === null) {
            $this->assertRedisIsUp();

            return $this->json(['error' => 'No price data yet for this pair. Try again shortly.'], 404);
        }

        return $this->json($this->withAth($price, $this->athCache->read($price->pair)));
    }

    /**
     * Rate-limited globally (not per-IP): one real re-poll per 60s, shared
     * across every caller. Answers with the cached prices; the re-poll runs
     * after the response, and Content-Length lets the client finish first.
     */
    #[Route('/refresh', name: 'prices_refresh', methods: ['POST'])]
    public function refresh(Request $request): JsonResponse
    {
        $limit = $this->refreshLimiter->create()->consume();

        if (!$limit->isAccepted()) {
            $response = $this->json(['error' => 'A refresh was already requested recently. Try again shortly.'], 429);
            $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

            return $response;
        }

        $request->attributes->set(DeferredPriceRefreshListener::REQUEST_ATTRIBUTE, true);

        $response = $this->list();
        $response->headers->set('Content-Length', (string) strlen((string) $response->getContent()));

        return $response;
    }

    /**
     * The cache swallows connection errors, so a miss may just mean Redis is down.
     */
    private function assertRedisIsUp(): void
    {
        try {
            $this->redis->ping();
        } catch (\Throwable) {
            throw new ServiceUnavailableHttpException(message: 'Price data is temporarily unavailable.');
        }
    }

    /**
     * ATH is refreshed on its own daily schedule (app:refresh-ath) - here we
     * just decorate the current price with whatever ATH is cached, unless the
     * price has already passed it.
     *
     * @return array<string, mixed>
     */
    private function withAth(AggregatedPrice $price, ?AthInfo $ath): array
    {
        if (null !== $ath && $price->median > $ath->athPrice) {
            $ath = new AthInfo($price->pair, $price->median, $price->updatedAt, $ath->updatedAt, $ath->marketCap);
        }

        return [
            'pair' => $price->pair,
            'median' => $price->median,
            'breakdown' => $price->breakdown,
            'updatedAt' => $price->updatedAt,
            'athPrice' => $ath?->athPrice,
            'athDate' => $ath?->athDate,
            'pctFromAth' => $this->pctFromAth($price, $ath),
            'marketCap' => $ath?->marketCap,
        ];
    }

    private function pctFromAth(AggregatedPrice $price, ?AthInfo $ath): ?float
    {
        if (null === $ath || $ath->athPrice <= 0) {
            return null;
        }

        return round((($price->median - $ath->athPrice) / $ath->athPrice) * 100, 2);
    }

    /**
     * Pairs with no cached market cap yet (ATH not refreshed) sort last rather
     * than dropping out, so a fresh deploy still lists every polled pair.
     *
     * @param array<int, array<string, mixed>> $prices
     *
     * @return array<int, array<string, mixed>>
     */
    private function sortByMarketCap(array $prices): array
    {
        usort($prices, fn (array $a, array $b) => ($b['marketCap'] ?? -1) <=> ($a['marketCap'] ?? -1));

        return $prices;
    }
}
