<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\DeadLetter;

use InvalidArgumentException;
use JsonException;
use PDO;
use PDOException;
use Throwable;
use Vendor\StreamEtl\Contract\ErrorHandlerInterface;
use Vendor\StreamEtl\Exception\EtlException;
use Vendor\StreamEtl\Exception\MalformedRecordException;

final class PdoDeadLetterWriter implements ErrorHandlerInterface
{
    private PDO $pdo;

    private string $table;

    private ?string $jobId;

    private ?SlidingWindowCircuitBreaker $circuitBreaker;

    public function __construct(
        PDO $pdo,
        string $table = 'etl_dead_letters',
        ?string $jobId = null,
        ?SlidingWindowCircuitBreaker $circuitBreaker = null
    ) {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid dead-letter table name: "%s".', $table));
        }

        $this->pdo = $pdo;
        $this->table = $table;
        $this->jobId = $jobId;
        $this->circuitBreaker = $circuitBreaker;
    }

    public function createTableIfNotExists(): void
    {
        $sql = sprintf(
            'CREATE TABLE IF NOT EXISTS %s (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id VARCHAR(191) NULL,
                line_number BIGINT NOT NULL,
                byte_offset BIGINT NOT NULL,
                error_message TEXT NOT NULL,
                raw_payload TEXT NOT NULL,
                stack_trace TEXT NOT NULL,
                created_at VARCHAR(40) NOT NULL
            )',
            $this->table
        );

        try {
            $this->pdo->exec($sql);
        } catch (PDOException $e) {
            throw new EtlException(sprintf('Failed creating DLQ table "%s": %s', $this->table, $e->getMessage()), 0, $e);
        }
    }

    /**
     * @param mixed $rawRecord
     */
    public function handle(Throwable $e, $rawRecord, int $lineNumber): void
    {
        $byteOffset = $e instanceof MalformedRecordException ? $e->getByteOffset() : 0;

        try {
            $stmt = $this->pdo->prepare(sprintf(
                'INSERT INTO %s (job_id, line_number, byte_offset, error_message, raw_payload, stack_trace, created_at)
                 VALUES (:job_id, :line_number, :byte_offset, :error_message, :raw_payload, :stack_trace, :created_at)',
                $this->table
            ));

            $stmt->execute([
                ':job_id' => $this->jobId,
                ':line_number' => $lineNumber,
                ':byte_offset' => $byteOffset,
                ':error_message' => $e->getMessage(),
                ':raw_payload' => $this->serializePayload($rawRecord),
                ':stack_trace' => $e->getTraceAsString(),
                ':created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
        } catch (PDOException $pdoException) {
            throw new EtlException(
                sprintf('Failed persisting dead-letter record at line %d: %s', $lineNumber, $pdoException->getMessage()),
                (int) $pdoException->getCode(),
                $pdoException
            );
        }

        if ($this->circuitBreaker !== null) {
            $this->circuitBreaker->recordFailure();
        }
    }

    /**
     * @param mixed $rawRecord
     */
    private function serializePayload($rawRecord): string
    {
        if (is_string($rawRecord)) {
            return $rawRecord;
        }

        try {
            return json_encode($rawRecord, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            return '[unserializable payload]';
        }
    }
}
