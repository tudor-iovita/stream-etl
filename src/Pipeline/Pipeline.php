<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Pipeline;

use Generator;
use InvalidArgumentException;
use Throwable;
use Vendor\StreamEtl\Contract\ErrorHandlerInterface;
use Vendor\StreamEtl\Contract\ExtractorInterface;
use Vendor\StreamEtl\Contract\LoaderInterface;
use Vendor\StreamEtl\Contract\TransformerInterface;
use Vendor\StreamEtl\Exception\EtlException;
use Vendor\StreamEtl\Exception\MalformedRecordException;

final class Pipeline
{
    private ExtractorInterface $extractor;

    /** @var TransformerInterface[] */
    private array $transformers = [];

    private ?LoaderInterface $loader = null;

    private ?ErrorHandlerInterface $errorHandler = null;

    private int $batchSize = 500;

    private int $totalRead = 0;

    private int $processed = 0;

    private int $skipped = 0;

    private int $failed = 0;

    private function __construct(ExtractorInterface $extractor)
    {
        $this->extractor = $extractor;
    }

    public static function from(ExtractorInterface $extractor): self
    {
        return new self($extractor);
    }

    public function through(TransformerInterface $transformer): self
    {
        $this->transformers[] = $transformer;

        return $this;
    }

    public function batchSize(int $batchSize): self
    {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Batch size must be at least 1.');
        }

        $this->batchSize = $batchSize;

        return $this;
    }

    public function onError(ErrorHandlerInterface $errorHandler): self
    {
        $this->errorHandler = $errorHandler;

        return $this;
    }

    public function to(LoaderInterface $loader): self
    {
        $this->loader = $loader;

        return $this;
    }

    public function run(): PipelineResult
    {
        if ($this->loader === null) {
            throw new EtlException('Cannot run pipeline without a configured LoaderInterface.');
        }

        $this->resetCounters();
        $startTime = microtime(true);

        $stream = $this->streamRecords();

        foreach ($this->batchRecords($stream) as $batch) {
            $this->loader->load($batch);
        }

        $elapsed = microtime(true) - $startTime;
        $peakMemory = memory_get_peak_usage(true);

        return new PipelineResult(
            $this->totalRead,
            $this->processed,
            $this->skipped,
            $this->failed,
            $peakMemory,
            $elapsed
        );
    }

    /**
     * Lazily pull records from the extractor and pass each through the transformer chain.
     *
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    private function streamRecords(): Generator
    {
        $lineNumber = 0;

        foreach ($this->extractor->extract() as $key => $record) {
            $lineNumber = is_int($key) ? $key : $lineNumber + 1;
            $this->totalRead++;

            try {
                $current = $record;

                foreach ($this->transformers as $transformer) {
                    $current = $transformer->transform($current);
                    if ($current === null) {
                        $this->skipped++;
                        break;
                    }
                }

                if ($current !== null) {
                    $this->processed++;
                    yield $lineNumber => $current;
                }
            } catch (Throwable $e) {
                $this->failed++;
                $this->handleRecordError($e, $record, $lineNumber);
            }
        }
    }

    /**
     * Yield fixed-size chunks from the transformed record stream without loading all batches into RAM.
     *
     * @param Generator<int, array<string, mixed>, mixed, void> $stream
     * @return Generator<int, array<int, array<string, mixed>>, mixed, void>
     */
    private function batchRecords(Generator $stream): Generator
    {
        $batch = [];

        foreach ($stream as $record) {
            $batch[] = $record;

            if (count($batch) >= $this->batchSize) {
                yield $batch;
                $batch = [];
            }
        }

        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * @param mixed $rawRecord
     */
    private function handleRecordError(Throwable $e, $rawRecord, int $lineNumber): void
    {
        if ($this->errorHandler !== null) {
            $wrapped = $e instanceof MalformedRecordException
                ? $e
                : new MalformedRecordException($e->getMessage(), $rawRecord, $lineNumber, (int) $e->getCode(), $e);

            $this->errorHandler->handle($wrapped, $rawRecord, $lineNumber);

            return;
        }

        throw $e;
    }

    private function resetCounters(): void
    {
        $this->totalRead = 0;
        $this->processed = 0;
        $this->skipped = 0;
        $this->failed = 0;
    }
}
