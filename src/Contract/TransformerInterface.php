<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Contract;

interface TransformerInterface
{
    /**
     * Transform or enrich a single record.
     * Returning null signals that the record should be filtered out of the stream.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>|null
     */
    public function transform(array $record): ?array;
}
