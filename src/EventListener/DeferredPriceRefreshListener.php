<?php

namespace App\EventListener;

use App\Dto\AggregatedPrice;
use App\Service\Alert\AlertEvaluatorService;
use App\Service\Price\PriceRefreshService;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Polls the exchanges and evaluates alerts once the response has left, so the
 * caller who asked for a refresh does not wait for them.
 */
#[AsEventListener(event: KernelEvents::TERMINATE)]
final class DeferredPriceRefreshListener
{
    public const string REQUEST_ATTRIBUTE = '_refresh_prices';

    public function __construct(
        private readonly PriceRefreshService $refresh,
        private readonly AlertEvaluatorService $alerts,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(TerminateEvent $event): void
    {
        if (!$event->getRequest()->attributes->getBoolean(self::REQUEST_ATTRIBUTE)) {
            return;
        }

        $this->refresh->refreshAll(evaluate: $this->evaluate(...));
    }

    /**
     * @param AggregatedPrice[] $prices
     */
    private function evaluate(array $prices): void
    {
        try {
            $this->alerts->evaluate($prices);
        } catch (\Throwable $e) {
            $this->logger->error('Alerts could not be evaluated after a manual refresh.', ['exception' => $e]);
        }
    }
}
