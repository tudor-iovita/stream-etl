<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\DeadLetter;

use InvalidArgumentException;
use JsonException;
use Throwable;
use Vendor\StreamEtl\Contract\ErrorHandlerInterface;
use Vendor\StreamEtl\Exception\EtlException;
use Vendor\StreamEtl\Exception\MalformedRecordException;

final class CsvDeadLetterWriter implements ErrorHandlerInterface
{
    private string $filePath;

    private ?SlidingWindowCircuitBreaker $circuitBreaker;

    private string $delimiter;

    private string $enclosure;

    private string $escape;

    private bool $headerWritten = false;

    /** @var resource|null */
    private $handle = null;

    public function __construct(
        string $filePath,
        ?SlidingWindowCircuitBreaker $circuitBreaker = null,
        string $delimiter = ',',
        string $enclosure = '"',
        string $escape = '\\'
    ) {
        if (trim($filePath) === '') {
            throw new InvalidArgumentException('Dead-letter CSV file path cannot be empty.');
        }

        $this->filePath = $filePath;
        $this->circuitBreaker = $circuitBreaker;
        $this->delimiter = $delimiter;
        $this->enclosure = $enclosure;
        $this->escape = $escape;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @param mixed $rawRecord
     */
    public function handle(Throwable $e, $rawRecord, int $lineNumber): void
    {
        $handle = $this->getHandle();

        if (!$this->headerWritten) {
            $headers = ['timestamp', 'line_number', 'byte_offset', 'error_message', 'raw_payload', 'stack_trace'];
            if (fputcsv($handle, $headers, $this->delimiter, $this->enclosure, $this->escape) === false) {
                throw new EtlException(sprintf('Failed writing DLQ header to "%s".', $this->filePath));
            }
            $this->headerWritten = true;
        }

        $byteOffset = $e instanceof MalformedRecordException ? $e->getByteOffset() : 0;
        $row = [
            gmdate('Y-m-d\TH:i:s\Z'),
            (string) $lineNumber,
            (string) $byteOffset,
            $e->getMessage(),
            $this->serializePayload($rawRecord),
            $e->getTraceAsString(),
        ];

        if (fputcsv($handle, $row, $this->delimiter, $this->enclosure, $this->escape) === false) {
            throw new EtlException(sprintf('Failed writing DLQ record to "%s".', $this->filePath));
        }

        fflush($handle);

        if ($this->circuitBreaker !== null) {
            $this->circuitBreaker->recordFailure();
        }
    }

    public function close(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }

        $this->handle = null;
    }

    /**
     * @return resource
     */
    private function getHandle()
    {
        if (is_resource($this->handle)) {
            return $this->handle;
        }

        $dir = dirname($this->filePath);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new EtlException(sprintf('Unable to create DLQ directory "%s".', $dir));
        }

        $handle = fopen($this->filePath, 'ab');
        if ($handle === false) {
            throw new EtlException(sprintf('Unable to open DLQ file "%s" for appending.', $this->filePath));
        }

        $this->handle = $handle;

        return $this->handle;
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
