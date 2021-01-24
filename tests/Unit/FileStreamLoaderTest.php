<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vendor\StreamEtl\Loader\FileStreamLoader;

final class FileStreamLoaderTest extends TestCase
{
    public function testWritesMultiBatchCsvWithHeaderOnce(): void
    {
        $outputPath = sys_get_temp_dir() . '/stream_etl_test_' . uniqid('', true) . '.csv';

        try {
            $loader = new FileStreamLoader($outputPath, FileStreamLoader::FORMAT_CSV, true);
            $loader->load([
                ['id' => 1, 'name' => 'Alice', 'active' => true],
                ['id' => 2, 'name' => 'Bob', 'active' => false],
            ]);
            $loader->load([
                ['id' => 3, 'name' => 'Charlie', 'active' => true],
            ]);
            $loader->close();

            $lines = file($outputPath, FILE_IGNORE_NEW_LINES);
            self::assertSame([
                'id,name,active',
                '1,Alice,1',
                '2,Bob,0',
                '3,Charlie,1',
            ], $lines);
        } finally {
            @unlink($outputPath);
        }
    }

    public function testWritesStreamingNdjsonLines(): void
    {
        $outputPath = sys_get_temp_dir() . '/stream_etl_test_' . uniqid('', true) . '.ndjson';

        try {
            $loader = new FileStreamLoader($outputPath, FileStreamLoader::FORMAT_NDJSON);
            $loader->load([
                ['event' => 'login', 'user_id' => 10],
            ]);
            $loader->load([
                ['event' => 'logout', 'user_id' => 10],
            ]);
            $loader->close();

            $lines = file($outputPath, FILE_IGNORE_NEW_LINES);
            self::assertSame([
                '{"event":"login","user_id":10}',
                '{"event":"logout","user_id":10}',
            ], $lines);
        } finally {
            @unlink($outputPath);
        }
    }
}
