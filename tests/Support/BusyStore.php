<?php

namespace App\Tests\Support;

use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

/**
 * A lock somebody else holds for the given number of attempts.
 */
final class BusyStore implements PersistingStoreInterface
{
    public function __construct(private int $conflicts)
    {
    }

    public function save(Key $key): void
    {
        if ($this->conflicts > 0) {
            --$this->conflicts;

            throw new LockConflictedException();
        }
    }

    public function delete(Key $key): void
    {
    }

    public function exists(Key $key): bool
    {
        return false;
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
    }
}
