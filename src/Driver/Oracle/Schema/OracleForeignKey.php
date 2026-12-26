<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle\Schema;

use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Schema\AbstractForeignKey;
use Cycle\Database\Schema\AbstractTable;

/**
 * Oracle has no `ON UPDATE` and knows only `CASCADE` and `SET NULL` for `ON DELETE`. Any other rule is
 * kept as the default `NO ACTION`, the way the database reports it.
 */
class OracleForeignKey extends AbstractForeignKey
{
    private const SET_NULL = 'SET NULL';

    /**
     * Read from the dictionary and not aligned yet: the columns may be in the order of the referenced key.
     */
    private bool $storedOrder = false;

    /**
     * @param array{
     *     CONSTRAINT_NAME: string,
     *     DELETE_RULE: string,
     *     COLUMNS: list<non-empty-string>,
     *     R_TABLE_NAME: string,
     *     R_COLUMNS: list<string>,
     * } $schema
     */
    public static function createInstance(string $table, string $tablePrefix, array $schema): self
    {
        $foreign = new self($table, $tablePrefix, $schema['CONSTRAINT_NAME']);

        $foreign->columns = $schema['COLUMNS'];
        $foreign->foreignTable = $schema['R_TABLE_NAME'];
        $foreign->foreignKeys = $schema['R_COLUMNS'];
        $foreign->deleteRule = self::normalizeRule($schema['DELETE_RULE']);

        $prefix = $table . '_foreign_';
        $declared = \str_starts_with($foreign->name, $prefix)
            ? self::declaredOrders(\substr($foreign->name, \strlen($prefix)), $schema['COLUMNS'])
            : [];
        \count($declared) === 1
            ? $foreign->alignColumns($declared[0])
            : $foreign->storedOrder = true;

        return $foreign;
    }

    /**
     * Reorders the columns to the given ones, keeping each column paired with its referenced column.
     *
     * @internal
     *
     * @param array $columns The same columns in another order.
     */
    public function alignColumns(array $columns): void
    {
        $pairs = \array_combine($this->columns, $this->foreignKeys);

        $this->columns = $columns;
        $this->storedOrder = false;
        $this->foreignKeys = \array_map(static fn(string $column): mixed => $pairs[$column], $columns);
    }

    /**
     * @internal
     */
    public function hasStoredOrder(): bool
    {
        return $this->storedOrder;
    }

    #[\Override]
    public function onDelete(string $rule = self::NO_ACTION): self
    {
        $this->deleteRule = self::normalizeRule($rule);

        return $this;
    }

    #[\Override]
    public function onUpdate(string $rule = self::NO_ACTION): self
    {
        return $this;
    }

    #[\Override]
    public function sqlStatement(DriverInterface $driver): string
    {
        $statement = [
            'CONSTRAINT',
            $driver->identifier($this->name),
            'FOREIGN KEY',
            '(' . $this->packColumns($driver, $this->columns) . ')',
            'REFERENCES ' . $driver->identifier($this->foreignTable),
            '(' . $this->packColumns($driver, $this->foreignKeys) . ')',
        ];

        $this->deleteRule === self::NO_ACTION or $statement[] = "ON DELETE {$this->deleteRule}";

        return \implode(' ', $statement);
    }

    /**
     * Reads the declared column order back from a name made by {@see AbstractTable::createIdentifier()}:
     * the columns joined with `_`, then a {@see \uniqid()} suffix. Only a single reading is trusted, as
     * columns such as `a` and `a_a` give the same name in either order. The order read is final: a key
     * found this way is not aligned to another order later.
     *
     * @param string $name The name without the table and type prefix.
     * @param array<non-empty-string> $columns Columns not matched yet.
     *
     * @return list<list<string>> Every order of the columns the name can be read as.
     */
    private static function declaredOrders(string $name, array $columns): array
    {
        if ($columns === []) {
            return \preg_match('/^[0-9a-f]{13}$/D', $name) === 1 ? [[]] : [];
        }

        $orders = [];
        foreach ($columns as $i => $column) {
            $part = AbstractTable::sanitizeColumnExpression($column) . '_';
            if (!\str_starts_with($name, $part)) {
                continue;
            }

            $rest = $columns;
            unset($rest[$i]);
            foreach (self::declaredOrders(\substr($name, \strlen($part)), $rest) as $order) {
                $orders[] = [$column, ...$order];
            }
        }

        return $orders;
    }

    private static function normalizeRule(string $rule): string
    {
        $rule = \strtoupper($rule);

        return $rule === self::CASCADE || $rule === self::SET_NULL ? $rule : self::NO_ACTION;
    }
}
