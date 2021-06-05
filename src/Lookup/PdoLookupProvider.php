<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Lookup;

use InvalidArgumentException;
use PDO;
use PDOException;
use Vendor\StreamEtl\Contract\LookupProviderInterface;
use Vendor\StreamEtl\Exception\ExtractionException;

final class PdoLookupProvider implements LookupProviderInterface
{
    private PDO $pdo;

    private string $table;

    private string $keyColumn;

    /** @var string[] */
    private array $selectColumns;

    /**
     * @param string[] $selectColumns
     */
    public function __construct(
        PDO $pdo,
        string $table,
        string $keyColumn = 'id',
        array $selectColumns = []
    ) {
        $this->assertValidIdentifier($table);
        $this->assertValidIdentifier($keyColumn);

        foreach ($selectColumns as $column) {
            $this->assertValidIdentifier($column);
        }

        $this->pdo = $pdo;
        $this->table = $table;
        $this->keyColumn = $keyColumn;
        $this->selectColumns = $selectColumns;
    }

    /**
     * @param array<int, int|string> $keys
     * @return array<int|string, array<string, mixed>>
     */
    public function fetchByKeys(array $keys): array
    {
        $uniqueKeys = array_values(array_unique($keys));
        if ($uniqueKeys === []) {
            return [];
        }

        $columns = $this->selectColumns === []
            ? '*'
            : implode(', ', array_unique(array_merge([$this->keyColumn], $this->selectColumns)));

        $placeholders = implode(', ', array_fill(0, count($uniqueKeys), '?'));
        $sql = sprintf(
            'SELECT %s FROM %s WHERE %s IN (%s)',
            $columns,
            $this->table,
            $this->keyColumn,
            $placeholders
        );

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($uniqueKeys);

            $indexed = [];
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                /** @var array<string, mixed> $row */
                if (isset($row[$this->keyColumn]) && (is_int($row[$this->keyColumn]) || is_string($row[$this->keyColumn]))) {
                    $indexed[$row[$this->keyColumn]] = $row;
                }
            }

            return $indexed;
        } catch (PDOException $e) {
            throw new ExtractionException(
                sprintf('Batch lookup failed on table "%s": %s', $this->table, $e->getMessage()),
                (int) $e->getCode(),
                $e
            );
        }
    }

    private function assertValidIdentifier(string $identifier): void
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $identifier) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid SQL identifier: "%s".', $identifier));
        }
    }
}
