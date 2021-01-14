<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vendor\StreamEtl\Extractor\JsonExtractor;

final class JsonExtractorTest extends TestCase
{
    public function testExtractsNdjsonLinesLazily(): void
    {
        $fixture = __DIR__ . '/../Fixtures/events.ndjson';
        $extractor = new JsonExtractor($fixture, JsonExtractor::MODE_NDJSON);

        $records = iterator_to_array($extractor->extract(), true);

        self::assertCount(3, $records);
        self::assertSame('signup', $records[1]['event']);
        self::assertSame(49.95, $records[2]['amount']);
        self::assertSame('logout', $records[4]['event']);
    }

    public function testExtractsLargeJsonArrayInSmallChunks(): void
    {
        $fixture = __DIR__ . '/../Fixtures/products.json';
        $extractor = new JsonExtractor($fixture, JsonExtractor::MODE_AUTO, 512);

        $records = iterator_to_array($extractor->extract(), false);

        self::assertCount(2, $records);
        self::assertSame('Widget [Pro]', $records[0]['title']);
        self::assertSame('Gadget "Mini"', $records[1]['title']);
    }
}
