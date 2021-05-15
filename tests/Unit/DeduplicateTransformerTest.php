<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vendor\StreamEtl\Deduplication\BloomFilter;
use Vendor\StreamEtl\Deduplication\LruKeyCache;
use Vendor\StreamEtl\Transformer\DeduplicateTransformer;

final class DeduplicateTransformerTest extends TestCase
{
    public function testDropsSingleAndCompositeDuplicatesInBoundedMemory(): void
    {
        $seenDuplicates = [];
        $dedup = new DeduplicateTransformer(
            ['tenant_id', 'order_id'],
            10000,
            0.001,
            100,
            static function (array $record) use (&$seenDuplicates): void {
                $seenDuplicates[] = $record['order_id'];
            }
        );

        $r1 = ['tenant_id' => 1, 'order_id' => 'ORD-100', 'amount' => 50];
        $r2 = ['tenant_id' => 1, 'order_id' => 'ORD-100', 'amount' => 50]; // duplicate
        $r3 = ['tenant_id' => 2, 'order_id' => 'ORD-100', 'amount' => 75]; // different tenant -> unique

        self::assertSame($r1, $dedup->transform($r1));
        self::assertNull($dedup->transform($r2));
        self::assertSame($r3, $dedup->transform($r3));
        self::assertSame(1, $dedup->getDuplicatesDropped());
        self::assertSame(['ORD-100'], $seenDuplicates);
    }

    public function testLruCacheEvictsOldestEntryWhenCapacityReached(): void
    {
        $lru = new LruKeyCache(2);
        $lru->put('a');
        $lru->put('b');
        self::assertTrue($lru->contains('a')); // refreshes 'a', making 'b' oldest
        $lru->put('c'); // evicts 'b'

        self::assertTrue($lru->contains('a'));
        self::assertFalse($lru->contains('b'));
        self::assertTrue($lru->contains('c'));
        self::assertSame(2, $lru->count());
    }

    public function testBloomFilterUsesCompactMemoryFootprint(): void
    {
        $filter = new BloomFilter(1000000, 0.001);
        // 1M items at 0.1% FP requires ~1.79 MB
        self::assertLessThan(2 * 1024 * 1024, $filter->getByteSize());

        $filter->add('customer_42');
        self::assertTrue($filter->mightContain('customer_42'));
        self::assertFalse($filter->mightContain('customer_never_added_999'));
    }
}
