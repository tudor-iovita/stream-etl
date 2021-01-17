<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Transformer;

use Vendor\StreamEtl\Contract\TransformerInterface;

final class FilterTransformer implements TransformerInterface
{
    /** @var callable(array<string, mixed>): bool */
    private $predicate;

    /**
     * @param callable(array<string, mixed>): bool $predicate
     */
    public function __construct(callable $predicate)
    {
        $this->predicate = $predicate;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>|null
     */
    public function transform(array $record): ?array
    {
        if (!($this->predicate)($record)) {
            return null;
        }

        return $record;
    }
}
