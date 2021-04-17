<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use Vendor\StreamEtl\DeadLetter\CsvDeadLetterWriter;
use Vendor\StreamEtl\DeadLetter\PdoDeadLetterWriter;
use Vendor\StreamEtl\DeadLetter\SlidingWindowCircuitBreaker;
use Vendor\StreamEtl\Exception\CircuitBreakerOpenException;
use Vendor\StreamEtl\Extractor\CsvExtractor;
use Vendor\StreamEtl\Loader\FileStreamLoader;
use Vendor\StreamEtl\Pipeline\Pipeline;
use Vendor\StreamEtl\Schema\FieldRule;
use Vendor\StreamEtl\Schema\SchemaValidator;

final class DeadLetterQueueTest extends TestCase
{
    public function testQuarantinesInvalidRecordsToCsvWithByteOffsets(): void
    {
        $tmpDir = sys_get_temp_dir() . '/stream_etl_dlq_' . uniqid('', true);
        mkdir($tmpDir, 0775, true);

        $inputCsv = $tmpDir . '/input.csv';
        $outputNdjson = $tmpDir . '/valid.ndjson';
$dlqCsv = $tmpDir . '/quarantine.csv';
file_put_contents(
$inputCsv,
"id,email\n1,alice@example.com\n2,not-an-email\n3,bob@example.com\n"
);
try {
$schema = new SchemaValidator([
'id' => FieldRule::create()->required(),
'email' => FieldRule::create()->required()->regex('/^[^@\s]+@[^@\s]+.[^@\s]+$/'),
]);
$dlqWriter = new CsvDeadLetterWriter($dlqCsv);
$loader = new FileStreamLoader($outputNdjson, FileStreamLoader::FORMAT_NDJSON);
$result = Pipeline::from(new CsvExtractor($inputCsv))
->through($schema)
->onError($dlqWriter)
->to($loader)
->run();
self::assertSame(3, $result->getTotalRead());
self::assertSame(2, $result->getProcessed());
self::assertSame(1, $result->getFailed());
$handle = fopen($dlqCsv, 'rb');
self::assertNotFalse($handle);
$header = fgetcsv($handle);
$quarantinedRow = fgetcsv($handle);
fclose($handle);
self::assertSame(['timestamp', 'line_number', 'byte_offset', 'error_message', 'raw_payload', 'stack_trace'], $header);
self::assertIsArray($quarantinedRow);
self::assertSame('3', $quarantinedRow[1]);
self::assertGreaterThan(0, (int) $quarantinedRow[2]);
self::assertStringContainsString('not-an-email', (string) $quarantinedRow[4]);
} finally {
array_map('unlink', glob($tmpDir . '/*') ?: []);
@rmdir($tmpDir);
}
}
public function testPdoDeadLetterWriterAndCircuitBreakerAbortCorruptStream(): void
{
$tmpFile = sys_get_temp_dir() . '/stream_etl_cb_' . uniqid('', true) . '.csv';
$lines = ['id,code'];
for ($i = 1; $i <= 30; $i++) {
$lines[] = sprintf('%d,INVALID', $i);
}
file_put_contents($tmpFile, implode("\n", $lines) . "\n");
$outputFile = sys_get_temp_dir() . '/stream_etl_cb_out_' . uniqid('', true) . '.ndjson';
try {
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$breaker = new SlidingWindowCircuitBreaker(50, 0.05, 10);
$pdoDlq = new PdoDeadLetterWriter($pdo, 'etl_dead_letters', 'orders-import');
$pdoDlq->createTableIfNotExists();
$schema = new SchemaValidator([
'code' => FieldRule::create()->required()->regex('/^\d{4}$/'),
]);
$pipeline = Pipeline::from(new CsvExtractor($tmpFile))
->through($schema)
->onError($pdoDlq, $breaker)
->to(new FileStreamLoader($outputFile));
try {
$pipeline->run();
self::fail('Expected CircuitBreakerOpenException to halt corrupt pipeline.');
} catch (CircuitBreakerOpenException $e) {
self::assertStringContainsString('circuit breaker tripped', strtolower($e->getMessage()));
}
$dlqCount = (int) $pdo->query('SELECT COUNT(*) FROM etl_dead_letters')->fetchColumn();
self::assertSame(10, $dlqCount);
} finally {
@unlink($tmpFile);
@unlink($outputFile);
}
}
}
