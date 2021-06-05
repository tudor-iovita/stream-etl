<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Lookup;

use Vendor\StreamEtl\Contract\LookupProviderInterface;

final class ArrayLookupProvider implements LookupProviderInterface
{
    /** @var array<int|string, array<string, mixed>> */
    private array $referenceMap;

    /**
     * @param array<int|string, array<string, mixed>> $referenceMap
     */
    public function __construct(array $referenceMap)
    {
        $this->referenceMap = $referenceMap;
    }

    /**
     * @param array<int, int|string> $keys
     * @return array<int|string, array<string, mixed>>
     */
    public function fetchByKeys(array $keys): array
    {
        $matched = [];

        foreach ($keys as $key) {
            if (array_key_exists($key, $this->referenceMap)) {
                $matched[$key] = $this->referenceMap[$key];
            }
        }

        return $matched;
    }
}
