<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Extractor;

use Generator;
use SplFileObject;
use Throwable;
use Vendor\StreamEtl\Checkpoint\Checkpoint;
use Vendor\StreamEtl\Contract\ResumableExtractorInterface;
use Vendor\StreamEtl\Exception\ExtractionException;

final class CsvExtractor implements ResumableExtractorInterface
{
    private const UTF8_BOM = "\xEF\xBB\xBF";

    private string $filePath;

    private string $delimiter;

    private string $enclosure;

    private string $escape;

    private bool $hasHeader;

    private int $resumeByteOffset = 0;

    private int $currentByteOffset = 0;

    private int $recordIndex = 0;

    public function __construct(
        string $filePath,
        string $delimiter = ',',
        string $enclosure = '"',
        string $escape = '\\',
        bool $hasHeader = true
    ) {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new ExtractionException(sprintf('CSV file does not exist or is not readable: "%s".', $filePath));
        }

        $this->filePath = $filePath;
        $this->delimiter = $delimiter;
        $this->enclosure = $enclosure;
        $this->escape = $escape;
        $this->hasHeader = $hasHeader;
    }

    public function resumeFrom(Checkpoint $checkpoint): void
    {
        $this->resumeByteOffset = max(0, $checkpoint->getByteOffset());
        $this->currentByteOffset = $this->resumeByteOffset;
        $this->recordIndex = max(0, $checkpoint->getRecordIndex());
    }

    public function getByteOffset(): int
    {
        return $this->currentByteOffset;
    }

    public function getRecordIndex(): int
    {
        return $this->recordIndex;
    }

    /**
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    public function extract(): Generator
    {
        try {
            $file = new SplFileObject($this->filePath, 'rb');
        } catch (Throwable $e) {
            throw new ExtractionException(
                sprintf('Unable to open CSV file "%s": %s', $this->filePath, $e->getMessage()),
                0,
                $e
            );
        }

        $file->setFlags(
            SplFileObject::READ_CSV
            | SplFileObject::READ_AHEAD
            | SplFileObject::SKIP_EMPTY
            | SplFileObject::DROP_NEW_LINE
        );
        $file->setCsvControl($this->delimiter, $this->enclosure, $this->escape);

        /** @var array<int, string>|null $headers */
        $headers = null;
        $lineNumber = 0;

        if ($this->hasHeader && !$file->eof()) {
            /** @var array<int, mixed>|false $headerRow */
            $headerRow = $file->fgetcsv($this->delimiter, $this->enclosure, $this->escape);
            $lineNumber = 1;

            if (is_array($headerRow) && $headerRow !== [null] && $headerRow !== []) {
                if (isset($headerRow[0]) && is_string($headerRow[0])) {
                    $headerRow[0] = $this->stripUtf8Bom($headerRow[0]);
                }
                $headers = $this->normalizeHeaders($headerRow);
            }
        }

        if ($this->resumeByteOffset > 0) {
            if ($file->fseek($this->resumeByteOffset) !== 0) {
                throw new ExtractionException(
                    sprintf('Failed seeking CSV stream "%s" to byte offset %d.', $this->filePath, $this->resumeByteOffset)
                );
            }
            $lineNumber = $this->recordIndex;
        } else {
            $this->recordIndex = 0;
        }

        while (!$file->eof()) {
            /** @var array<int, mixed>|false $row */
            $row = $file->fgetcsv($this->delimiter, $this->enclosure, $this->escape);
            $offset = $file->ftell();
            if ($offset !== false) {
                $this->currentByteOffset = $offset;
            }

            if (!is_array($row) || $row === [null] || $row === []) {
                continue;
            }

            $lineNumber++;
            $this->recordIndex++;

            if (!$this->hasHeader && $this->recordIndex === 1 && isset($row[0]) && is_string($row[0])) {
                $row[0] = $this->stripUtf8Bom($row[0]);
            }

            if ($headers !== null) {
                yield $lineNumber => $this->mapRowToHeaders($headers, $row);
            } else {
                yield $lineNumber => $this->mapRowToNumericKeys($row);
            }
        }
    }

    private function stripUtf8Bom(string $value): string
    {
        if (strncmp($value, self::UTF8_BOM, 3) === 0) {
            return substr($value, 3);
        }

        return $value;
    }

    /**
     * @param array<int, mixed> $row
     * @return array<int, string>
     */
    private function normalizeHeaders(array $row): array
    {
        $normalized = [];
        foreach ($row as $index => $column) {
            $name = is_scalar($column) ? trim((string) $column) : '';
            $normalized[(int) $index] = $name !== '' ? $name : 'column_' . $index;
        }

        return $normalized;
    }

    /**
     * @param array<int, string> $headers
     * @param array<int, mixed> $row
     * @return array<string, mixed>
     */
    private function mapRowToHeaders(array $headers, array $row): array
    {
        $mapped = [];
        foreach ($headers as $index => $columnName) {
            $mapped[$columnName] = $row[$index] ?? null;
        }

        return $mapped;
    }

    /**
     * @param array<int, mixed> $row
     * @return array<string, mixed>
     */
    private function mapRowToNumericKeys(array $row): array
    {
        $mapped = [];
        foreach ($row as $index => $value) {
            $mapped[(string) $index] = $value;
        }

        return $mapped;
    }
}
