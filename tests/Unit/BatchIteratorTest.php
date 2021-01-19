<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Unit;

use EmptyIterator;
use Generator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Vendor\StreamEtl\Pipeline\BatchIterator;

final class BatchIteratorTest extends TestCase
{
    public function testChunksGeneratorIntoFixedBatchesAndFlushesRemainder(): void
    {
        $generator = (static function (): Generator {
            for ($i = 1; $i <= 7; $i++) {
                yield $i => ['id' => $i];
            }
        })();

        $iterator = new BatchIterator($generator, 3);
        $batches = iterator_to_array($iterator, true);

        self::assertCount(3, $batches);
        self::assertSame([['id' => 1], ['id' => 2], ['id' => 3]], $batches[0]);
        self::assertSame([['id' => 4], ['id' => 5], ['id' => 6]], $batches[1]);
        self::assertSame([['id' => 7]], $batches[2]);
    }

    public function testYieldsNothingForEmptySource(): void
    {
        $iterator = new BatchIterator(new EmptyIterator(), 100);

        self::assertSame([], iterator_to_array($iterator));
    }

    public function testThrowsExceptionWhenBatchSizeIsLessThanOne(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new BatchIterator([], 0);
    }
}
