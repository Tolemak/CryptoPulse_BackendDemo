<?php

namespace App\Tests\Service\Alert;

use App\Enum\AlertCondition;
use App\Enum\Pair;
use App\Exception\AlertNotFoundException;
use App\Service\Alert\AlertRepository;
use PHPUnit\Framework\TestCase;
use Predis\Client;

/**
 * Runs against a real Redis instance (TEST_REDIS_URL from phpunit.dist.xml).
 */
final class AlertRepositoryTest extends TestCase
{
    private Client $redis;
    private AlertRepository $repository;

    protected function setUp(): void
    {
        $this->redis = new Client($_ENV['REDIS_URL']);
        $this->redis->flushdb();
        $this->repository = new AlertRepository($this->redis);
    }

    protected function tearDown(): void
    {
        $this->redis->flushdb();
    }

    public function testSaveAndFindRoundTrips(): void
    {
        $createdAt = new \DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $expiresAt = new \DateTimeImmutable('+30 days');
        $this->repository->save('alert-1', Pair::BTC_USD, AlertCondition::Above, 60000.0, 'https://example.test/hook', $createdAt, $expiresAt, '8.8.4.40');

        $alert = $this->repository->find('alert-1');

        self::assertNotNull($alert);
        self::assertSame('alert-1', $alert->id);
        self::assertSame(Pair::BTC_USD, $alert->pair);
        self::assertSame(AlertCondition::Above, $alert->condition);
        self::assertSame(60000.0, $alert->threshold);
        self::assertSame('https://example.test/hook', $alert->webhookUrl);
        self::assertFalse($alert->fired);
        self::assertEquals($createdAt, $alert->createdAt);
        self::assertSame($expiresAt->getTimestamp(), $alert->expiresAt->getTimestamp());
    }

    public function testSavedAlertExpiresInRedis(): void
    {
        $this->save('alert-1', Pair::BTC_USD, new \DateTimeImmutable('+1 hour'));

        self::assertEqualsWithDelta(3600, $this->redis->ttl('alert:alert-1'), 5);
    }

    public function testFindReturnsNullForUnknownId(): void
    {
        self::assertNull($this->repository->find('does-not-exist'));
    }

    public function testFindReturnsNullForAnIncompleteHash(): void
    {
        $this->redis->hset('alert:partial', 'firedState', '1');
        $this->redis->hmset('alert:unknown-pair', [
            'pair' => 'NOPE_USD', 'condition' => 'above', 'threshold' => '1', 'webhookUrl' => 'https://example.test/hook',
            'createdAt' => '2026-01-01T00:00:00+00:00', 'expiresAt' => '2026-02-01T00:00:00+00:00', 'firedState' => '0',
        ]);

        self::assertNull($this->repository->find('partial'));
        self::assertNull($this->repository->find('unknown-pair'));
    }

    public function testGetThrowsForUnknownId(): void
    {
        $this->expectException(AlertNotFoundException::class);
        $this->repository->get('does-not-exist');
    }

    public function testFindByPairOnlyReturnsAlertsForThatPair(): void
    {
        $this->save('btc-1', Pair::BTC_USD);
        $this->save('btc-2', Pair::BTC_USD);
        $this->save('eth-1', Pair::ETH_USD);

        $btcAlerts = $this->repository->findByPair(Pair::BTC_USD);

        self::assertCount(2, $btcAlerts);
        self::assertSame(['btc-1', 'btc-2'], self::sortedIds($btcAlerts));
    }

    public function testFindByPairDropsIdsWhoseAlertExpired(): void
    {
        $this->save('btc-1', Pair::BTC_USD);
        $this->save('btc-2', Pair::BTC_USD);
        $this->redis->del(['alert:btc-2']);

        self::assertSame(['btc-1'], self::sortedIds($this->repository->findByPair(Pair::BTC_USD)));
        self::assertSame(['btc-1'], $this->redis->smembers('alerts:by_pair:BTC_USD'));
    }

    public function testCountActiveIgnoresExpiredAlerts(): void
    {
        $now = new \DateTimeImmutable();
        $this->save('live-1', Pair::BTC_USD, $now->modify('+1 day'));
        $this->save('live-2', Pair::ETH_USD, $now->modify('+1 day'));
        $this->save('gone', Pair::ETH_USD, $now->modify('-1 second'));

        self::assertSame(2, $this->repository->countActive($now));
    }

    public function testADeliveryIsClaimedByOneWorkerAtATimeAndIsNotYetFired(): void
    {
        $this->save('alert-1', Pair::BTC_USD);

        self::assertNotNull($this->repository->claimDelivery('alert-1'));
        self::assertNull($this->repository->claimDelivery('alert-1'));
        self::assertFalse($this->repository->get('alert-1')->fired);
    }

    public function testAConfirmedDeliveryIsFiredAndCannotBeClaimedAgain(): void
    {
        $this->save('alert-1', Pair::BTC_USD);

        $this->repository->confirmDelivery('alert-1', (string) $this->repository->claimDelivery('alert-1'));

        self::assertTrue($this->repository->get('alert-1')->fired);
        self::assertNull($this->repository->claimDelivery('alert-1'));
    }

    public function testAReleasedDeliveryCanBeClaimedAgain(): void
    {
        $this->save('alert-1', Pair::BTC_USD);

        $this->repository->releaseDelivery('alert-1', (string) $this->repository->claimDelivery('alert-1'));
        $this->repository->confirmDelivery('alert-1', (string) $this->repository->claimDelivery('alert-1'));

        self::assertTrue($this->repository->get('alert-1')->fired);
    }

    public function testAnAbandonedClaimExpires(): void
    {
        $repository = new AlertRepository($this->redis, claimTtlSeconds: 1);
        $this->save('alert-1', Pair::BTC_USD);
        self::assertNotNull($repository->claimDelivery('alert-1'));

        usleep(1_200_000);
        $repository->confirmDelivery('alert-1', (string) $repository->claimDelivery('alert-1'));

        self::assertTrue($repository->get('alert-1')->fired);
    }

    public function testAnExpiredClaimCannotReleaseTheNewerOne(): void
    {
        $repository = new AlertRepository($this->redis, claimTtlSeconds: 1);
        $this->save('alert-1', Pair::BTC_USD);
        $first = (string) $repository->claimDelivery('alert-1');
        usleep(1_200_000);
        self::assertNotNull($this->repository->claimDelivery('alert-1'));

        $repository->releaseDelivery('alert-1', $first);
        $repository->confirmDelivery('alert-1', $first);

        self::assertNull($this->repository->claimDelivery('alert-1'));
        self::assertFalse($this->repository->get('alert-1')->fired);
    }

    public function testALateConfirmationStillCountsWhenNobodyElseClaimed(): void
    {
        $repository = new AlertRepository($this->redis, claimTtlSeconds: 1);
        $this->save('alert-1', Pair::BTC_USD);
        $token = (string) $repository->claimDelivery('alert-1');
        usleep(1_200_000);

        $repository->confirmDelivery('alert-1', $token);

        self::assertTrue($repository->get('alert-1')->fired);
    }

    public function testAPriceReturningDuringADeliveryBeatsTheLaterConfirmation(): void
    {
        $this->save('alert-1', Pair::BTC_USD);
        $token = (string) $this->repository->claimDelivery('alert-1');

        $this->repository->rearm('alert-1');
        self::assertNull($this->repository->claimDelivery('alert-1'));
        $this->repository->confirmDelivery('alert-1', $token);

        self::assertFalse($this->repository->get('alert-1')->fired);
        self::assertNotNull($this->repository->claimDelivery('alert-1'));
    }

    public function testAConfirmationOlderThanALaterDeliveryIsIgnored(): void
    {
        $repository = new AlertRepository($this->redis, claimTtlSeconds: 1);
        $this->save('alert-1', Pair::BTC_USD);
        $first = (string) $repository->claimDelivery('alert-1');
        usleep(1_200_000);
        $this->repository->confirmDelivery('alert-1', (string) $this->repository->claimDelivery('alert-1'));
        $this->repository->rearm('alert-1');

        $repository->confirmDelivery('alert-1', $first);

        self::assertFalse($this->repository->get('alert-1')->fired);
    }

    public function testRearmAllowsTheNextClaim(): void
    {
        $this->save('alert-1', Pair::BTC_USD);
        $this->repository->confirmDelivery('alert-1', (string) $this->repository->claimDelivery('alert-1'));

        $this->repository->rearm('alert-1');

        self::assertFalse($this->repository->get('alert-1')->fired);
        self::assertNotNull($this->repository->claimDelivery('alert-1'));
    }

    public function testDeliveryStateNeverRecreatesAMissingAlert(): void
    {
        self::assertNull($this->repository->claimDelivery('gone'));
        $this->repository->confirmDelivery('gone', 'token');
        $this->repository->rearm('gone');

        self::assertSame(0, $this->redis->exists('alert:gone'));
    }

    public function testDeleteRemovesTheAlertAndItsIndexEntries(): void
    {
        $this->save('alert-1', Pair::BTC_USD);

        $this->repository->delete('alert-1');

        self::assertNull($this->repository->find('alert-1'));
        self::assertSame([], $this->repository->findByPair(Pair::BTC_USD));
        self::assertSame(0, $this->repository->countActive(new \DateTimeImmutable()));
        self::assertSame(0, $this->redis->exists(self::visitorKey('8.8.4.40')));
    }

    public function testVisitorCountDropsExpiredIdsAndIgnoresOtherVisitors(): void
    {
        $now = new \DateTimeImmutable();
        $this->save('short', Pair::BTC_USD, $now->modify('+1 hour'));
        $this->save('long', Pair::ETH_USD, $now->modify('+1 day'));
        $this->save('other', Pair::BTC_USD, $now->modify('+1 day'), '8.8.4.41');

        self::assertSame(2, $this->repository->countActiveByVisitor('8.8.4.40', $now));
        self::assertSame(1, $this->repository->countActiveByVisitor('8.8.4.40', $now->modify('+2 hours')));
        self::assertSame(['long'], $this->redis->zrange(self::visitorKey('8.8.4.40'), 0, -1));
    }

    public function testTheVisitorSetExpiresWithItsNewestAlert(): void
    {
        $this->save('alert-1', Pair::BTC_USD, new \DateTimeImmutable('+1 hour'));
        $this->save('alert-2', Pair::BTC_USD, new \DateTimeImmutable('+2 hours'));

        self::assertEqualsWithDelta(7200, $this->redis->ttl(self::visitorKey('8.8.4.40')), 5);
    }

    public function testAnAlertSavedWithoutAVisitorLoadsAndCanBeDeleted(): void
    {
        $this->save('old', Pair::BTC_USD);
        $this->redis->hdel('alert:old', ['visitorHash']);
        $this->redis->del([self::visitorKey('8.8.4.40')]);

        self::assertSame('old', $this->repository->get('old')->id);
        $this->repository->delete('old');

        self::assertNull($this->repository->find('old'));
        self::assertSame(0, $this->repository->countActive(new \DateTimeImmutable()));
    }

    private function save(string $id, Pair $pair, ?\DateTimeImmutable $expiresAt = null, string $visitor = '8.8.4.40'): void
    {
        $now = new \DateTimeImmutable();
        $this->repository->save($id, $pair, AlertCondition::Above, 60000.0, 'https://example.test/hook', $now, $expiresAt ?? $now->modify('+1 day'), $visitor);
    }

    private static function visitorKey(string $visitor): string
    {
        return 'alerts:by_visitor:'.hash('sha256', $visitor);
    }

    /**
     * @param \App\Dto\AlertView[] $alerts
     * @return string[]
     */
    private static function sortedIds(array $alerts): array
    {
        $ids = array_map(static fn ($a) => $a->id, $alerts);
        sort($ids);

        return $ids;
    }
}
