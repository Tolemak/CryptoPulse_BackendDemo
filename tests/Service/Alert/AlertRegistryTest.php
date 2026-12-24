<?php

namespace App\Tests\Service\Alert;

use App\Dto\AlertView;
use App\Enum\AlertCondition;
use App\Enum\Pair;
use App\Exception\AlertCapacityReachedException;
use App\Exception\VisitorAlertLimitReachedException;
use App\Service\Alert\AlertRegistry;
use App\Service\Alert\AlertRepository;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Symfony\Component\Uid\Uuid;

final class AlertRegistryTest extends TestCase
{
    private AlertRepository $repository;

    protected function setUp(): void
    {
        $redis = new Client($_ENV['REDIS_URL']);
        $redis->flushdb();
        $this->repository = new AlertRepository($redis);
    }

    public function testRegisterStoresAnExpiringAlertUnderAUuid(): void
    {
        $alert = (new AlertRegistry($this->repository, ttlDays: 7))->register(Pair::BTC_USD, AlertCondition::Below, 50000.0, 'https://example.test/hook', '8.8.4.40');

        self::assertTrue(Uuid::isValid($alert->id));
        self::assertSame(7, $alert->createdAt->diff($alert->expiresAt)->days);
        self::assertSame(1, $this->repository->countActive(new \DateTimeImmutable()));
    }

    public function testRegisterRefusesOnceTheCapIsReached(): void
    {
        $registry = new AlertRegistry($this->repository, maxActive: 2);
        $registry->register(Pair::BTC_USD, AlertCondition::Above, 1.0, 'https://example.test/hook', '8.8.4.40');
        $registry->register(Pair::ETH_USD, AlertCondition::Above, 1.0, 'https://example.test/hook', '8.8.4.41');

        $this->expectException(AlertCapacityReachedException::class);
        $registry->register(Pair::SOL_USD, AlertCondition::Above, 1.0, 'https://example.test/hook', '8.8.4.42');
    }

    public function testRegisterRefusesTheTwentyFirstActiveAlertOfOneVisitor(): void
    {
        $registry = new AlertRegistry($this->repository);
        $first = self::register($registry, '8.8.4.40');
        for ($i = 1; $i < 20; ++$i) {
            self::register($registry, '8.8.4.40');
        }

        try {
            self::register($registry, '8.8.4.40');
            self::fail('The 21st active alert was accepted.');
        } catch (VisitorAlertLimitReachedException $e) {
            self::assertSame('This address already has 20 active alerts. Delete one or wait until one expires.', $e->getMessage());
        }
        self::register($registry, '8.8.4.41');
        self::assertSame(21, $this->repository->countActive(new \DateTimeImmutable()));

        $this->repository->delete($first->id);
        self::register($registry, '8.8.4.40');

        $this->expectException(VisitorAlertLimitReachedException::class);
        self::register($registry, '8.8.4.40');
    }

    public function testTheSharedCapIsCheckedBeforeTheVisitorCap(): void
    {
        $registry = new AlertRegistry($this->repository, maxActive: 1, maxActivePerVisitor: 1);
        self::register($registry, '8.8.4.40');

        $this->expectException(AlertCapacityReachedException::class);
        self::register($registry, '8.8.4.40');
    }

    private static function register(AlertRegistry $registry, string $visitor): AlertView
    {
        return $registry->register(Pair::BTC_USD, AlertCondition::Above, 1.0, 'https://example.test/hook', $visitor);
    }
}
