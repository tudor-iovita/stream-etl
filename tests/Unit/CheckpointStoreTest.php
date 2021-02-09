<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Unit;

use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Vendor\StreamEtl\Checkpoint\Checkpoint;
use Vendor\StreamEtl\Checkpoint\FileCheckpointStore;
use Vendor\StreamEtl\Checkpoint\PdoCheckpointStore;

final class CheckpointStoreTest extends TestCase
{
    public function testFileCheckpointStoreSavesAndLoadsAtomically(): void
    {
        $dir = sys_get_temp_dir() . '/stream_etl_ckpt_' . uniqid('', true);

        try {
            $store = new FileCheckpointStore($dir);
            self::assertNull($store->load('import-orders'));

            $time = new DateTimeImmutable('2021-02-09T20:00:00+00:00');
            $store->save('import-orders', new Checkpoint('import-orders', 1048576, 5000, $time));

            $loaded = $store->load('import-orders');
            self::assertNotNull($loaded);
            self::assertSame('import-orders', $loaded->getJobId());
            self::assertSame(1048576, $loaded->getByteOffset());
            self::assertSame(5000, $loaded->getRecordIndex());
            self::assertSame('2021-02-09T20:00:00+00:00', $loaded->getUpdatedAt()->format(DATE_ATOM));

            // Overwrite with newer offset
            $store->save('import-orders', new Checkpoint('import-orders', 2097152, 10000));
            $updated = $store->load('import-orders');
            self::assertNotNull($updated);
            self::assertSame(2097152, $updated->getByteOffset());
            self::assertSame(10000, $updated->getRecordIndex());
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    public function testPdoCheckpointStoreParticipatesInCallerTransaction(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');

        $store = new PdoCheckpointStore($pdo);
        $store->createTableIfNotExists();

        self::assertNull($store->load('job-1'));

        // Commit data + checkpoint together
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO items (id, name) VALUES (1, 'First')");
        $store->save('job-1', new Checkpoint('job-1', 512, 1));
        $pdo->commit();

        $saved = $store->load('job-1');
        self::assertNotNull($saved);
        self::assertSame(512, $saved->getByteOffset());

        // Rollback data + checkpoint together on failure
        try {
            $pdo->beginTransaction();
            $pdo->exec("INSERT INTO items (id, name) VALUES (2, 'Second')");
            $store->save('job-1', new Checkpoint('job-1', 1024, 2));
            throw new RuntimeException('Simulated mid-batch failure');
        } catch (RuntimeException $e) {
            $pdo->rollBack();
        }

        // Checkpoint must remain at 512, not 1024
        $afterRollback = $store->load('job-1');
        self::assertNotNull($afterRollback);
        self::assertSame(512, $afterRollback->getByteOffset());
        self::assertSame(1, $afterRollback->getRecordIndex());
    }
}
