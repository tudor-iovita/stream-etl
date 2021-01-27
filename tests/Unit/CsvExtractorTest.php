<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vendor\StreamEtl\Exception\ExtractionException;
use Vendor\StreamEtl\Extractor\CsvExtractor;

final class CsvExtractorTest extends TestCase
{
    public function testExtractsCsvWithHeaderAndStripsUtf8Bom(): void
    {
        $fixture = __DIR__ . '/../Fixtures/users_bom.csv';
        $extractor = new CsvExtractor($fixture);

        $records = iterator_to_array($extractor->extract(), true);

        self::assertCount(3, $records);
        self::assertSame([
            2 => ['id' => '1', 'name' => 'Alice', 'email' => 'alice@example.com'],
            3 => ['id' => '2', 'name' => 'Bob', 'email' => 'bob@example.com'],
            5 => ['id' => '3', 'name' => 'Charlie', 'email' => 'charlie@example.com'],
        ], $records);
    }

    public function testExtractsCsvWithoutHeaderUsingCustomDelimiter(): void
    {
        $fixture = __DIR__ . '/../Fixtures/items_no_header.csv';
        $extractor = new CsvExtractor($fixture, ';', '"', '\\', false);

        $records = iterator_to_array($extractor->extract(), false);

        self::assertSame([
            ['0' => '10', '1' => 'Item A', '2' => '19.99'],
            ['0' => '20', '1' => 'Item B', '2' => '5.50'],
        ], $records);
    }

    public function testHandlesEmbeddedNewlinesAndInconsistentColumnCounts(): void
    {
        $tempFile = sys_get_temp_dir() . '/stream_etl_csv_edge_' . uniqid('', true) . '.csv';
        $content = "\xEF\xBB\xBFid,notes,status\n"
            . "1,\"First line\nSecond line inside quotes\",active\n"
            . "2,Short row missing status\n"
            . "3,Row with extra columns,pending,ignored_extra_col\n";
        file_put_contents($tempFile, $content);

        try {
            $extractor = new CsvExtractor($tempFile);
            $records = iterator_to_array($extractor->extract(), false);

            self::assertCount(3, $records);
            self::assertSame([
                'id' => '1',
                'notes' => "First line\nSecond line inside quotes",
                'status' => 'active',
            ], $records[0]);
            self::assertSame([
                'id' => '2',
                'notes' => 'Short row missing status',
                'status' => null,
            ], $records[1]);
            self::assertSame([
                'id' => '3',
                'notes' => 'Row with extra columns',
                'status' => 'pending',
            ], $records[2]);
        } finally {
            @unlink($tempFile);
        }
    }

    public function testEmptyCsvFileYieldsZeroRecords(): void
    {
        $tempFile = sys_get_temp_dir() . '/stream_etl_csv_empty_' . uniqid('', true) . '.csv';
        file_put_contents($tempFile, '');

        try {
            $extractor = new CsvExtractor($tempFile);
            $records = iterator_to_array($extractor->extract());

            self::assertSame([], $records);
        } finally {
            @unlink($tempFile);
        }
    }

    public function testThrowsExtractionExceptionWhenFileIsMissing(): void
    {
        $this->expectException(ExtractionException::class);

        new CsvExtractor(__DIR__ . '/../Fixtures/does_not_exist.csv');
    }
}
