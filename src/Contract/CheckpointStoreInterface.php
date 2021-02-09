<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Contract;

use Vendor\StreamEtl\Checkpoint\Checkpoint;

interface CheckpointStoreInterface
{
    /**
     * Persist the latest job progress checkpoint.
     */
    public function save(string $jobId, Checkpoint $state): void;

    /**
     * Load the last saved checkpoint for a job, or null if none exists yet.
     */
    public function load(string $jobId): ?Checkpoint;
}
