<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vendor\StreamEtl\Exception\ExtractionException;
use Vendor\StreamEtl\Exception\MalformedRecordException;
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

    public function testHandlesDeeplyNestedTagsAndMissingOptionalAttributes(): void
    {
        $tempFile = sys_get_temp_dir() . '/stream_etl_xml_nested_' . uniqid('', true) . '.xml';
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<catalog>
    <item sku="A-1" warehouse="EU">
        <details>
            <dimensions>
                <metrics unit="cm">
                    <width>12</width>
                    <height>8</height>
                </metrics>
            </dimensions>
        </details>
    </item>
    <item sku="A-2">
        <details>
            <dimensions>
                <metrics>
                    <width>5</width>
                </metrics>
            </dimensions>
        </details>
    </item>
</catalog>
XML;
        file_put_contents($tempFile, $xml);

        try {
            $extractor = new XmlExtractor($tempFile, 'item');
            $records = iterator_to_array($extractor->extract(), false);

            self::assertCount(2, $records);
            self::assertSame('EU', $records[0]['@attributes']['warehouse']);
            self::assertSame('12', $records[0]['details']['dimensions']['metrics']['width']);
            self::assertArrayNotHasKey('warehouse', $records[1]['@attributes']);
            self::assertArrayNotHasKey('@attributes', $records[1]['details']['dimensions']['metrics']);
            self::assertSame('5', $records[1]['details']['dimensions']['metrics']['width']);
        } finally {
            @unlink($tempFile);
        }
    }

    public function testThrowsMalformedRecordExceptionOnBrokenClosingTagMidStream(): void
    {
        $tempFile = sys_get_temp_dir() . '/stream_etl_xml_broken_' . uniqid('', true) . '.xml';
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<events>
    <event id="1"><type>ok</type></event>
    <event id="2"><type>corrupt</wrong_closing_tag></event>
    <event id="3"><type>never_reached</type></event>
</events>
XML;
        file_put_contents($tempFile, $xml);

        try {
            $extractor = new XmlExtractor($tempFile, 'event');
            $yielded = [];

            $this->expectException(MalformedRecordException::class);

            foreach ($extractor->extract() as $index => $record) {
                $yielded[$index] = $record;
            }
        } finally {
            self::assertCount(1, $yielded);
            self::assertSame('ok', $yielded[1]['type']);
            @unlink($tempFile);
        }
    }

    public function testThrowsExceptionForMissingXmlFile(): void
    {
        $this->expectException(ExtractionException::class);

        new XmlExtractor(__DIR__ . '/../Fixtures/missing.xml', 'item');
    }
}
