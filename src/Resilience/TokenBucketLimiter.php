<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Resilience;

use InvalidArgumentException;

final class TokenBucketLimiter
{
    private float $tokensPerSecond;

    private float $capacity;

    private float $tokens;

    private int $lastRefillNs;

    public function __construct(float $recordsPerSecond, ?float $burstCapacity = null)
    {
        if ($recordsPerSecond <= 0.0) {
            throw new InvalidArgumentException('Rate limit must be greater than 0 records per second.');
        }

        $this->tokensPerSecond = $recordsPerSecond;
        $this->capacity = $burstCapacity !== null ? max(1.0, $burstCapacity) : $recordsPerSecond;
        $this->tokens = $this->capacity;
        $this->lastRefillNs = hrtime(true);
    }

    public function consume(float $cost = 1.0): void
    {
        $this->refill();

        if ($this->tokens < $cost) {
            $deficit = $cost - $this->tokens;
            $sleepMicroseconds = (int) ceil(($deficit / $this->tokensPerSecond) * 1000000);
            if ($sleepMicroseconds > 0) {
                usleep($sleepMicroseconds);
            }
            $this->refill();
        }

        $this->tokens = max(0.0, $this->tokens - $cost);
    }

    public function getAvailableTokens(): float
    {
        $this->refill();

        return $this->tokens;
    }

    private function refill(): void
    {
        $nowNs = hrtime(true);
        $elapsedSeconds = ($nowNs - $this->lastRefillNs) / 1000000000;

        if ($elapsedSeconds > 0.0) {
            $this->tokens = min($this->capacity, $this->tokens + ($elapsedSeconds * $this->tokensPerSecond));
            $this->lastRefillNs = $nowNs;
        }
    }
}
