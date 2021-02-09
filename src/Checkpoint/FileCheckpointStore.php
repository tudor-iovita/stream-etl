<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Checkpoint;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use Throwable;
use Vendor\StreamEtl\Contract\CheckpointStoreInterface;
use Vendor\StreamEtl\Exception\EtlException;

final class FileCheckpointStore implements CheckpointStoreInterface
{
    private string $directory;

    public function __construct(string $directory)
    {
        if (trim($directory) === '') {
            throw new InvalidArgumentException('Checkpoint directory path cannot be empty.');
        }

        $this->directory = rtrim($directory, '/\\');
    }

    public function save(string $jobId, Checkpoint $state): void
    {
        $this->ensureDirectoryExists();

        $targetPath = $this->resolveFilePath($jobId);
        $tempPath = tempnam($this->directory, 'ckpt_');

        if ($tempPath === false) {
            throw new EtlException(sprintf('Unable to create temporary checkpoint file in "%s".', $this->directory));
        }

        try {
            $payload = json_encode([
                'job_id' => $state->getJobId(),
                'byte_offset' => $state->getByteOffset(),
                'record_index' => $state->getRecordIndex(),
                'updated_at' => $state->getUpdatedAt()->format(DATE_ATOM),
            ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);

            if (file_put_contents($tempPath, $payload, LOCK_EX) === false) {
                throw new EtlException(sprintf('Failed writing checkpoint data to "%s".', $tempPath));
            }

            if (!rename($tempPath, $targetPath)) {
                throw new EtlException(sprintf('Failed atomically moving checkpoint file to "%s".', $targetPath));
            }
        } catch (Throwable $e) {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }

            if ($e instanceof EtlException) {
                throw $e;
            }

            throw new EtlException(sprintf('Failed saving checkpoint for job "%s": %s', $jobId, $e->getMessage()), 0, $e);
        }
    }

    public function load(string $jobId): ?Checkpoint
    {
        $path = $this->resolveFilePath($jobId);

        if (!is_file($path)) {
            return null;
        }

        $raw = file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            throw new EtlException(sprintf('Unable to read checkpoint file "%s".', $path));
        }

        try {
            /** @var mixed $data */
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new EtlException(sprintf('Corrupt JSON in checkpoint file "%s": %s', $path, $e->getMessage()), 0, $e);
        }

        if (!is_array($data) || !isset($data['byte_offset'], $data['record_index'], $data['updated_at'])) {
            throw new EtlException(sprintf('Invalid checkpoint schema in "%s".', $path));
        }

        try {
            $updatedAt = new DateTimeImmutable((string) $data['updated_at']);
        } catch (Throwable $e) {
            throw new EtlException(sprintf('Invalid timestamp in checkpoint file "%s".', $path), 0, $e);
        }

        return new Checkpoint(
            isset($data['job_id']) ? (string) $data['job_id'] : $jobId,
            (int) $data['byte_offset'],
            (int) $data['record_index'],
            $updatedAt
        );
    }

    private function resolveFilePath(string $jobId): string
    {
        if (trim($jobId) === '') {
            throw new InvalidArgumentException('Job ID cannot be empty.');
        }

        $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $jobId);

        return $this->directory . DIRECTORY_SEPARATOR . $safeName . '.checkpoint.json';
    }

    private function ensureDirectoryExists(): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new EtlException(sprintf('Unable to create checkpoint directory "%s".', $this->directory));
        }
    }
}
