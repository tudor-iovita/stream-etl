<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Extractor\Json;

use Generator;
use JsonException;
use Vendor\StreamEtl\Exception\ExtractionException;
use Vendor\StreamEtl\Exception\MalformedRecordException;

final class NdjsonStreamReader
{
    private string $filePath;

    private int $currentByteOffset = 0;

    private int $recordIndex = 0;

    public function __construct(string $filePath)
    {
        $this->filePath = $filePath;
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
     * @param resource $handle
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    public function read($handle, int $resumeByteOffset = 0, int $resumeRecordIndex = 0): Generator
    {
        if ($resumeByteOffset > 0) {
            if (fseek($handle, $resumeByteOffset) !== 0) {
                throw new ExtractionException(
                    sprintf('Failed seeking NDJSON stream "%s" to byte offset %d.', $this->filePath, $resumeByteOffset)
                );
            }
            $lineNumber = $resumeRecordIndex;
            $this->recordIndex = $resumeRecordIndex;
            $this->currentByteOffset = $resumeByteOffset;
        } else {
            $lineNumber = 0;
            $this->recordIndex = 0;
            $this->currentByteOffset = 0;
        }

        while (($line = fgets($handle)) !== false) {
            $lineNumber++;
            $offset = ftell($handle);
            if ($offset !== false) {
                $this->currentByteOffset = $offset;
            }

            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            try {
                /** @var mixed $decoded */
                $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new MalformedRecordException(
                    sprintf('Invalid JSON on line %d: %s', $lineNumber, $e->getMessage()),
                    $trimmed,
                    $lineNumber,
                    0,
                    $e
                );
            }

            if (!is_array($decoded)) {
                throw new MalformedRecordException(
                    sprintf('Expected JSON object or array on line %d, got %s.', $lineNumber, gettype($decoded)),
                    $trimmed,
                    $lineNumber
                );
            }

            $this->recordIndex++;

            yield $lineNumber => $decoded;
        }
    }
}
