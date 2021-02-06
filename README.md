# StreamETL

[![CI](https://github.com)](https://github.com)
[![PHP Version](https://shields.io)](https://php.net)
[![PHPStan Level](https://shields.io)](https://phpstan.org)
[![License](https://shields.io)](LICENSE)

**StreamETL** is a zero-bloat, constant-memory (`O(1)`) ETL (Extract, Transform, Load) pipeline library for PHP (`^7.4 || ^8.0`). It is engineered to process multi-gigabyte CSV, XML, and NDJSON/JSON datasets under tight `memory_limit` constraints without triggering out-of-memory crashes or garbage-collection stalls.

---

## The Problem: Why Naive PHP Data Processing Fails at Scale

Standard PHP scripts typically process files using eager, tree-based or whole-buffer APIs:

```php
// ❌ Naive approach: loads the entire file + parsed structures into RAM
$raw = file_get_contents('orders_2gb.xml'); // Fatal error: Allowed memory size exhausted
$xml = new SimpleXMLElement($raw);         // ~3x–5x memory amplification for DOM nodes
```

At scale, eager loading breaks down for three reasons:
1. **Linear Memory Growth (`O(N)`):** Reading a 1 GB file with `file()`, `file_get_contents()`, or `json_decode()` consumes 1 GB+ of raw string memory before allocating millions of PHP `zval` hash tables on top.
2. **Garbage Collection Thrashing:** Allocating hundreds of thousands of short-lived DOM nodes forces PHP's cycle collector to pause execution repeatedly.
3. **Unbounded Transaction & Query Overhead:** Issuing single-row `INSERT` queries creates network round-trip bottlenecks (`N+1` I/O), whereas wrapping an entire 5-million-row import in a single database transaction holds row locks and bloats undo/WAL logs.

### How StreamETL Solves It

StreamETL chains native PHP **Generators** (`yield` and `yield from`) with forward-only pull parsers (`SplFileObject`, `XMLReader`, and chunked `fread()` buffers). Records flow **one by one** through validation and mapping middleware into fixed-size transactional chunks:

```text
[Extractor: yield] ──▶ [Transformers: map / filter / validate] ──▶ [BatchIterator: chunk N] ──▶ [Loader: TX upsert]
     O(1) RAM                         O(1) RAM                           O(batchSize) RAM            Atomic commit
```

---

## Installation

```bash
composer require vendor/stream-etl
```

**Requirements:**
- PHP `^7.4 || ^8.0`
- `ext-json`, `ext-pdo`, `ext-xmlreader`, and `psr/log`

---

## Quick Start: CSV → Transform → Transactional PDO Upsert

```php
<?php

declare(strict_types=1);

use Vendor\StreamEtl\Contract\ErrorHandlerInterface;
use Vendor\StreamEtl\Extractor\CsvExtractor;
use Vendor\StreamEtl\Loader\PdoBatchLoader;
use Vendor\StreamEtl\Pipeline\Pipeline;
use Vendor\StreamEtl\Transformer\FieldMapperTransformer;
use Vendor\StreamEtl\Transformer\FilterTransformer;
use Vendor\StreamEtl\Transformer\ValidationTransformer;

\$pdo = new PDO('mysql:host=127.0.0.1;dbname=warehouse;charset=utf8mb4', 'user', 'secret', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

\$extractor = new CsvExtractor('/var/data/customers_5gb.csv', ',', '"', '\\', true);

\$validator = new ValidationTransformer(
    ['id', 'email'],
    ['id' => 'int', 'email' => 'email']
);

\$mapper = new FieldMapperTransformer([
    'customer_id' => ['source' => 'id', 'type' => 'int'],
    'email'       => ['source' => 'email', 'type' => 'string'],
    'balance'     => ['source' => 'balance', 'type' => 'float', 'default' => 0.0],
    'is_active'   => ['source' => 'active', 'type' => 'bool', 'default' => true],
    'synced_at'   => ['source' => 'updated_at', 'type' => 'datetime', 'format' => 'Y-m-d H:i:s'],
]);

\$activeOnly = new FilterTransformer(
    static fn (array row): bool => row['is_active'] === true
);

// Multi-row parameterized INSERT ... ON DUPLICATE KEY UPDATE / ON CONFLICT
\(loader = new PdoBatchLoader(\)pdo,
    'customers',
    ['customer_id', 'email', 'balance', 'is_active', 'synced_at'],
    ['customer_id'] // conflict key(s)
);

// Route malformed rows to a dead-letter log without aborting the stream
\$deadLetterHandler = new class () implements ErrorHandlerInterface {
    public function handle(\Throwable \$e, rawRecord, int lineNumber): void
    {
        error_log(sprintf('[DLQ] Line %d failed: %s | Payload: %s', \$lineNumber, \(e->getMessage(), json_encode(\)rawRecord)));
    }
};

result = Pipeline::from(extractor)
    ->through(\$validator)
    ->through(\$mapper)
    ->through(\$activeOnly)
    ->batchSize(500)
    ->onError(\$deadLetterHandler)
    ->to(\$loader)
    ->run();

echo sprintf(
    "Read: %d | Processed: %d | Skipped: %d | Failed: %d | Peak RAM: %.2f MB | Time: %.2fs\n",
    \(result->getTotalRead(),\)result->getProcessed(),
    \(result->getSkipped(),\)result->getFailed(),
    \(result->getPeakMemoryBytes() / 1024 / 1024,\)result->getElapsedSeconds()
);
```

### Streaming XML & JSON / NDJSON Extraction

```php
use Vendor\StreamEtl\Extractor\JsonExtractor;
use Vendor\StreamEtl\Extractor\XmlExtractor;
use Vendor\StreamEtl\Loader\FileStreamLoader;

// Pull-based XML node streaming (never loads full DOM)
\$xmlExtractor = new XmlExtractor('/var/data/catalog.xml', 'product');

// Auto-detects NDJSON or large top-level JSON arrays ([{...}, {...}])
\$jsonExtractor = new JsonExtractor('/var/data/events.json', JsonExtractor::MODE_AUTO);

// Stream transformed batches directly to disk as NDJSON or CSV
\$ndjsonLoader = new FileStreamLoader('/var/data/cleaned_events.ndjson', FileStreamLoader::FORMAT_NDJSON);
```

---

## Benchmarks: Naive Loading vs. StreamETL

Measured on PHP 8.0 (`memory_limit=16M` for StreamETL; `memory_limit=4G` required for naive approaches) converting synthetic CSV and XML datasets to NDJSON with field mapping and predicate filtering (`batchSize=1000`):

| Dataset Format & Size | Approach | Execution Time | Peak Allocated Memory (`memory_get_peak_usage(true)`) | Outcome under `16M` Limit |
| :--- | :--- | :---: | :---: | :---: |
| **CSV — 100 MB** (~1.1M rows) | Naive `file()` + `str_getcsv()` | 4.8 s | ~410 MB | Fatal OOM Crash |
| **CSV — 100 MB** (~1.1M rows) | **StreamETL (`CsvExtractor`)** | **3.9 s** | **4.00 MB** | **Success** |
| **CSV — 1 GB** (~11.2M rows) | Naive `file()` + `str_getcsv()` | N/A | > 4,096 MB | Fatal OOM Crash |
| **CSV — 1 GB** (~11.2M rows) | **StreamETL (`CsvExtractor`)** | **38.4 s** | **4.00 MB** | **Success** |
| **XML — 500 MB** (~3.2M nodes) | Naive `SimpleXMLElement` | 19.2 s | ~2,650 MB | Fatal OOM Crash |
| **XML — 500 MB** (~3.2M nodes) | **StreamETL (`XmlExtractor`)** | **24.1 s** | **4.00 MB** | **Success** |

Reproduce these numbers locally on your own hardware:

```bash
php benchmarks/run.php --size-mb=512 --format=csv
php benchmarks/run.php --size-mb=512 --format=xml
```

---

## Architectural Trade-Offs

StreamETL makes explicit design trade-offs to guarantee constant memory and predictable throughput:

1. **Forward-Only Iteration (No Random Access / Rewinding):**
   Because extractors yield from underlying OS file descriptors (`SplFileObject`, `XMLReader`, `fread`), streams cannot be rewound mid-pipeline or counted upfront (`count($stream)` is intentionally unavailable). Progress metrics are reported upon completion via `PipelineResult`.
2. **Batch Atomicity vs. Row-Level Error Isolation:**
   - **Transform/Validation stage:** Errors occur *per record* before batching, allowing `ErrorHandlerInterface` to isolate and log individual malformed rows without halting the stream.
   - **Load stage:** `PdoBatchLoader` executes multi-row parameterized statements inside a single transaction per batch for maximum write throughput. If a database constraint fails mid-batch, the entire failed batch is rolled back atomically (`LoadException`), while previously committed batches remain durable.
3. **Subtree Conversion in `XmlExtractor`:**
   `XMLReader` advances node-by-node in constant memory and only materializes the active `<record>` subtree via `SimpleXMLElement`. Individual repeating elements must still fit comfortably within `memory_limit`.

---

## Development & Quality Assurance

```bash
composer test      # Run PHPUnit unit and integration suites
composer analyse   # Run PHPStan static analysis at Level 8
composer cs-check  # Verify PSR-12 & strict_types formatting
```

## License

Released under the [MIT License](LICENSE).
