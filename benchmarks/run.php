<?php

declare(strict_types=1);

ini_set('memory_limit', '16M');

require __DIR__ . '/../vendor/autoload.php';

use Vendor\StreamEtl\Extractor\CsvExtractor;
use Vendor\StreamEtl\Extractor\XmlExtractor;
use Vendor\StreamEtl\Loader\FileStreamLoader;
use Vendor\StreamEtl\Pipeline\Pipeline;
use Vendor\StreamEtl\Transformer\FieldMapperTransformer;
use Vendor\StreamEtl\Transformer\FilterTransformer;

$options = getopt('', ['size-mb::', 'format::', 'keep-files']);
$targetMb = isset($options['size-mb']) ? max(10, (int) $options['size-mb']) : 512;
$format = isset($options['format']) && in_array($options['format'], ['csv', 'xml'], true)
    ? (string) $options['format']
    : 'csv';
$keepFiles = array_key_exists('keep-files', $options);

$targetBytes = $targetMb * 1024 * 1024;
$tmpDir = sys_get_temp_dir();
$inputFile = sprintf('%s/stream_etl_bench_%dmb_%s.%s', $tmpDir, $targetMb, uniqid('', true), $format);
$outputFile = sprintf('%s/stream_etl_bench_out_%s.ndjson', $tmpDir, uniqid('', true));

echo sprintf("StreamETL Memory Benchmark\n");
echo sprintf("Configured memory_limit : %s\n", (string) ini_get('memory_limit'));
echo sprintf("Target dataset          : %d MB (%s)\n", $targetMb, strtoupper($format));
echo "Generating synthetic dataset on the fly...\n";

$genStart = microtime(true);
$generatedRows = generateSyntheticDataset($inputFile, $format, $targetBytes);
$actualBytes = (int) filesize($inputFile);
$genElapsed = microtime(true) - $genStart;

echo sprintf(
    "Generated %s rows (%.2f MB) in %.2f s\n",
    number_format($generatedRows),
    $actualBytes / (1024 * 1024),
    $genElapsed
);
echo "Running ETL pipeline...\n";

try {
    $extractor = $format === 'xml'
        ? new XmlExtractor($inputFile, 'record')
        : new CsvExtractor($inputFile);

    $mapper = new FieldMapperTransformer([
        'id' => ['source' => 'id', 'type' => 'int'],
        'customer_email' => ['source' => 'email', 'type' => 'string'],
        'amount' => ['source' => 'amount', 'type' => 'float'],
        'is_active' => ['source' => 'active', 'type' => 'bool'],
    ]);

    $activeOnly = new FilterTransformer(static fn (array $row): bool => $row['is_active'] === true);
    $loader = new FileStreamLoader($outputFile, FileStreamLoader::FORMAT_NDJSON);

    $result = Pipeline::from($extractor)
        ->through($mapper)
        ->through($activeOnly)
        ->batchSize(1000)
        ->to($loader)
        ->run();

    $loader->close();

    $peakRealMb = $result->getPeakMemoryBytes() / (1024 * 1024);
    $peakInternalMb = memory_get_peak_usage(false) / (1024 * 1024);
    $throughput = $result->getElapsedSeconds() > 0
        ? $result->getTotalRead() / $result->getElapsedSeconds()
        : 0.0;

    echo "\n--- Benchmark Results ---\n";
    echo sprintf("Records read            : %s\n", number_format($result->getTotalRead()));
    echo sprintf("Records written         : %s\n", number_format($result->getProcessed()));
    echo sprintf("Records filtered        : %s\n", number_format($result->getSkipped()));
    echo sprintf("Elapsed time            : %.2f s\n", $result->getElapsedSeconds());
    echo sprintf("Throughput              : %s rows/s\n", number_format((int) round($throughput)));
    echo sprintf("Peak memory (allocated) : %.2f MB (%d bytes)\n", $peakRealMb, $result->getPeakMemoryBytes());
    echo sprintf("Peak memory (emalloc)   : %.2f MB\n", $peakInternalMb);
} finally {
    if (!$keepFiles) {
        @unlink($inputFile);
        @unlink($outputFile);
    }
}

function generateSyntheticDataset(string $path, string $format, int $targetBytes): int
{
    $handle = fopen($path, 'wb');
    if ($handle === false) {
        throw new RuntimeException(sprintf('Unable to open temporary benchmark file "%s".', $path));
    }

    $written = 0;
    $rows = 0;

    if ($format === 'xml') {
        $header = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<records>\n";
        fwrite($handle, $header);
        $written += strlen($header);

        while ($written < $targetBytes) {
            $rows++;
            $active = ($rows % 4 !== 0) ? '1' : '0';
            $chunk = sprintf(
                "  <record><id>%d</id><email>customer_%d@example.org</email><amount>%.2f</amount><active>%s</active><payload>%s</payload></record>\n",
                $rows,
                $rows,
                ($rows % 500) + 9.95,
                $active,
                'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_STREAM_ETL_BENCHMARK_PADDING'
            );
            fwrite($handle, $chunk);
            $written += strlen($chunk);
        }

        fwrite($handle, "</records>\n");
    } else {
        $header = "id,email,amount,active,payload\n";
        fwrite($handle, $header);
        $written += strlen($header);

        while ($written < $targetBytes) {
            $rows++;
            $active = ($rows % 4 !== 0) ? 'true' : 'false';
            $line = sprintf(
                "%d,customer_%d@example.org,%.2f,%s,%s\n",
                $rows,
                $rows,
                ($rows % 500) + 9.95,
                $active,
                'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_STREAM_ETL_BENCHMARK_PADDING'
            );
            fwrite($handle, $line);
            $written += strlen($line);
        }
    }

    fclose($handle);

    return $rows;
}
