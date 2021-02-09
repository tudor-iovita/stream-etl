<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Checkpoint;

use DateTimeImmutable;

final class Checkpoint
{
    private string $jobId;

    private int $byteOffset;

    private int $recordIndex;

    private DateTimeImmutable $updatedAt;

    public function __construct(
        string $jobId,
        int $byteOffset,
        int $recordIndex,
        ?DateTimeImmutable $updatedAt = null
    ) {
        $this->jobId = $jobId;
        $this->byteOffset = $byteOffset;
        $this->recordIndex = $recordIndex;
        $this->updatedAt = $updatedAt ?? new DateTimeImmutable('now');
    }

    public function getJobId(): string
    {
        return $this->jobId;
    }

    public function getByteOffset(): int
    {
        return $this->byteOffset;
    }

    public function getRecordIndex(): int
    {
        return $this->recordIndex;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
