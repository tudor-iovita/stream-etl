<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Contract;

use Generator;

interface ExtractorInterface
{
    /**
     * Yield records lazily one by one from the underlying data source.
     *
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    public function extract(): Generator;
}
