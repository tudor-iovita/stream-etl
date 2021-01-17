<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Transformer;

use Vendor\StreamEtl\Contract\TransformerInterface;

final class CallableTransformer implements TransformerInterface
{
    /** @var callable(array<string, mixed>): (?array<string, mixed>) */
    private $callback;

    /**
     * @param callable(array<string, mixed>): (?array<string, mixed>) $callback
     */
    public function __construct(callable $callback)
    {
        $this->callback = $callback;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>|null
     */
    public function transform(array $record): ?array
    {
        return ($this->callback)($record);
    }
}
