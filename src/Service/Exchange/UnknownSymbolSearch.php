<?php

namespace App\Service\Exchange;

use App\Enum\Pair;

/**
 * Halves a refused batch until one pair is left to blame. The halves put aside
 * on the way are then asked for together, which costs one request instead of
 * one per half: n pairs with one unknown symbol take about log2(n) + 2.
 */
final class UnknownSymbolSearch
{
    /** @var list<Pair> pairs with at least one unknown symbol among them */
    private array $suspects;

    /** @var list<Pair> */
    private array $batch = [];

    /** @var list<Pair> */
    private array $otherHalf = [];

    /** @var list<Pair> */
    private array $putAside = [];

    /** @var list<Pair> */
    private array $unknown = [];

    /**
     * @param list<Pair> $refused
     */
    public function __construct(array $refused)
    {
        $this->suspects = $refused;
    }

    /**
     * @return list<Pair> empty once every pair is either answered or known to be refused
     */
    public function nextBatch(): array
    {
        if (count($this->suspects) > 1) {
            $half = intdiv(count($this->suspects) + 1, 2);
            $this->batch = array_slice($this->suspects, 0, $half);
            $this->otherHalf = array_slice($this->suspects, $half);

            return $this->batch;
        }

        $this->unknown = [...$this->unknown, ...$this->suspects];
        $this->batch = $this->putAside;
        $this->suspects = $this->otherHalf = $this->putAside = [];

        return $this->batch;
    }

    public function batchAccepted(): void
    {
        $this->suspects = $this->otherHalf;
    }

    public function batchRefused(): void
    {
        $this->suspects = $this->batch;
        $this->putAside = [...$this->putAside, ...$this->otherHalf];
    }

    /**
     * @return list<Pair>
     */
    public function unknown(): array
    {
        return $this->unknown;
    }

    /**
     * @return list<Pair> the refused pairs an interrupted search could not tell apart
     */
    public function unresolved(): array
    {
        return $this->suspects;
    }
}
