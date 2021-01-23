<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Loader;

use InvalidArgumentException;
use PDO;
use PDOException;
use Vendor\StreamEtl\Contract\LoaderInterface;
use Vendor\StreamEtl\Exception\LoadException;

final class PdoBatchLoader implements LoaderInterface
{
    public const DIALECT_AUTO = 'auto';
    public const DIALECT_MYSQL = 'mysql';
    public const DIALECT_PGSQL = 'pgsql';
    public const DIALECT_SQLITE = 'sqlite';

    private PDO $pdo;

    private string $table;

    /** @var string[] */
    private array $columns;

    /** @var string[] */
    private array $conflictColumns;

    /** @var string[] */
    private array $updateColumns;

    private string $dialect;

    /**
     * @param string[] $columns Columns to insert from each record
     * @param string[] $conflictColumns Unique/primary key columns for upsert conflict detection (empty = plain INSERT)
     * @param string[] $updateColumns Columns to overwrite on conflict (defaults to all non-conflict columns)
     */
    public function __construct(
        PDO $pdo,
        string $table,
        array $columns,
        array $conflictColumns = [],
        array $updateColumns = [],
        string $dialect = self::DIALECT_AUTO
    ) {
        if (trim($table) === '') {
            throw new InvalidArgumentException('Target database table name cannot be empty.');
        }

        if ($columns === []) {
            throw new InvalidArgumentException('At least one column must be specified for PdoBatchLoader.');
        }

        $this->pdo = $pdo;
        $this->table = $table;
        $this->columns = array_values($columns);
        $this->conflictColumns = array_values($conflictColumns);
        $this->updateColumns = $updateColumns !== []
            ? array_values($updateColumns)
            : array_values(array_diff($this->columns, $this->conflictColumns));
        $this->dialect = $dialect === self::DIALECT_AUTO ? $this->detectDialect($pdo) : $dialect;
    }

    /**
     * @param iterable<int, array<string, mixed>> $batch
     */
    public function load(iterable $batch): void
    {
        $rows = [];
        foreach ($batch as $record) {
            $rows[] = $record;
        }

        if ($rows === []) {
            return;
        }

        $sql = $this->buildSql(count($rows));
        $bindings = $this->buildBindings($rows);

        $startedTransaction = false;

        try {
            if (!$this->pdo->inTransaction()) {
                $this->pdo->beginTransaction();
                $startedTransaction = true;
            }

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);

            if ($startedTransaction && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (PDOException $e) {
            if ($startedTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw new LoadException(
                sprintf('Failed to load batch of %d rows into "%s": %s', count($rows), $this->table, $e->getMessage()),
                (int) $e->getCode(),
                $e
            );
        }
    }

    private function buildSql(int $rowCount): string
    {
        $quotedTable = $this->quoteIdentifier($this->table);
        $quotedColumns = array_map(fn (string $col): string => $this->quoteIdentifier($col), $this->columns);
        $columnList = implode(', ', $quotedColumns);

        $rowPlaceholder = '(' . implode(', ', array_fill(0, count($this->columns), '?')) . ')';
        $valuesClause = implode(', ', array_fill(0, $rowCount, $rowPlaceholder));

        $sql = sprintf('INSERT INTO %s (%s) VALUES %s', $quotedTable, $columnList, $valuesClause);

        if ($this->conflictColumns === [] || $this->updateColumns === []) {
            return $sql;
        }

        return $sql . $this->buildUpsertSuffix();
    }

    private function buildUpsertSuffix(): string
    {
        if ($this->dialect === self::DIALECT_MYSQL) {
            $assignments = array_map(function (string $col): string {
                $quoted = $this->quoteIdentifier($col);

                return sprintf('%s = VALUES(%s)', $quoted, $quoted);
            }, $this->updateColumns);

            return ' ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments);
        }

        $conflictTarget = implode(
            ', ',
            array_map(fn (string $col): string => $this->quoteIdentifier($col), $this->conflictColumns)
        );

        $assignments = array_map(function (string $col): string {
            $quoted = $this->quoteIdentifier($col);

            return sprintf('%s = excluded.%s', $quoted, $quoted);
        }, $this->updateColumns);

        return sprintf(' ON CONFLICT (%s) DO UPDATE SET %s', $conflictTarget, implode(', ', $assignments));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, mixed>
     */
    private function buildBindings(array $rows): array
    {
        $bindings = [];

        foreach ($rows as $row) {
            foreach ($this->columns as $column) {
                $bindings[] = $row[$column] ?? null;
            }
        }

        return $bindings;
    }

    private function quoteIdentifier(string $identifier): string
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $identifier) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid SQL identifier: "%s".', $identifier));
        }

        if ($this->dialect === self::DIALECT_MYSQL) {
            return '`' . $identifier . '`';
        }

        return '"' . $identifier . '"';
    }

    private function detectDialect(PDO $pdo): string
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        switch (strtolower($driver)) {
            case 'mysql':
                return self::DIALECT_MYSQL;
            case 'pgsql':
                return self::DIALECT_PGSQL;
            default:
                return self::DIALECT_SQLITE;
        }
    }
}
