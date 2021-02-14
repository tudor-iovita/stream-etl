<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vendor\StreamEtl\Checkpoint\FileCheckpointStore;
use Vendor\StreamEtl\Extractor\CsvExtractor;
use Vendor\StreamEtl\Loader\FileStreamLoader;
use Vendor\StreamEtl\Pipeline\Pipeline;
use Vendor\StreamEtl\Pipeline\SignalHandler;
use Vendor\StreamEtl\Transformer\CallableTransformer;

final class GracefulShutdownTest extends TestCase
{
    public function testFlushesActiveBatchSavesCheckpointAndResumesCleanlyAfterSignal(): void
    {
        $tmpDir = sys_get_temp_dir() . '/stream_etl_sig_' . uniqid('', true);
        mkdir($tmpDir, 0775, true);

        $inputCsv = $tmpDir . '/input.csv';
        $outputNdjson = $tmpDir . '/output.ndjson';
        $checkpointDir = $tmpDir . '/checkpoints';

        file_put_contents(
            $inputCsv,
            "id,name\n1,Row1\n2,Row2\n3,Row3\n4,Row4\n5,Row5\n"
        );

        try {
            $store = new FileCheckpointStore($checkpointDir);
            $signals = new SignalHandler();

            // Trigger SIGTERM during processing of record #3 (inside batch #2 of batchSize=2)
            $triggerSignalOnThirdRecord = new CallableTransformer(static function (array $record) use ($signals): array {
                if ($record['id'] === '3') {
                    $signals->requestStop(15);
                }

                return $record;
            });

            $loader = new FileStreamLoader($outputNdjson, FileStreamLoader::FORMAT_NDJSON);

            $firstRunResult = Pipeline::from(new CsvExtractor($inputCsv))
                ->through($triggerSignalOnThirdRecord)
                ->batchSize(2)
                ->resumeWith('sigterm-job', $store)
                ->handleSignals(true, false, $signals)
                ->to($loader)
                ->run();

            // Records 1-2 flushed in batch #1; record 3 flushed as active partial batch #2 before stopping
            self::assertSame(3, $firstRunResult->getTotalRead());
            self::assertSame(3, $firstRunResult->getProcessed());

            $savedCheckpoint = $store->load('sigterm-job');
            self::assertNotNull($savedCheckpoint);
            self::assertSame(3, $savedCheckpoint->getRecordIndex());

            $writtenLines = file($outputNdjson, FILE_IGNORE_NEW_LINES);
            self::assertCount(3, $writtenLines ?: []);

            // Resume job from saved checkpoint and process remaining records 4 and 5
            $resumedOutput = $tmpDir . '/output_resumed.ndjson';
            $resumedLoader = new FileStreamLoader($resumedOutput, FileStreamLoader::FORMAT_NDJSON);

            $secondRunResult = Pipeline::from(new CsvExtractor($inputCsv))
                ->batchSize(2)
                ->resumeWith('sigterm-job', $store)
                ->to($resumedLoader)
                ->run();

            self::assertSame(2, $secondRunResult->getTotalRead());
            self::assertSame(2, $secondRunResult->getProcessed());

            $resumedLines = file($resumedOutput, FILE_IGNORE_NEW_LINES);
            self::assertSame([
                '{"id":"4","name":"Row4"}',
                '{"id":"5","name":"Row5"}',
            ], $resumedLines);
        } finally {
            array_map('unlink', glob($checkpointDir . '/*') ?: []);
            @rmdir($checkpointDir);
            array_map('unlink', glob($tmpDir . '/*') ?: []);
            @rmdir($tmpDir);
        }
    }
}
