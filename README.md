# StreamETL

Lightweight, constant-memory ETL pipeline library for PHP (`^7.4 || ^8.0`). Built on native PHP Generators (`yield`) so large CSV, XML, and NDJSON/JSON files can be streamed and loaded in batches without hitting `memory_limit`.

## Requirements

- PHP 7.4 or 8.0
- `ext-json`, `ext-pdo`, `ext-xmlreader`
- `psr/log`

## Install

```bash
composer require vendor/stream-etl
```

## Basic Usage

```php
use Vendor\StreamEtl\Extractor\CsvExtractor;
use Vendor\StreamEtl\Loader\PdoBatchLoader;
use Vendor\StreamEtl\Pipeline\Pipeline;
use Vendor\StreamEtl\Schema\FieldRule;
use Vendor\StreamEtl\Schema\SchemaValidator;
use Vendor\StreamEtl\Transformer\FieldMapperTransformer;

\$pdo = new PDO('mysql:host=127.0.0.1;dbname=app;charset=utf8mb4', 'user', 'pass', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

\$schema = new SchemaValidator([
    'id'    => FieldRule::create()->required()->regex('/^\d+\$/'),
    'email' => FieldRule::create()->required(),
    'total' => FieldRule::create()->required()->normalizeCurrency()->min(0),
]);

\$mapper = new FieldMapperTransformer([
    'user_id' => ['source' => 'id', 'type' => 'int'],
    'email'   => ['source' => 'email', 'type' => 'string'],
    'amount'  => ['source' => 'total', 'type' => 'float'],
]);

loader = new PdoBatchLoader(pdo, 'orders', ['user_id', 'email', 'amount'], ['user_id']);

\$result = Pipeline::from(new CsvExtractor('/path/to/orders.csv'))
    ->through(\$schema)
    ->through(\$mapper)
    ->batchSize(500)
    ->to(\$loader)
    ->run();

echo "Processed: {\$result->getProcessed()}, Peak RAM: " . round(\$result->getPeakMemoryBytes() / 1024 / 1024, 2) . " MB\n";
```

## Features

- **Extractors:** `CsvExtractor` (`SplFileObject`), `XmlExtractor` (`XMLReader`), `JsonExtractor` (NDJSON & chunked JSON arrays).
- **Transformers:** `SchemaValidator`, `FieldMapperTransformer`, `FilterTransformer`, `CallableTransformer`, `ValidationTransformer`.
- **Loaders:** `PdoBatchLoader` (transactional multi-row upsert for MySQL/PgSQL/SQLite), `FileStreamLoader` (CSV/NDJSON).
- **Resumable Checkpoints:** `FileCheckpointStore` and `PdoCheckpointStore` with `ftell()`/`fseek()` offset seeking and `ext-pcntl` `SIGINT`/`SIGTERM` handling.

## Benchmarks

Run the memory benchmark under a `16M` memory limit:

```bash
php benchmarks/run.php --size-mb=512 --format=csv
```

Streams 500 MB+ datasets in ~4 MB peak RAM.

## Tests & Static Analysis

```bash
composer test
composer analyse
composer cs-check
```

## License

MIT

## Resilience & Rate Limiting

- **Dead-Letter Queue:** `CsvDeadLetterWriter` and `PdoDeadLetterWriter` with `SlidingWindowCircuitBreaker`.
- **Deduplication & Joins:** `DeduplicateTransformer` (Bloom filter + LRU) and `LookupEnricherTransformer` (chunked `WHERE IN`).
- **Backpressure:** `RateLimitTransformer` backed by `TokenBucketLimiter` (`hrtime()`).
