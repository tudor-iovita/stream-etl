<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Loader;

use InvalidArgumentException;
use JsonException;
use Vendor\StreamEtl\Contract\ClosableLoaderInterface;
use Vendor\StreamEtl\Exception\LoadException;

final class FileStreamLoader implements ClosableLoaderInterface
{
    public const FORMAT_CSV = 'csv';
    public const FORMAT_NDJSON = 'ndjson';

    private string $filePath;

    private string $format;

    private string $delimiter;

    private string $enclosure;

    private string $escape;

    private bool $writeHeader;

    private bool $headerWritten = false;

    /** @var resource|null */
    private $handle = null;

    public function __construct(
        string $filePath,
        string $format = self::FORMAT_NDJSON,
        bool $writeHeader = true,
        string $delimiter = ',',
        string $enclosure = '"',
        string $escape = '\\'
    ) {
        if (trim($filePath) === '') {
            throw new InvalidArgumentException('Output file path cannot be empty.');
        }

        if (!in_array($format, [self::FORMAT_CSV, self::FORMAT_NDJSON], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported output format: "%s".', $format));
        }

        $this->filePath = $filePath;
        $this->format = $format;
        $this->writeHeader = $writeHeader;
        $this->delimiter = $delimiter;
        $this->enclosure = $enclosure;
        $this->escape = $escape;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @param iterable<int, array<string, mixed>> $batch
     */
    public function load(iterable $batch): void
    {
        $handle = $this->getHandle();

        foreach ($batch as $record) {
            if ($this->format === self::FORMAT_CSV) {
                $this->writeCsvRow($handle, $record);
            } else {
                $this->writeNdjsonRow($handle, $record);
            }
        }

        fflush($handle);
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

        $directory = dirname($this->filePath);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new LoadException(sprintf('Unable to create output directory "%s".', $directory));
        }

        $handle = fopen($this->filePath, 'wb');
        if ($handle === false) {
            throw new LoadException(sprintf('Unable to open output file "%s" for writing.', $this->filePath));
        }

        $this->handle = $handle;

        return $this->handle;
    }

    /**
     * @param resource $handle
     * @param array<string, mixed> $record
     */
    private function writeCsvRow($handle, array $record): void
    {
        if ($this->writeHeader && !$this->headerWritten) {
            $headers = array_map(static fn ($key): string => (string) $key, array_keys($record));
            if (fputcsv($handle, $headers, $this->delimiter, $this->enclosure, $this->escape) === false) {
                throw new LoadException(sprintf('Failed writing CSV header to "%s".', $this->filePath));
            }
            $this->headerWritten = true;
        }

        $values = array_map(function ($value): string {
            if ($value === null) {
                return '';
            }
            if (is_bool($value)) {
                return $value ? '1' : '0';
            }
            if (is_scalar($value)) {
                return (string) $value;
            }

            try {
                return json_encode($value, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new LoadException(sprintf('Failed serializing nested CSV column: %s', $e->getMessage()), 0, $e);
            }
        }, array_values($record));

        if (fputcsv($handle, $values, $this->delimiter, $this->enclosure, $this->escape) === false) {
            throw new LoadException(sprintf('Failed writing CSV row to "%s".', $this->filePath));
        }
    }

    /**
     * @param resource $handle
     * @param array<string, mixed> $record
     */
    private function writeNdjsonRow($handle, array $record): void
    {
        try {
            $line = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        } catch (JsonException $e) {
            throw new LoadException(sprintf('Failed encoding record to JSON: %s', $e->getMessage()), 0, $e);
        }

        if (fwrite($handle, $line) === false) {
            throw new LoadException(sprintf('Failed writing NDJSON line to "%s".', $this->filePath));
        }
    }
}
