<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Contract;

use Generator;

interface StreamTransformerInterface
{
    /**
     * Transform a stream of records lazily (e.g. for windowed batch lookups or buffering).
     *
     * @param iterable<int, array<string, mixed>> $records
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    public function transformStream(iterable $records): Generator;
}
