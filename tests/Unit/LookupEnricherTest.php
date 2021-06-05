<?php
declare(strict_types=1);
namespace Vendor\StreamEtl\Tests\Unit;
use Generator;
use PDO;
use PHPUnit\Framework\TestCase;
use Vendor\StreamEtl\Contract\ExtractorInterface;
use Vendor\StreamEtl\Contract\LoaderInterface;
use Vendor\StreamEtl\Contract\LookupProviderInterface;
use Vendor\StreamEtl\Lookup\PdoLookupProvider;
use Vendor\StreamEtl\Pipeline\Pipeline;
use Vendor\StreamEtl\Transformer\LookupEnricherTransformer;
final class LookupEnricherTest extends TestCase
{
public function testBatchesLookupQueriesToEliminateNPlusOneQueries(): void
{
$extractor = new class () implements ExtractorInterface {
public function extract(): Generator
{
for ($i = 1; $i <= 12; $i++) {
yield $i => ['order_id' => $i, 'user_id' => ($i % 3) + 1];
}
}
};
$queryBatches = [];
$spyProvider = new class ($queryBatches) implements LookupProviderInterface {
/** @var array<int, array<int, int|string>> */
private array $batches;
/**
* @param array<int, array<int, int|string>> $batches
*/
public function __construct(array &$batches)
{
$this->batches = &$batches;
}
public function fetchByKeys(array $keys): array
{
$this->batches[] = $keys;
return [
1 => ['id' => 1, 'tier' => 'gold'],
2 => ['id' => 2, 'tier' => 'silver'],
3 => ['id' => 3, 'tier' => 'bronze'],
];
}
};
$enricher = new LookupEnricherTransformer(
$spyProvider,
'user_id',
5,
['customer_tier' => 'tier']
);
$collected = [];
$loader = new class ($collected) implements LoaderInterface {
/** @var array<int, array<string, mixed>> */
private array $rows;
/**
* @param array<int, array<string, mixed>> $rows
*/
public function __construct(array &$rows)
{
$this->rows = &$rows;
}
public function load(iterable $batch): void
{
foreach ($batch as $row) {
$this->rows[] = $row;
}
}
};
$result = Pipeline::from($extractor)
->through($enricher)
->batchSize(10)
->to($loader)
->run();
self::assertSame(12, $result->getProcessed());
// 12 records with chunkSize=5 executes only 3 batch queries (5 + 5 + 2) instead of 12 N+1 queries
self::assertCount(3, $queryBatches);
self::assertCount(5, $queryBatches[0]);
self::assertCount(5, $queryBatches[1]);
self::assertCount(2, $queryBatches[2]);
self::assertSame('silver', $collected[0]['customer_tier']);
self::assertSame('bronze', $collected[1]['customer_tier']);
self::assertSame('gold', $collected[2]['customer_tier']);
}
public function testPdoLookupProviderHydratesFromSqliteDatabase(): void
{
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE countries (code TEXT PRIMARY KEY, name TEXT NOT NULL)');
$pdo->exec("INSERT INTO countries (code, name) VALUES ('MD', 'Moldova'), ('RO', 'Romania')");
$provider = new PdoLookupProvider($pdo, 'countries', 'code', ['name']);
$enricher = new LookupEnricherTransformer(
$provider,
'country_code',
500,
['country_name' => 'name']
);
$rows = iterator_to_array($enricher->transformStream([
1 => ['id' => 10, 'country_code' => 'MD'],
2 => ['id' => 11, 'country_code' => 'XX'],
]), false);
self::assertSame('Moldova', $rows[0]['country_name']);
self::assertNull($rows[1]['country_name']);
}
}
