<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Pipeline;

use Generator;
use InvalidArgumentException;
use IteratorAggregate;

/**
 * @template TKey
 * @template TValue
 * @implements IteratorAggregate<int, array<int, TValue>>
 */
final class BatchIterator implements IteratorAggregate
{
    /** @var iterable<TKey, TValue> */
    private iterable $source;

    private int $batchSize;

    /**
     * @param iterable<TKey, TValue> $source
     */
    public function __construct(iterable $source, int $batchSize = 500)
    {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Batch size must be at least 1.');
        }

        $this->source = $source;
        $this->batchSize = $batchSize;
    }

    /**
     * @return Generator<int, array<int, TValue>, mixed, void>
     */
    public function getIterator(): Generator
    {
        $batch = [];
        $batchIndex = 0;

        foreach ($this->source as $item) {
            $batch[] = $item;

            if (count($batch) >= $this->batchSize) {
                yield $batchIndex++ => $batch;
                $batch = [];
            }
        }

        if ($batch !== []) {
            yield $batchIndex => $batch;
        }
    }
}
