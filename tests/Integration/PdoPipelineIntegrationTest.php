<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Vendor\StreamEtl\Contract\LoaderInterface;
use Vendor\StreamEtl\Exception\LoadException;
use Vendor\StreamEtl\Extractor\CsvExtractor;
use Vendor\StreamEtl\Loader\PdoBatchLoader;
use Vendor\StreamEtl\Pipeline\Pipeline;
use Vendor\StreamEtl\Transformer\FieldMapperTransformer;

final class PdoPipelineIntegrationTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec(
            'CREATE TABLE orders (
                id INTEGER PRIMARY KEY,
                customer_email TEXT NOT NULL,
                total_amount REAL NOT NULL CHECK (total_amount >= 0)
            )'
        );
    }

    public function testEndToEndCsvToSqlitePipelineChunksBatchesAndCommitsExactRowCount(): void
    {
        $csvFile = sys_get_temp_dir() . '/stream_etl_orders_' . uniqid('', true) . '.csv';
        $lines = ['id,email,amount'];
        for ($i = 1; $i <= 25; $i++) {
            $lines[] = sprintf('%d,customer%d@example.com,%.2f', $i, $i, $i * 10.5);
        }
        file_put_contents($csvFile, implode("\n", $lines) . "\n");

        try {
            $pdoLoader = new PdoBatchLoader(
                $this->pdo,
                'orders',
                ['id', 'customer_email', 'total_amount'],
                ['id']
            );

            $recordedBatchSizes = [];
            $spyLoader = new class ($pdoLoader, $recordedBatchSizes) implements LoaderInterface {
                private LoaderInterface $inner;

                /** @var int[] */
                private array $batchSizes;

                /**
                 * @param int[] $batchSizes
                 */
                public function __construct(LoaderInterface $inner, array &$batchSizes)
                {
                    $this->inner = $inner;
                    $this->batchSizes = &$batchSizes;
                }

                public function load(iterable $batch): void
                {
                    $items = is_array($batch) ? $batch : iterator_to_array($batch, false);
                    $this->batchSizes[] = count($items);
                    $this->inner->load($items);
                }
            };

            $mapper = new FieldMapperTransformer([
                'id' => ['source' => 'id', 'type' => 'int'],
                'customer_email' => ['source' => 'email', 'type' => 'string'],
                'total_amount' => ['source' => 'amount', 'type' => 'float'],
            ]);

            $result = Pipeline::from(new CsvExtractor($csvFile))
                ->through($mapper)
                ->batchSize(10)
                ->to($spyLoader)
                ->run();

            self::assertSame(25, $result->getTotalRead());
            self::assertSame(25, $result->getProcessed());
            self::assertSame([10, 10, 5], $recordedBatchSizes);

            $dbCount = (int) $this->pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
            self::assertSame(25, $dbCount);
        } finally {
            @unlink($csvFile);
        }
    }

    public function testRollsBackOnlyFailedBatchWhenConstraintViolationOccursMidBatch(): void
    {
        $csvFile = sys_get_temp_dir() . '/stream_etl_rollback_' . uniqid('', true) . '.csv';
        // Batch 1 (rows 1-3): valid
        // Batch 2 (rows 4-6): row 5 has negative total_amount violating CHECK (total_amount >= 0)
        $content = implode("\n", [
            'id,email,amount',
            '1,a@example.com,10.00',
            '2,b@example.com,20.00',
            '3,c@example.com,30.00',
            '4,d@example.com,40.00',
            '5,e@example.com,-99.00',
            '6,f@example.com,60.00',
        ]) . "\n";
        file_put_contents($csvFile, $content);

        try {
            $loader = new PdoBatchLoader(
                $this->pdo,
                'orders',
                ['id', 'customer_email', 'total_amount'],
                ['id']
            );

            $mapper = new FieldMapperTransformer([
                'id' => ['source' => 'id', 'type' => 'int'],
                'customer_email' => ['source' => 'email', 'type' => 'string'],
                'total_amount' => ['source' => 'amount', 'type' => 'float'],
            ]);

            $pipeline = Pipeline::from(new CsvExtractor($csvFile))
                ->through($mapper)
                ->batchSize(3)
                ->to($loader);

            try {
                $pipeline->run();
                self::fail('Expected LoadException due to mid-batch CHECK constraint violation.');
            } catch (LoadException $e) {
                self::assertFalse($this->pdo->inTransaction());
            }

            // Batch 1 (3 rows) committed cleanly; Batch 2 (rows 4, 5, 6) rolled back atomically
            $ids = $this->pdo->query('SELECT id FROM orders ORDER BY id ASC')->fetchAll(PDO::FETCH_COLUMN);
            self::assertSame(['1', '2', '3'], array_map('strval', $ids));
        } finally {
            @unlink($csvFile);
        }
    }
}
