<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Vendor\StreamEtl\Resilience\TokenBucketLimiter;
use Vendor\StreamEtl\Transformer\RateLimitTransformer;

final class TokenBucketLimiterTest extends TestCase
{
    public function testThrottlesBurstConsumptionSmoothly(): void
    {
        $limiter = new TokenBucketLimiter(100.0, 2.0);
        $transformer = new RateLimitTransformer($limiter);

        $start = hrtime(true);
        // First 2 consume burst capacity immediately; 3rd waits ~10ms
        $transformer->transform(['id' => 1]);
        $transformer->transform(['id' => 2]);
        $transformer->transform(['id' => 3]);
        $elapsedMs = (hrtime(true) - $start) / 1000000;

        self::assertGreaterThanOrEqual(8.0, $elapsedMs);
    }

    public function testRejectsNonPositiveRate(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TokenBucketLimiter(0.0);
    }
}
