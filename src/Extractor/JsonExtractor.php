<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Extractor;

use Generator;
use Vendor\StreamEtl\Checkpoint\Checkpoint;
use Vendor\StreamEtl\Contract\ResumableExtractorInterface;
use Vendor\StreamEtl\Exception\ExtractionException;
use Vendor\StreamEtl\Extractor\Json\JsonArrayStreamReader;
use Vendor\StreamEtl\Extractor\Json\NdjsonStreamReader;

final class JsonExtractor implements ResumableExtractorInterface
{
    public const MODE_AUTO = 'auto';
    public const MODE_NDJSON = 'ndjson';
    public const MODE_ARRAY = 'array';

    private string $filePath;

    private string $mode;

    private NdjsonStreamReader $ndjsonReader;

    private JsonArrayStreamReader $arrayReader;

    private int $resumeByteOffset = 0;

    private int $resumeRecordIndex = 0;

    private bool $usingArrayReader = false;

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
        $this->ndjsonReader = new NdjsonStreamReader($filePath);
        $this->arrayReader = new JsonArrayStreamReader($chunkSize);
    }

    public function resumeFrom(Checkpoint $checkpoint): void
    {
        $this->resumeByteOffset = max(0, $checkpoint->getByteOffset());
        $this->resumeRecordIndex = max(0, $checkpoint->getRecordIndex());
    }

    public function getByteOffset(): int
    {
        return $this->usingArrayReader ? 0 : $this->ndjsonReader->getByteOffset();
    }

    public function getRecordIndex(): int
    {
        return $this->usingArrayReader
            ? $this->arrayReader->getRecordIndex()
            : $this->ndjsonReader->getRecordIndex();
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
                $this->usingArrayReader = true;
                yield from $this->arrayReader->read($handle, $this->resumeRecordIndex);
            } else {
$this->usingArrayReader = false;
yield from $this->ndjsonReader->read($handle, $this->resumeByteOffset, $this->resumeRecordIndex);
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
}
