<?php

namespace App\Tests\Support;

use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Answers like the Redis adapter does when a full Redis rejects the write.
 */
final class RefusingPool extends ArrayAdapter
{
    public function save(CacheItemInterface $item): bool
    {
        return false;
    }
}
