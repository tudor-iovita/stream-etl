<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Transformer;

use Vendor\StreamEtl\Contract\TransformerInterface;
use Vendor\StreamEtl\Resilience\TokenBucketLimiter;

final class RateLimitTransformer implements TransformerInterface
{
    private TokenBucketLimiter $limiter;

    public function __construct(TokenBucketLimiter $limiter)
    {
        $this->limiter = $limiter;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>|null
     */
    public function transform(array $record): ?array
    {
        $this->limiter->consume(1.0);

        return $record;
    }
}
