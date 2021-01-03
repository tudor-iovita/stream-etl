<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Pipeline;

final class PipelineResult
{
    private int $totalRead;

    private int $processed;

    private int $skipped;

    private int $failed;

    private int $peakMemoryBytes;

    private float $elapsedSeconds;

    public function __construct(
        int $totalRead,
        int $processed,
        int $skipped,
        int $failed,
        int $peakMemoryBytes,
        float $elapsedSeconds
    ) {
        $this->totalRead = $totalRead;
        $this->processed = $processed;
        $this->skipped = $skipped;
        $this->failed = $failed;
        $this->peakMemoryBytes = $peakMemoryBytes;
        $this->elapsedSeconds = $elapsedSeconds;
    }

    public function getTotalRead(): int
    {
        return $this->totalRead;
    }

    public function getProcessed(): int
    {
        return $this->processed;
    }

    public function getSkipped(): int
    {
        return $this->skipped;
    }

    public function getFailed(): int
    {
        return $this->failed;
    }

    public function getPeakMemoryBytes(): int
    {
        return $this->peakMemoryBytes;
    }

    public function getElapsedSeconds(): float
    {
        return $this->elapsedSeconds;
    }
}
