<?php

namespace App\Service\Alert;

use App\Dto\AlertView;
use App\Enum\AlertCondition;
use App\Enum\Pair;
use App\Exception\AlertCapacityReachedException;
use App\Exception\VisitorAlertLimitReachedException;
use Symfony\Component\Uid\Uuid;

/**
 * Alerts are created anonymously, so storage is bounded twice: every alert
 * expires, and there is a hard cap on how many can be active at once.
 */
final class AlertRegistry
{
    public function __construct(
        private readonly AlertRepository $alerts,
        private readonly int $maxActive = 500,
        private readonly int $ttlDays = 30,
        private readonly int $maxActivePerVisitor = 20,
    ) {
    }

    public function register(Pair $pair, AlertCondition $condition, float $threshold, string $webhookUrl, string $visitor): AlertView
    {
        $now = new \DateTimeImmutable();
        if ($this->alerts->countActive($now) >= $this->maxActive) {
            throw new AlertCapacityReachedException();
        }
        if ($this->alerts->countActiveByVisitor($visitor, $now) >= $this->maxActivePerVisitor) {
            throw new VisitorAlertLimitReachedException($this->maxActivePerVisitor);
        }

        $id = Uuid::v7()->toRfc4122();
        $this->alerts->save($id, $pair, $condition, $threshold, $webhookUrl, $now, $now->modify("+{$this->ttlDays} days"), $visitor);

        return $this->alerts->get($id);
    }
}
