<?php

namespace App\Service\Alert;

use App\Dto\AlertView;
use App\Enum\AlertCondition;
use App\Enum\Pair;
use App\Exception\AlertNotFoundException;
use Predis\ClientInterface;

/**
 * Talks to Predis directly — this is the alert system of record, not a cache.
 *
 * A delivery is claimed under a token in a separate, expiring key and the
 * alert only counts as fired once that delivery is confirmed. The hash keeps
 * the latest token until then, so a confirmation is ignored after a newer
 * claim or after the price has returned. The time limit has to exceed the
 * slowest webhook round and stay under the poll cadence.
 */
class AlertRepository
{
    private const string EXPIRY_INDEX = 'alerts:expiry';

    private const array REQUIRED_FIELDS = ['pair', 'condition', 'threshold', 'webhookUrl', 'createdAt', 'expiresAt', 'firedState'];

    private const string CLAIM_DELIVERY = <<<'LUA'
        if redis.call('HGET', KEYS[1], 'firedState') == '0' and redis.call('SET', KEYS[2], ARGV[1], 'NX', 'EX', ARGV[2]) then
            redis.call('HSET', KEYS[1], 'claim', ARGV[1], 'claimedPriceAt', ARGV[3])
            return 1
        end
        return 0
        LUA;

    private const string CONFIRM_DELIVERY = <<<'LUA'
        if redis.call('GET', KEYS[2]) == ARGV[1] then
            redis.call('DEL', KEYS[2])
        end
        if redis.call('HGET', KEYS[1], 'claim') ~= ARGV[1] then
            return 0
        end
        redis.call('HDEL', KEYS[1], 'claim')
        redis.call('HSET', KEYS[1], 'firedState', '1')
        return 1
        LUA;

    private const string RELEASE_DELIVERY = <<<'LUA'
        if redis.call('GET', KEYS[1]) == ARGV[1] then
            return redis.call('DEL', KEYS[1])
        end
        return 0
        LUA;

    private const string REARM = <<<'LUA'
        local claimedPriceAt = redis.call('HGET', KEYS[1], 'claimedPriceAt')
        if claimedPriceAt and tonumber(ARGV[1]) < tonumber(claimedPriceAt) then
            return 0
        end
        redis.call('HDEL', KEYS[1], 'claim')
        if redis.call('HGET', KEYS[1], 'firedState') == '1' then
            redis.call('HSET', KEYS[1], 'firedState', '0')
        end
        return 0
        LUA;

    public function __construct(
        private readonly ClientInterface $redis,
        private readonly int $claimTtlSeconds = 3000,
    ) {
    }

    public function save(string $id, Pair $pair, AlertCondition $condition, float $threshold, string $webhookUrl, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt, string $visitor): void
    {
        $visitorHash = hash('sha256', $visitor);

        $this->redis->multi();
        $this->redis->hmset(self::hashKey($id), [
            'pair' => $pair->value,
            'condition' => $condition->value,
            'threshold' => (string) $threshold,
            'webhookUrl' => $webhookUrl,
            'createdAt' => $createdAt->format(DATE_ATOM),
            'expiresAt' => $expiresAt->format(DATE_ATOM),
            'firedState' => '0',
            'visitorHash' => $visitorHash,
        ]);
        $this->redis->expireat(self::hashKey($id), $expiresAt->getTimestamp());
        $this->redis->sadd(self::byPairKey($pair), [$id]);
        $this->redis->zadd(self::EXPIRY_INDEX, [$id => $expiresAt->getTimestamp()]);
        $this->redis->zadd(self::byVisitorKey($visitorHash), [$id => $expiresAt->getTimestamp()]);
        $this->redis->expireat(self::byVisitorKey($visitorHash), $expiresAt->getTimestamp());
        $this->redis->exec();
    }

    public function find(string $id): ?AlertView
    {
        $data = $this->redis->hgetall(self::hashKey($id));
        if ($data === [] || $data === null) {
            return null;
        }

        return self::hydrate($id, $data);
    }

    public function get(string $id): AlertView
    {
        return $this->find($id) ?? throw new AlertNotFoundException($id);
    }

    /**
     * Ids whose alert has expired are dropped from the pair index on the way.
     *
     * @return AlertView[]
     */
    public function findByPair(Pair $pair): array
    {
        $alerts = [];
        $stale = [];
        foreach ($this->redis->smembers(self::byPairKey($pair)) as $id) {
            $alert = $this->find($id);
            if ($alert !== null) {
                $alerts[] = $alert;
            } else {
                $stale[] = $id;
            }
        }

        if ([] !== $stale) {
            $this->redis->srem(self::byPairKey($pair), $stale);
        }

        return $alerts;
    }

    public function countActive(\DateTimeImmutable $now): int
    {
        $this->redis->zremrangebyscore(self::EXPIRY_INDEX, '-inf', $now->getTimestamp());

        return $this->redis->zcard(self::EXPIRY_INDEX);
    }

    public function countActiveByVisitor(string $visitor, \DateTimeImmutable $now): int
    {
        $key = self::byVisitorKey(hash('sha256', $visitor));
        $this->redis->zremrangebyscore($key, '-inf', $now->getTimestamp());

        return $this->redis->zcard($key);
    }

    public function delete(string $id): void
    {
        $alert = $this->get($id);
        $visitorHash = $this->redis->hget(self::hashKey($id), 'visitorHash');

        $this->redis->multi();
        $this->redis->del([self::hashKey($id), self::claimKey($id)]);
        $this->redis->srem(self::byPairKey($alert->pair), [$id]);
        $this->redis->zrem(self::EXPIRY_INDEX, $id);
        if (null !== $visitorHash) {
            $this->redis->zrem(self::byVisitorKey($visitorHash), $id);
        }
        $this->redis->exec();
    }

    /**
     * @return string|null the claim token, null when the alert is fired, gone or claimed
     */
    public function claimDelivery(string $id, \DateTimeImmutable $observedAt = new \DateTimeImmutable()): ?string
    {
        $token = bin2hex(random_bytes(16));
        $claimed = 1 === (int) $this->redis->eval(self::CLAIM_DELIVERY, 2, self::hashKey($id), self::claimKey($id), $token, (string) $this->claimTtlSeconds, $observedAt->format('U.u'));

        return $claimed ? $token : null;
    }

    public function confirmDelivery(string $id, string $token): void
    {
        $this->redis->eval(self::CONFIRM_DELIVERY, 2, self::hashKey($id), self::claimKey($id), $token);
    }

    public function releaseDelivery(string $id, string $token): void
    {
        $this->redis->eval(self::RELEASE_DELIVERY, 1, self::claimKey($id), $token);
    }

    public function rearm(string $id, \DateTimeImmutable $observedAt = new \DateTimeImmutable()): void
    {
        $this->redis->eval(self::REARM, 1, self::hashKey($id), $observedAt->format('U.u'));
    }

    /**
     * @param array<string, string> $data
     */
    private static function hydrate(string $id, array $data): ?AlertView
    {
        if ([] !== array_diff(self::REQUIRED_FIELDS, array_keys($data))) {
            return null;
        }

        $pair = Pair::tryFrom($data['pair']);
        $condition = AlertCondition::tryFrom($data['condition']);
        if (null === $pair || null === $condition) {
            return null;
        }

        return new AlertView(
            id: $id,
            pair: $pair,
            condition: $condition,
            threshold: (float) $data['threshold'],
            webhookUrl: $data['webhookUrl'],
            createdAt: new \DateTimeImmutable($data['createdAt']),
            expiresAt: new \DateTimeImmutable($data['expiresAt']),
            fired: '1' === $data['firedState'],
        );
    }

    private static function hashKey(string $id): string
    {
        return "alert:{$id}";
    }

    private static function claimKey(string $id): string
    {
        return "alert:claim:{$id}";
    }

    private static function byPairKey(Pair $pair): string
    {
        return "alerts:by_pair:{$pair->value}";
    }

    private static function byVisitorKey(string $visitorHash): string
    {
        return "alerts:by_visitor:{$visitorHash}";
    }
}
