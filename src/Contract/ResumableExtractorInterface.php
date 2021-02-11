<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Contract;

use Vendor\StreamEtl\Checkpoint\Checkpoint;

interface ResumableExtractorInterface extends ExtractorInterface
{
    /**
     * Position the underlying stream cursor at the saved checkpoint before calling extract().
     */
    public function resumeFrom(Checkpoint $checkpoint): void;

    /**
     * Return the current stream byte offset (or 0 if the format is node-indexed).
     */
    public function getByteOffset(): int;

    /**
     * Return the 1-based index of the last yielded record.
     */
    public function getRecordIndex(): int;
}
