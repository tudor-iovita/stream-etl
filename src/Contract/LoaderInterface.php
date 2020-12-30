<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Contract;

interface LoaderInterface
{
    /**
     * Persist a chunked batch of transformed records.
     *
     * @param iterable<int, array<string, mixed>> $batch
     */
    public function load(iterable $batch): void;
}
