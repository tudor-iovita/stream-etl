<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Extractor;

use Generator;
use JsonException;
use Vendor\StreamEtl\Contract\ExtractorInterface;
use Vendor\StreamEtl\Exception\ExtractionException;
use Vendor\StreamEtl\Exception\MalformedRecordException;

final class JsonExtractor implements ExtractorInterface
{
    public const MODE_AUTO = 'auto';
    public const MODE_NDJSON = 'ndjson';
    public const MODE_ARRAY = 'array';

    private string $filePath;

    private string $mode;

    private int $chunkSize;

    public function __construct(
        string $filePath,
        string $mode = self::MODE_AUTO,
        int $chunkSize = 8192
    ) {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new ExtractionException(sprintf('JSON file does not exist or is not readable: "%s".', $filePath));
        }

        if (!in_array($mode, [self::MODE_AUTO, self::MODE_NDJSON, self::MODE_ARRAY], true)) {
            throw new ExtractionException(sprintf('Unsupported JSON extraction mode: "%s".', $mode));
        }

        $this->filePath = $filePath;
        $this->mode = $mode;
        $this->chunkSize = max(512, $chunkSize);
    }

    /**
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    public function extract(): Generator
    {
        $handle = fopen($this->filePath, 'rb');
        if ($handle === false) {
            throw new ExtractionException(sprintf('Unable to open JSON file "%s".', $this->filePath));
        }

        try {
            $detectedMode = $this->mode === self::MODE_AUTO
                ? $this->detectFormat($handle)
                : $this->mode;

            if ($detectedMode === self::MODE_ARRAY) {
                yield from $this->extractArrayStream($handle);
            } else {
                yield from $this->extractNdjsonStream($handle);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     */
    private function detectFormat($handle): string
    {
        while (!feof($handle)) {
            $char = fgetc($handle);
            if ($char === false) {
                break;
            }
            if (trim($char) === '') {
                continue;
            }

            rewind($handle);

            return $char === '[' ? self::MODE_ARRAY : self::MODE_NDJSON;
        }

        rewind($handle);

        return self::MODE_NDJSON;
    }

    /**
     * @param resource $handle
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    private function extractNdjsonStream($handle): Generator
    {
        $lineNumber = 0;

        while (($line = fgets($handle)) !== false) {
            $lineNumber++;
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

            yield $lineNumber => $decoded;
        }
    }

    /**
     * Incrementally parse top-level JSON array items in fixed-size byte chunks without buffering the whole file.
     *
     * @param resource $handle
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    private function extractArrayStream($handle): Generator
    {
        $started = false;
        $depth = 0;
        $inString = false;
        $escaped = false;
        $buffer = '';
        $recordIndex = 0;

        while (!feof($handle)) {
            $chunk = fread($handle, $this->chunkSize);
            if ($chunk === false || $chunk === '') {
                break;
            }

            $length = strlen($chunk);
            for ($i = 0; $i < $length; $i++) {
                $char = $chunk[$i];

                if (!$started) {
                    if (trim($char) === '') {
                        continue;
                    }
                    if ($char !== '[') {
                        throw new MalformedRecordException('Expected opening "[" for JSON array stream.', $char, 1);
                    }
                    $started = true;
                    continue;
                }

                if ($depth === 0) {
                    if (trim($char) === '' || $char === ',') {
                        continue;
                    }
                    if ($char === ']') {
                        return;
                    }
                }

                $buffer .= $char;

                if ($inString) {
                    if ($escaped) {
                        $escaped = false;
                    } elseif ($char === '\\') {
                        $escaped = true;
                    } elseif ($char === '"') {
                        $inString = false;
                    }
                    continue;
                }

                if ($char === '"') {
                    $inString = true;
                } elseif ($char === '{' || $char === '[') {
                    $depth++;
                } elseif ($char === '}' || $char === ']') {
                    $depth--;

                    if ($depth === 0) {
                        $recordIndex++;
                        yield $recordIndex => $this->decodeArrayElement($buffer, $recordIndex);
                        $buffer = '';
                    } elseif ($depth < 0) {
                        throw new MalformedRecordException('Unexpected closing bracket in JSON array stream.', $buffer, $recordIndex + 1);
                    }
                }
            }
        }

        if (trim($buffer) !== '') {
            throw new MalformedRecordException('Unexpected end of JSON array stream.', $buffer, $recordIndex + 1);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeArrayElement(string $rawJson, int $recordIndex): array
    {
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new MalformedRecordException(
                sprintf('Malformed JSON element #%d: %s', $recordIndex, $e->getMessage()),
                $rawJson,
                $recordIndex,
                0,
                $e
            );
        }

        if (!is_array($decoded)) {
            throw new MalformedRecordException(
                sprintf('Expected JSON object at element #%d, got %s.', $recordIndex, gettype($decoded)),
                $rawJson,
                $recordIndex
            );
        }

        return $decoded;
    }
}
