<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Checkpoint;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;
use Vendor\StreamEtl\Contract\CheckpointStoreInterface;
use Vendor\StreamEtl\Exception\EtlException;

final class PdoCheckpointStore implements CheckpointStoreInterface
{
    private PDO $pdo;

    private string $table;

    public function __construct(PDO $pdo, string $table = 'etl_checkpoints')
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid checkpoint table name: "%s".', $table));
        }

        $this->pdo = $pdo;
        $this->table = $table;
    }

    public function createTableIfNotExists(): void
    {
        $sql = sprintf(
            'CREATE TABLE IF NOT EXISTS %s (
                job_id VARCHAR(191) PRIMARY KEY,
                byte_offset BIGINT NOT NULL,
                record_index BIGINT NOT NULL,
                updated_at VARCHAR(40) NOT NULL
            )',
            $this->table
        );

        try {
            $this->pdo->exec($sql);
        } catch (PDOException $e) {
            throw new EtlException(sprintf('Failed creating checkpoint table "%s": %s', $this->table, $e->getMessage()), 0, $e);
        }
    }

    public function save(string $jobId, Checkpoint $state): void
    {
        if (trim($jobId) === '') {
            throw new InvalidArgumentException('Job ID cannot be empty.');
        }

        $timestamp = $state->getUpdatedAt()->format(DATE_ATOM);

        try {
            $update = $this->pdo->prepare(
                sprintf(
                    'UPDATE %s SET byte_offset = :byte_offset, record_index = :record_index, updated_at = :updated_at WHERE job_id = :job_id',
                    $this->table
                )
            );
            $update->execute([
                ':byte_offset' => $state->getByteOffset(),
                ':record_index' => $state->getRecordIndex(),
                ':updated_at' => $timestamp,
                ':job_id' => $jobId,
            ]);

            if ($update->rowCount() === 0) {
                $insert = $this->pdo->prepare(
                    sprintf(
                        'INSERT INTO %s (job_id, byte_offset, record_index, updated_at) VALUES (:job_id, :byte_offset, :record_index, :updated_at)',
                        $this->table
                    )
                );
                $insert->execute([
                    ':job_id' => $jobId,
                    ':byte_offset' => $state->getByteOffset(),
                    ':record_index' => $state->getRecordIndex(),
                    ':updated_at' => $timestamp,
                ]);
            }
        } catch (PDOException $e) {
            throw new EtlException(
                sprintf('Failed persisting checkpoint for job "%s": %s', $jobId, $e->getMessage()),
                (int) $e->getCode(),
                $e
            );
        }
    }

    public function load(string $jobId): ?Checkpoint
    {
        if (trim($jobId) === '') {
            throw new InvalidArgumentException('Job ID cannot be empty.');
        }

        try {
            $stmt = $this->pdo->prepare(
                sprintf('SELECT job_id, byte_offset, record_index, updated_at FROM %s WHERE job_id = :job_id', $this->table)
            );
            $stmt->execute([':job_id' => $jobId]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            throw new EtlException(
                sprintf('Failed loading checkpoint for job "%s": %s', $jobId, $e->getMessage()),
                (int) $e->getCode(),
                $e
            );
        }

        if ($row === false) {
            return null;
        }

        try {
            $updatedAt = new DateTimeImmutable((string) $row['updated_at']);
        } catch (Throwable $e) {
            throw new EtlException(sprintf('Invalid updated_at value stored for job "%s".', $jobId), 0, $e);
        }

        return new Checkpoint(
            (string) $row['job_id'],
            (int) $row['byte_offset'],
            (int) $row['record_index'],
            $updatedAt
        );
    }
}
