<?php

namespace App\Service\Alert;

use App\Dto\AggregatedPrice;
use App\Dto\AlertTrigger;
use Psr\Log\LoggerInterface;

/**
 * Edge-triggered: notifies once when a condition first becomes true, then
 * resets silently when it crosses back — never re-fires while still crossed.
 * An alert is claimed before its webhook goes out, marked fired once it is
 * delivered and released otherwise, so overlapping runs cannot notify twice
 * and a failed or interrupted delivery is retried on a later poll while the
 * condition still holds.
 */
final class AlertEvaluatorService
{
    public function __construct(
        private readonly AlertRepository $alerts,
        private readonly WebhookNotifier $notifier,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param AggregatedPrice[] $prices
     */
    public function evaluate(array $prices): void
    {
        $claims = [];

        try {
            $triggers = [];
            foreach ($prices as $price) {
                foreach ($this->alerts->findByPair($price->pair) as $alert) {
                    $crossed = $alert->condition->isCrossedBy($alert->threshold, $price->median);

                    if (!$crossed) {
                        $this->alerts->rearm($alert->id, $price->updatedAt);
                        continue;
                    }

                    $token = $alert->fired ? null : $this->alerts->claimDelivery($alert->id, $price->updatedAt);
                    if (null !== $token) {
                        $claims[$alert->id] = $token;
                        $triggers[] = new AlertTrigger($alert, $price->median, $price->updatedAt);
                    }
                }
            }

            if ([] === $triggers) {
                return;
            }

            $this->logger->info('Alert conditions crossed, notifying.', ['count' => count($triggers)]);

            foreach ($this->notifier->notifyAll($triggers) as $alertId => $delivered) {
                if ($delivered) {
                    $this->alerts->confirmDelivery($alertId, $claims[$alertId]);
                    unset($claims[$alertId]);
                }
            }
        } finally {
            foreach ($claims as $alertId => $token) {
                $this->alerts->releaseDelivery($alertId, $token);
            }
        }
    }
}
