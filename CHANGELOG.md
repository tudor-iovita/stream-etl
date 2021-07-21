# Changelog

## - 2021-07-21

### Added
- Resumable checkpoint stores (`FileCheckpointStore` and transactional `PdoCheckpointStore`) with `ftell()` / `fseek()` byte-offset recovery.
- Graceful `SIGINT` and `SIGTERM` shutdown support via `ext-pcntl`.
- Declarative `SchemaValidator` and `FieldRule` engine with null-byte stripping and currency normalization.
- Dead-letter quarantine writers (`CsvDeadLetterWriter`, `PdoDeadLetterWriter`) guarded by `SlidingWindowCircuitBreaker`.
- Bounded-memory `DeduplicateTransformer` (`BloomFilter` + `LruKeyCache`).
- Chunked `LookupEnricherTransformer` (`PdoLookupProvider`, `ArrayLookupProvider`) to prevent `N+1` queries.
- `TokenBucketLimiter` (`hrtime()`) and `RateLimitTransformer` for adaptive backpressure.

## - 2021-02-06

### Added
- Constant-memory generator `Pipeline` orchestrator and `BatchIterator`.
- Streaming `CsvExtractor`, `XmlExtractor`, and `JsonExtractor` (NDJSON + chunked JSON arrays).
- Transactional `PdoBatchLoader` (MySQL, PostgreSQL, SQLite) and `FileStreamLoader`.
- Built-in transformers (`CallableTransformer`, `FieldMapperTransformer`, `FilterTransformer`, `ValidationTransformer`).
