<?php

namespace App\Dto;

final readonly class PriceRefresh
{
    /**
     * @param AggregatedPrice[] $prices verified prices, including those the cache refused
     * @param bool              $stored whether the cache took every one of them
     */
    public function __construct(
        public array $prices,
        public bool $stored,
    ) {
    }
}
