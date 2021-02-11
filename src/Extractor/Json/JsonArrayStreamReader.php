<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Extractor\Json;

use Generator;
use JsonException;
use Vendor\StreamEtl\Exception\MalformedRecordException;

final class JsonArrayStreamReader
{
    private int $chunkSize;

    private int $recordIndex = 0;

    public function __construct(int $chunkSize = 8192)
    {
        $this->chunkSize = max(512, $chunkSize);
    }

    public function getRecordIndex(): int
    {
        return $this->recordIndex;
    }

    /**
     * @param resource $handle
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    public function read($handle, int $skipUntilIndex = 0): Generator
    {
        $started = false;
        $depth = 0;
        $inString = false;
        $escaped = false;
        $buffer = '';
        $currentIndex = 0;
        $this->recordIndex = $skipUntilIndex;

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
                        $currentIndex++;
                        if ($currentIndex <= $skipUntilIndex) {
                            $buffer = '';
                            continue;
                        }

                        $this->recordIndex = $currentIndex;
                        yield $currentIndex => $this->decodeElement($buffer, $currentIndex);
                        $buffer = '';
                    } elseif ($depth < 0) {
                        throw new MalformedRecordException('Unexpected closing bracket in JSON array stream.', $buffer, $currentIndex + 1);
                    }
                }
            }
        }

        if (trim($buffer) !== '') {
            throw new MalformedRecordException('Unexpected end of JSON array stream.', $buffer, $currentIndex + 1);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeElement(string $rawJson, int $recordIndex): array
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
