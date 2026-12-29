<?php

namespace App\Tests\Service\Exchange;

use App\Enum\Pair;
use App\Service\Exchange\CoinGeckoIdMapper;
use PHPUnit\Framework\TestCase;

final class CoinGeckoIdMapperTest extends TestCase
{
    public function testEveryPairHasAMapping(): void
    {
        $mapper = new CoinGeckoIdMapper();

        foreach (Pair::cases() as $pair) {
            self::assertNotSame('', $mapper->toCoinGeckoId($pair), $pair->value.' has no CoinGecko id mapping');
        }
    }
}
