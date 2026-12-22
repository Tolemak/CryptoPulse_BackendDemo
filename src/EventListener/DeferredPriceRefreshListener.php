<?php

namespace App\EventListener;

use App\Service\Price\PriceRefreshService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Polls the exchanges once the response has left, so the caller who asked for
 * a refresh does not wait for them.
 */
#[AsEventListener(event: KernelEvents::TERMINATE)]
final class DeferredPriceRefreshListener
{
    public const string REQUEST_ATTRIBUTE = '_refresh_prices';

    public function __construct(
        private readonly PriceRefreshService $refresh,
    ) {
    }

    public function __invoke(TerminateEvent $event): void
    {
        if ($event->getRequest()->attributes->getBoolean(self::REQUEST_ATTRIBUTE)) {
            $this->refresh->refreshAll();
        }
    }
}
