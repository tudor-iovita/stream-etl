<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Transformer;

use Generator;
use InvalidArgumentException;
use Vendor\StreamEtl\Contract\LookupProviderInterface;
use Vendor\StreamEtl\Contract\StreamTransformerInterface;

final class LookupEnricherTransformer implements StreamTransformerInterface
{
    private LookupProviderInterface $provider;

    private string $foreignKeyField;

    private int $chunkSize;

    /** @var array<string, string> Map of targetField => lookupColumn */
    private array $fieldMap;

    /** @var (callable(array<string, mixed>, ?array<string, mixed>): array<string, mixed>)|null */
    private $hydrator;

    /**
     * @param array<string, string> $fieldMap Optional map of targetField => lookupColumn (defaults to merging all lookup columns)
     * @param (callable(array<string, mixed>, ?array<string, mixed>): array<string, mixed>)|null $hydrator
     */
    public function __construct(
        LookupProviderInterface $provider,
        string $foreignKeyField,
        int $chunkSize = 500,
        array $fieldMap = [],
        ?callable $hydrator = null
    ) {
        if (trim($foreignKeyField) === '') {
            throw new InvalidArgumentException('Foreign key field name cannot be empty.');
        }

        if ($chunkSize < 1) {
            throw new InvalidArgumentException('Lookup chunk size must be at least 1.');
        }

        $this->provider = $provider;
        $this->foreignKeyField = $foreignKeyField;
        $this->chunkSize = $chunkSize;
        $this->fieldMap = $fieldMap;
        $this->hydrator = $hydrator;
    }

    /**
     * @param iterable<int, array<string, mixed>> $records
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    public function transformStream(iterable $records): Generator
    {
        $buffer = [];

        foreach ($records as $lineNumber => $record) {
            $buffer[] = ['line' => $lineNumber, 'record' => $record];

            if (count($buffer) >= $this->chunkSize) {
                yield from $this->flushBuffer($buffer);
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            yield from $this->flushBuffer($buffer);
        }
    }

    /**
     * @param array<int, array{line: int, record: array<string, mixed>}> $buffer
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    private function flushBuffer(array $buffer): Generator
    {
        $keys = [];
        foreach ($buffer as $entry) {
            $rawKey = $entry['record'][$this->foreignKeyField] ?? null;
            if (is_int($rawKey) || is_string($rawKey)) {
                $keys[] = $rawKey;
            }
        }

        $lookupData = $keys !== [] ? $this->provider->fetchByKeys($keys) : [];

        foreach ($buffer as $entry) {
            $record = $entry['record'];
            $rawKey = $record[$this->foreignKeyField] ?? null;
            $matched = (is_int($rawKey) || is_string($rawKey)) && isset($lookupData[$rawKey])
                ? $lookupData[$rawKey]
                : null;

            yield $entry['line'] => $this->hydrateRecord($record, $matched);
        }
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed>|null $lookupRow
     * @return array<string, mixed>
     */
    private function hydrateRecord(array $record, ?array $lookupRow): array
    {
        if ($this->hydrator !== null) {
            return ($this->hydrator)($record, $lookupRow);
        }

        if ($this->fieldMap !== []) {
            foreach ($this->fieldMap as $targetField => $sourceColumn) {
                $record[$targetField] = $lookupRow[$sourceColumn] ?? null;
            }

            return $record;
        }

        if ($lookupRow !== null) {
            return array_merge($record, $lookupRow);
        }

        return $record;
    }
}
