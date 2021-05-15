<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Deduplication;

use InvalidArgumentException;

final class LruKeyCache
{
    private int $capacity;

    /** @var array<string, true> */
    private array $entries = [];

    public function __construct(int $capacity = 10000)
    {
        if ($capacity < 1) {
            throw new InvalidArgumentException('LRU cache capacity must be at least 1.');
        }

        $this->capacity = $capacity;
    }

    public function contains(string $key): bool
    {
        if (!isset($this->entries[$key])) {
            return false;
        }

        // Refresh recency in PHP's ordered hash map
        unset($this->entries[$key]);
        $this->entries[$key] = true;

        return true;
    }

    public function put(string $key): void
    {
        if (isset($this->entries[$key])) {
            unset($this->entries[$key]);
        } elseif (count($this->entries) >= $this->capacity) {
            $oldestKey = array_key_first($this->entries);
            if ($oldestKey !== null) {
                unset($this->entries[$oldestKey]);
            }
        }

        $this->entries[$key] = true;
    }

    public function count(): int
    {
        return count($this->entries);
    }
}
