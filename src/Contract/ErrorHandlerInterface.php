<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Contract;

use Throwable;

interface ErrorHandlerInterface
{
    /**
     * Handle a record-level extraction, transformation, or validation failure.
     *
     * @param mixed $rawRecord
     */
    public function handle(Throwable $e, $rawRecord, int $lineNumber): void;
}
