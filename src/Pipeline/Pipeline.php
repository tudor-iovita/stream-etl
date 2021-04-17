<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Pipeline;

use Generator;
use InvalidArgumentException;
use Throwable;
use Vendor\StreamEtl\Checkpoint\Checkpoint;
use Vendor\StreamEtl\Contract\CheckpointStoreInterface;
use Vendor\StreamEtl\Contract\ClosableLoaderInterface;
use Vendor\StreamEtl\Contract\ErrorHandlerInterface;
use Vendor\StreamEtl\Contract\ExtractorInterface;
use Vendor\StreamEtl\Contract\LoaderInterface;
use Vendor\StreamEtl\Contract\ResumableExtractorInterface;
use Vendor\StreamEtl\Contract\TransformerInterface;
use Vendor\StreamEtl\DeadLetter\CsvDeadLetterWriter;
use Vendor\StreamEtl\DeadLetter\SlidingWindowCircuitBreaker;
use Vendor\StreamEtl\Exception\CircuitBreakerOpenException;
use Vendor\StreamEtl\Exception\EtlException;
use Vendor\StreamEtl\Exception\MalformedRecordException;

final class Pipeline
{
    private ExtractorInterface $extractor;

    /** @var TransformerInterface[] */
    private array $transformers = [];

    private ?LoaderInterface $loader = null;

    private ?ErrorHandlerInterface $errorHandler = null;

    private ?SlidingWindowCircuitBreaker $circuitBreaker = null;

    private ?CheckpointStoreInterface $checkpointStore = null;

    private ?string $jobId = null;

    private ?SignalHandler $signalHandler = null;

    private bool $handleSignals = false;

    private bool $exitOnSignal = true;

    private int $batchSize = 500;

    private int $totalRead = 0;

    private int $processed = 0;

    private int $skipped = 0;

    private int $failed = 0;

    private int $latestByteOffset = 0;

    private int $latestRecordIndex = 0;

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

    public function onError(ErrorHandlerInterface $errorHandler, ?SlidingWindowCircuitBreaker $circuitBreaker = null): self
    {
        $this->errorHandler = $errorHandler;
        $this->circuitBreaker = $circuitBreaker;

        return $this;
    }

    public function resumeWith(string $jobId, CheckpointStoreInterface $checkpointStore): self
    {
        if (trim($jobId) === '') {
            throw new InvalidArgumentException('Checkpoint job ID cannot be empty.');
        }

        $this->jobId = $jobId;
        $this->checkpointStore = $checkpointStore;

        return $this;
    }

    public function handleSignals(
        bool $enabled = true,
        bool $exitOnSignal = true,
        ?SignalHandler $signalHandler = null
    ): self {
        $this->handleSignals = $enabled;
        $this->exitOnSignal = $exitOnSignal;
        if ($signalHandler !== null) {
            $this->signalHandler = $signalHandler;
        }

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
        $this->restoreCheckpointIfAvailable();

        $signals = $this->prepareSignalHandler();
        $startTime = microtime(true);
        $interrupted = false;

        try {
            $batches = new BatchIterator($this->streamRecords($signals), $this->batchSize);

            foreach ($batches as $batch) {
                $this->loader->load($batch);
                $this->persistCheckpoint();

                if ($signals !== null && $signals->shouldStop()) {
                    $interrupted = true;
                    break;
                }
            }

            if (!$interrupted && $signals !== null && $signals->shouldStop()) {
                $this->persistCheckpoint();
                $interrupted = true;
            }
        } finally {
            if ($this->loader instanceof ClosableLoaderInterface) {
                $this->loader->close();
            }
            if ($this->errorHandler instanceof CsvDeadLetterWriter) {
                $this->errorHandler->close();
            }
        }

        if ($interrupted && $this->exitOnSignal) {
            exit(0);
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
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    private function streamRecords(?SignalHandler $signals): Generator
    {
        $lineNumber = 0;

        foreach ($this->extractor->extract() as $key => $record) {
            $lineNumber = is_int($key) ? $key : $lineNumber + 1;
            $this->totalRead++;
            $this->captureExtractorCursor($lineNumber);

            try {
                $current = $record;

                foreach ($this->transformers as $transformer) {
                    $current = $transformer->transform($current);
                    if ($current === null) {
                        $this->skipped++;
                        break;
                    }
                }

                if ($this->circuitBreaker !== null) {
                    $this->circuitBreaker->recordSuccess();
                }

                if ($current !== null) {
                    $this->processed++;
                    yield $lineNumber => $current;
                }
            } catch (CircuitBreakerOpenException $e) {
                throw $e;
            } catch (Throwable $e) {
                $this->failed++;
                $this->handleRecordError($e, $record, $lineNumber);
            }

            if ($signals !== null && $signals->shouldStop()) {
                return;
            }
        }
    }

    private function prepareSignalHandler(): ?SignalHandler
    {
        if (!$this->handleSignals) {
            return null;
        }

        if ($this->signalHandler === null) {
            $this->signalHandler = new SignalHandler();
        }

        $this->signalHandler->register();

        return $this->signalHandler;
    }

    private function restoreCheckpointIfAvailable(): void
    {
        if ($this->checkpointStore === null || $this->jobId === null) {
            return;
        }

        $checkpoint = $this->checkpointStore->load($this->jobId);
        if ($checkpoint === null) {
            return;
        }

        $this->latestByteOffset = $checkpoint->getByteOffset();
        $this->latestRecordIndex = $checkpoint->getRecordIndex();

        if ($this->extractor instanceof ResumableExtractorInterface) {
            $this->extractor->resumeFrom($checkpoint);
        }
    }

    private function captureExtractorCursor(int $fallbackIndex): void
    {
        if ($this->extractor instanceof ResumableExtractorInterface) {
            $this->latestByteOffset = $this->extractor->getByteOffset();
            $this->latestRecordIndex = $this->extractor->getRecordIndex();

            return;
        }

        $this->latestRecordIndex = $fallbackIndex;
    }

    private function persistCheckpoint(): void
    {
        if ($this->checkpointStore === null || $this->jobId === null) {
            return;
        }

        $this->checkpointStore->save(
            $this->jobId,
            new Checkpoint($this->jobId, $this->latestByteOffset, $this->latestRecordIndex)
        );
    }

    /**
     * @param mixed $rawRecord
     */
    private function handleRecordError(Throwable $e, $rawRecord, int $lineNumber): void
    {
        if ($this->errorHandler !== null) {
            $wrapped = new MalformedRecordException(
                $e->getMessage(),
                $rawRecord,
                $lineNumber,
                (int) $e->getCode(),
                $e,
                $this->latestByteOffset
            );

            $this->errorHandler->handle($wrapped, $rawRecord, $lineNumber);

            if ($this->circuitBreaker !== null) {
                $this->circuitBreaker->recordFailure();
            }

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
        $this->latestByteOffset = 0;
        $this->latestRecordIndex = 0;
    }
}
