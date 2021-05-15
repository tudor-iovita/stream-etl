<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Transformer;

use InvalidArgumentException;
use Vendor\StreamEtl\Contract\TransformerInterface;
use Vendor\StreamEtl\Deduplication\BloomFilter;
use Vendor\StreamEtl\Deduplication\LruKeyCache;

final class DeduplicateTransformer implements TransformerInterface
{
    /** @var string[] */
    private array $keyFields;

    private BloomFilter $bloomFilter;

    private LruKeyCache $lruCache;

    private int $duplicatesDropped = 0;

    /** @var (callable(array<string, mixed>, string): void)|null */
    private $onDuplicate;

    /**
     * @param string|string[] $keyFields Single field name or composite key fields
     * @param (callable(array<string, mixed>, string): void)|null $onDuplicate
     */
    public function __construct(
        $keyFields,
        int $expectedItems = 1000000,
        float $falsePositiveRate = 0.001,
        int $lruCapacity = 10000,
        ?callable $onDuplicate = null
    ) {
        $fields = is_array($keyFields) ? array_values($keyFields) : [$keyFields];
        if ($fields === []) {
            throw new InvalidArgumentException('At least one key field must be provided for deduplication.');
        }

        $this->keyFields = $fields;
        $this->bloomFilter = new BloomFilter($expectedItems, $falsePositiveRate);
        $this->lruCache = new LruKeyCache($lruCapacity);
        $this->onDuplicate = $onDuplicate;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>|null
     */
    public function transform(array $record): ?array
    {
        $compositeKey = $this->extractKey($record);

        if ($this->lruCache->contains($compositeKey)) {
            $this->recordDuplicate($record, $compositeKey);

            return null;
        }

        if ($this->bloomFilter->mightContain($compositeKey)) {
            $this->lruCache->put($compositeKey);
            $this->recordDuplicate($record, $compositeKey);

            return null;
        }

        $this->bloomFilter->add($compositeKey);
        $this->lruCache->put($compositeKey);

        return $record;
    }

    public function getDuplicatesDropped(): int
    {
        return $this->duplicatesDropped;
    }

    public function getFilterByteSize(): int
    {
        return $this->bloomFilter->getByteSize();
    }

    /**
     * @param array<string, mixed> $record
     */
    private function extractKey(array $record): string
    {
        $parts = [];
        foreach ($this->keyFields as $field) {
            if (!array_key_exists($field, $record) || $record[$field] === null) {
                $parts[] = '__NULL__';
            } elseif (is_scalar($record[$field])) {
                $parts[] = (string) $record[$field];
            } else {
                $parts[] = serialize($record[$field]);
            }
        }

        return implode("\x1F", $parts);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function recordDuplicate(array $record, string $key): void
    {
        $this->duplicatesDropped++;
        if ($this->onDuplicate !== null) {
            ($this->onDuplicate)($record, $key);
        }
    }
}
