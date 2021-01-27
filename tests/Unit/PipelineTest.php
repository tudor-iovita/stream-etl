<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Unit;

use Generator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use Vendor\StreamEtl\Contract\ErrorHandlerInterface;
use Vendor\StreamEtl\Contract\ExtractorInterface;
use Vendor\StreamEtl\Contract\LoaderInterface;
use Vendor\StreamEtl\Contract\TransformerInterface;
use Vendor\StreamEtl\Pipeline\Pipeline;
use Vendor\StreamEtl\Transformer\ValidationTransformer;

final class PipelineTest extends TestCase
{
    public function testPipelineStreamsTransformsFiltersAndBatchesRecords(): void
    {
        $extractor = new class () implements ExtractorInterface {
            public function extract(): Generator
            {
                yield 1 => ['id' => 1, 'name' => 'alice', 'active' => true];
                yield 2 => ['id' => 2, 'name' => 'bob', 'active' => false];
                yield 3 => ['id' => 3, 'name' => 'charlie', 'active' => true];
                yield 4 => ['id' => 4, 'name' => 'dave', 'active' => true];
                yield 5 => ['id' => 5, 'name' => 'invalid', 'active' => true];
            }
        };

        $filterInactive = new class () implements TransformerInterface {
            public function transform(array $record): ?array
            {
                if (!$record['active']) {
                    return null;
                }

                return $record;
            }
        };

        $uppercaseName = new class () implements TransformerInterface {
            public function transform(array $record): ?array
            {
                if ($record['name'] === 'invalid') {
                    throw new RuntimeException('Invalid record encountered');
                }

                $record['name'] = strtoupper((string) $record['name']);

                return $record;
            }
        };

        $loadedBatches = [];
        $loader = new class ($loadedBatches) implements LoaderInterface {
            /** @var array<int, array<int, array<string, mixed>>> */
            private array $batches;

            /**
             * @param array<int, array<int, array<string, mixed>>> $batches
             */
            public function __construct(array &$batches)
            {
                $this->batches = &$batches;
            }

            public function load(iterable $batch): void
            {
                $chunk = [];
                foreach ($batch as $item) {
                    $chunk[] = $item;
                }
                $this->batches[] = $chunk;
            }
        };

        $errors = [];
        $errorHandler = new class ($errors) implements ErrorHandlerInterface {
            /** @var array<int, int> */
            private array $errors;

            /**
             * @param array<int, int> $errors
             */
            public function __construct(array &$errors)
            {
                $this->errors = &$errors;
            }

            public function handle(Throwable $e, $rawRecord, int $lineNumber): void
            {
                $this->errors[] = $lineNumber;
            }
        };

        $result = Pipeline::from($extractor)
            ->through($filterInactive)
            ->through($uppercaseName)
            ->batchSize(2)
            ->onError($errorHandler)
            ->to($loader)
            ->run();

        self::assertSame(5, $result->getTotalRead());
        self::assertSame(3, $result->getProcessed());
        self::assertSame(1, $result->getSkipped());
        self::assertSame(1, $result->getFailed());
        self::assertSame([5], $errors);
        self::assertCount(2, $loadedBatches);
        self::assertCount(2, $loadedBatches[0]);
        self::assertCount(1, $loadedBatches[1]);
        self::assertSame('ALICE', $loadedBatches[0][0]['name']);
    }

    public function testSkipsAndLogsMalformedRowsAcrossOneMillionRecordsWithoutAborting(): void
    {
        $totalRecords = 1000000;

        $extractor = new class ($totalRecords) implements ExtractorInterface {
            private int $count;

            public function __construct(int $count)
            {
                $this->count = $count;
            }

            public function extract(): Generator
            {
                for ($i = 1; $i <= $this->count; $i++) {
                    // Inject 10 malformed rows evenly every 100,000th record
                    if ($i % 100000 === 0) {
                        yield $i => ['id' => $i, 'email' => 'invalid-email'];
                    } else {
                        yield $i => ['id' => $i, 'email' => 'user@example.com'];
                    }
                }
            }
        };

        $validator = new ValidationTransformer(['id', 'email'], ['email' => 'email']);

        $loadedCount = 0;
        $loader = new class ($loadedCount) implements LoaderInterface {
            private int $loadedCount;

            public function __construct(int &$loadedCount)
            {
                $this->loadedCount = &$loadedCount;
            }

            public function load(iterable $batch): void
            {
                foreach ($batch as $ignored) {
                    $this->loadedCount++;
                }
            }
        };

        $deadLetterLines = [];
        $errorHandler = new class ($deadLetterLines) implements ErrorHandlerInterface {
            /** @var int[] */
            private array $lines;

            /**
             * @param int[] $lines
             */
            public function __construct(array &$lines)
            {
                $this->lines = &$lines;
            }

            public function handle(Throwable $e, $rawRecord, int $lineNumber): void
            {
                $this->lines[] = $lineNumber;
            }
        };

        $result = Pipeline::from($extractor)
            ->through($validator)
            ->batchSize(1000)
            ->onError($errorHandler)
            ->to($loader)
            ->run();

        self::assertSame(1000000, $result->getTotalRead());
        self::assertSame(999990, $result->getProcessed());
        self::assertSame(10, $result->getFailed());
        self::assertSame(999990, $loadedCount);
        self::assertCount(10, $deadLetterLines);
        self::assertSame(100000, $deadLetterLines[0]);
        self::assertSame(1000000, $deadLetterLines[9]);
    }
}
