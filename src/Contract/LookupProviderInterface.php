<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Contract;

interface LookupProviderInterface
{
    /**
     * Fetch reference records indexed by their lookup key in a single batch operation.
     *
     * @param array<int, int|string> $keys
     * @return array<int|string, array<string, mixed>>
     */
    public function fetchByKeys(array $keys): array;
}
