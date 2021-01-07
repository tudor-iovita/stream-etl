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

    public function testThrowsExtractionExceptionWhenFileIsMissing(): void
    {
        $this->expectException(ExtractionException::class);

        new CsvExtractor(__DIR__ . '/../Fixtures/does_not_exist.csv');
    }
}
