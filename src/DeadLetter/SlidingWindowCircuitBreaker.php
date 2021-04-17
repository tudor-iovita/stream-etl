<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\DeadLetter;

use InvalidArgumentException;
use Vendor\StreamEtl\Exception\CircuitBreakerOpenException;

final class SlidingWindowCircuitBreaker
{
    private int $windowSize;

    private float $maxFailureRate;

    private int $minimumSamples;

    /** @var bool[] */
    private array $window = [];

    private int $failureCount = 0;

    /**
     * @param int   $windowSize     Number of recent records tracked in the sliding window
     * @param float $maxFailureRate Maximum allowed failure ratio (0.05 = 5%)
     * @param int   $minimumSamples Minimum records evaluated before tripping
     */
    public function __construct(
        int $windowSize = 200,
        float $maxFailureRate = 0.05,
        int $minimumSamples = 20
    ) {
        if ($windowSize < 1) {
            throw new InvalidArgumentException('Circuit breaker window size must be at least 1.');
        }

        if ($maxFailureRate <= 0.0 || $maxFailureRate > 1.0) {
            throw new InvalidArgumentException('Max failure rate must be between 0.0 (exclusive) and 1.0 (inclusive).');
        }

        $this->windowSize = $windowSize;
        $this->maxFailureRate = $maxFailureRate;
        $this->minimumSamples = max(1, min($minimumSamples, $windowSize));
    }

    public function recordSuccess(): void
    {
        $this->pushOutcome(true);
    }

    public function recordFailure(): void
    {
        $this->pushOutcome(false);

        $sampleCount = count($this->window);
        if ($sampleCount >= $this->minimumSamples && $this->getFailureRate() > $this->maxFailureRate) {
            throw new CircuitBreakerOpenException(sprintf(
                'Dead-letter circuit breaker tripped: %.2f%% failure rate (%d/%d) exceeded %.2f%% threshold.',
                $this->getFailureRate() * 100,
                $this->failureCount,
                $sampleCount,
                $this->maxFailureRate * 100
            ));
        }
    }

    public function getFailureRate(): float
    {
        $total = count($this->window);
        if ($total === 0) {
            return 0.0;
        }

        return $this->failureCount / $total;
    }

    private function pushOutcome(bool $succeeded): void
    {
        if (count($this->window) >= $this->windowSize) {
            $evicted = array_shift($this->window);
            if ($evicted === false) {
                $this->failureCount--;
            }
        }

        $this->window[] = $succeeded;
        if (!$succeeded) {
            $this->failureCount++;
        }
    }
}
