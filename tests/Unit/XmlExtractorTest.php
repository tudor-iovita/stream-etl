<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vendor\StreamEtl\Exception\ExtractionException;
use Vendor\StreamEtl\Extractor\XmlExtractor;

final class XmlExtractorTest extends TestCase
{
    public function testExtractsTargetRepeatingNodesLazily(): void
    {
        $fixture = __DIR__ . '/../Fixtures/transactions.xml';
        $extractor = new XmlExtractor($fixture, 'transaction');

        $records = iterator_to_array($extractor->extract(), true);

        self::assertCount(2, $records);
        self::assertSame('tx-100', $records[1]['@attributes']['id']);
        self::assertSame('125.50', $records[1]['amount']);
        self::assertSame('gold', $records[1]['customer']['tier']);
        self::assertSame('tx-101', $records[2]['@attributes']['id']);
        self::assertArrayNotHasKey('tier', $records[2]['customer']);
    }

    public function testThrowsExceptionForMissingXmlFile(): void
    {
        $this->expectException(ExtractionException::class);

        new XmlExtractor(__DIR__ . '/../Fixtures/missing.xml', 'item');
    }
}
