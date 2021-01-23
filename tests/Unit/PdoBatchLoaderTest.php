<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use Vendor\StreamEtl\Exception\LoadException;
use Vendor\StreamEtl\Loader\PdoBatchLoader;

final class PdoBatchLoaderTest extends TestCase
{
    public function testPerformsBulkUpsertAndRollsBackFailedBatch(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT NOT NULL)');

        $loader = new PdoBatchLoader($pdo, 'users', ['id', 'name', 'email'], ['id']);

        // Initial insert batch
        $loader->load([
            ['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com'],
            ['id' => 2, 'name' => 'Bob', 'email' => 'bob@example.com'],
        ]);

        // Upsert batch updating id=1 and adding id=3
        $loader->load([
            ['id' => 1, 'name' => 'Alice Updated', 'email' => 'alice.new@example.com'],
            ['id' => 3, 'name' => 'Charlie', 'email' => 'charlie@example.com'],
        ]);

        $rows = $pdo->query('SELECT id, name, email FROM users ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(3, $rows);
        self::assertSame('Alice Updated', $rows[0]['name']);
        self::assertSame('Charlie', $rows[2]['name']);

        // Batch with NOT NULL violation on 2nd row must roll back the entire failed batch
        try {
            $loader->load([
                ['id' => 4, 'name' => 'Dave', 'email' => 'dave@example.com'],
                ['id' => 5, 'name' => null, 'email' => 'broken@example.com'],
            ]);
            self::fail('Expected LoadException to be thrown on constraint violation.');
        } catch (LoadException $e) {
            self::assertFalse($pdo->inTransaction());
        }

        $count = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        self::assertSame(3, $count);
    }
}
