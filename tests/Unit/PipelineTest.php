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
}
