<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle\Schema;

use Cycle\Database\Driver\HandlerInterface;
use Cycle\Database\Driver\Oracle\OracleHandler;
use Cycle\Database\Schema\AbstractColumn;
use Cycle\Database\Schema\AbstractForeignKey;
use Cycle\Database\Schema\AbstractIndex;
use Cycle\Database\Schema\AbstractTable;

/**
 * Reads the current schema through the `USER_*` dictionary views.
 */
class OracleTable extends AbstractTable
{
    private const COLUMNS = <<<'SQL'
        SELECT "c"."COLUMN_NAME", "c"."DATA_TYPE", "c"."CHAR_LENGTH", "c"."DATA_PRECISION", "c"."DATA_SCALE",
            "c"."NULLABLE", "c"."DATA_DEFAULT", "c"."IDENTITY_COLUMN", "m"."COMMENTS"
        FROM "USER_TAB_COLUMNS" "c"
        LEFT JOIN "USER_COL_COMMENTS" "m" ON "m"."TABLE_NAME" = "c"."TABLE_NAME" AND "m"."COLUMN_NAME" = "c"."COLUMN_NAME"
        WHERE "c"."TABLE_NAME" = ?
        ORDER BY "c"."COLUMN_ID"
        SQL;

    /**
     * Indexes backing a primary key are part of the key, not table indexes.
     */
    private const INDEXES = <<<'SQL'
        SELECT "i"."INDEX_NAME", "ic"."COLUMN_NAME", "ic"."DESCEND", "i"."UNIQUENESS", "ie"."COLUMN_EXPRESSION"
        FROM "USER_INDEXES" "i"
        JOIN "USER_IND_COLUMNS" "ic" ON "ic"."INDEX_NAME" = "i"."INDEX_NAME"
        LEFT JOIN "USER_IND_EXPRESSIONS" "ie"
            ON "ie"."INDEX_NAME" = "ic"."INDEX_NAME" AND "ie"."COLUMN_POSITION" = "ic"."COLUMN_POSITION"
        WHERE "i"."TABLE_NAME" = ? AND "i"."INDEX_TYPE" <> 'LOB'
            AND NOT EXISTS (
                SELECT 1 FROM "USER_CONSTRAINTS" "c"
                WHERE "c"."TABLE_NAME" = "i"."TABLE_NAME" AND "c"."INDEX_NAME" = "i"."INDEX_NAME"
                    AND "c"."CONSTRAINT_TYPE" = 'P'
            )
        ORDER BY "i"."INDEX_NAME", "ic"."COLUMN_POSITION"
        SQL;

    private const REFERENCES = <<<'SQL'
        SELECT "c"."CONSTRAINT_NAME", "c"."DELETE_RULE", "cc"."COLUMN_NAME",
            "rc"."TABLE_NAME" AS "R_TABLE_NAME", "rcc"."COLUMN_NAME" AS "R_COLUMN_NAME"
        FROM "USER_CONSTRAINTS" "c"
        JOIN "USER_CONS_COLUMNS" "cc" ON "cc"."CONSTRAINT_NAME" = "c"."CONSTRAINT_NAME"
        JOIN "ALL_CONSTRAINTS" "rc" ON "rc"."OWNER" = "c"."R_OWNER" AND "rc"."CONSTRAINT_NAME" = "c"."R_CONSTRAINT_NAME"
        JOIN "ALL_CONS_COLUMNS" "rcc" ON "rcc"."OWNER" = "rc"."OWNER"
            AND "rcc"."CONSTRAINT_NAME" = "rc"."CONSTRAINT_NAME" AND "rcc"."POSITION" = "cc"."POSITION"
        WHERE "c"."TABLE_NAME" = ? AND "c"."CONSTRAINT_TYPE" = 'R'
        ORDER BY "c"."CONSTRAINT_NAME", "cc"."POSITION"
        SQL;
    private const PRIMARY_KEYS = <<<'SQL'
        SELECT "cc"."COLUMN_NAME"
        FROM "USER_CONSTRAINTS" "c"
        JOIN "USER_CONS_COLUMNS" "cc" ON "cc"."CONSTRAINT_NAME" = "c"."CONSTRAINT_NAME"
        WHERE "c"."TABLE_NAME" = ? AND "c"."CONSTRAINT_TYPE" = 'P'
        ORDER BY "cc"."POSITION"
        SQL;

    /**
     * Single-column CHECK constraints, the implicit `IS NOT NULL` ones among them.
     */
    private const CHECKS = <<<'SQL'
        SELECT "c"."CONSTRAINT_NAME", "c"."SEARCH_CONDITION_VC" AS "SEARCH_CONDITION", "cc"."COLUMN_NAME"
        FROM "USER_CONSTRAINTS" "c"
        JOIN "USER_CONS_COLUMNS" "cc" ON "cc"."CONSTRAINT_NAME" = "c"."CONSTRAINT_NAME"
        WHERE "c"."TABLE_NAME" = ? AND "c"."CONSTRAINT_TYPE" = 'C'
            AND (SELECT COUNT(*) FROM "USER_CONS_COLUMNS" "x" WHERE "x"."CONSTRAINT_NAME" = "c"."CONSTRAINT_NAME") = 1
        SQL;

    /**
     * A save that makes foreign keys also fails on one a column rebuild left pending, even when this
     * table has nothing to sync: a {@see \Cycle\Database\Schema\Reflector} makes them in such saves.
     */
    #[\Override]
    public function save(int $operation = HandlerInterface::DO_ALL, bool $reset = true): void
    {
        parent::save($operation, $reset);

        $handler = $this->driver->getSchemaHandler();
        if ($operation & HandlerInterface::CREATE_FOREIGN_KEYS && $handler instanceof OracleHandler) {
            $handler->createPendingForeignKeys();
        }
    }

    #[\Override]
    public function hasForeignKey(array $columns): bool
    {
        $this->alignForeignKeys($columns);

        return parent::hasForeignKey($columns);
    }

    #[\Override]
    public function dropForeignKey(array $columns): self
    {
        $this->alignForeignKeys($columns);

        return parent::dropForeignKey($columns);
    }

    #[\Override]
    protected function fetchColumns(): array
    {
        $checks = $this->fetchCheckConstraints();

        $result = [];
        foreach ($this->driver->query(self::COLUMNS, [$this->getFullName()])->fetchAll() as $schema) {
            $result[] = OracleColumn::createInstance(
                $this->getFullName(),
                $schema,
                $this->driver,
                $checks[$schema['COLUMN_NAME']] ?? [],
            );
        }

        return $result;
    }

    #[\Override]
    protected function fetchIndexes(): array
    {
        $indexes = [];
        foreach ($this->driver->query(self::INDEXES, [$this->getFullName()]) as $row) {
            $indexes[$row['INDEX_NAME']][] = $row;
        }

        $result = [];
        foreach ($indexes as $schema) {
            $result[] = OracleIndex::createInstance($this->getFullName(), $schema);
        }

        return $result;
    }

    #[\Override]
    protected function fetchReferences(): array
    {
        $references = [];
        foreach ($this->driver->query(self::REFERENCES, [$this->getFullName()]) as $row) {
            $name = $row['CONSTRAINT_NAME'];
            $references[$name] ??= [
                'CONSTRAINT_NAME' => $name,
                'DELETE_RULE' => $row['DELETE_RULE'],
                'COLUMNS' => [],
                'R_TABLE_NAME' => $row['R_TABLE_NAME'],
                'R_COLUMNS' => [],
            ];
            $references[$name]['COLUMNS'][] = $row['COLUMN_NAME'];
            $references[$name]['R_COLUMNS'][] = $row['R_COLUMN_NAME'];
        }

        $result = [];
        foreach ($references as $schema) {
            $result[] = OracleForeignKey::createInstance($this->getFullName(), $this->getPrefix(), $schema);
        }

        return $result;
    }

    #[\Override]
    protected function fetchPrimaryKeys(): array
    {
        $result = [];
        foreach ($this->driver->query(self::PRIMARY_KEYS, [$this->getFullName()]) as $row) {
            $result[] = $row['COLUMN_NAME'];
        }

        return $result;
    }

    #[\Override]
    protected function createColumn(string $name): AbstractColumn
    {
        return new OracleColumn($this->getFullName(), $name, $this->driver->getTimezone());
    }

    #[\Override]
    protected function createIndex(string $name): AbstractIndex
    {
        return new OracleIndex($this->getFullName(), $name);
    }

    #[\Override]
    protected function createForeign(string $name): AbstractForeignKey
    {
        return new OracleForeignKey($this->getFullName(), $this->getPrefix(), $name);
    }

    /**
     * Oracle stores the columns of a foreign key in the order of the referenced key. A key whose name
     * gives no single declared order (a hashed or custom name, see {@see OracleForeignKey::createInstance()})
     * over the same columns in another order is the declared one read back, unless a key matches exactly.
     * Keys declared in memory keep their order: two of them over the same columns are different keys. Of
     * several such keys read back over one set of columns, the first by name is taken.
     */
    private function alignForeignKeys(array $columns): void
    {
        if ($this->initial->hasForeignKey($columns)) {
            return;
        }

        $sorted = $columns;
        \sort($sorted, \SORT_STRING);

        foreach ($this->initial->getForeignKeys() as $name => $foreignKey) {
            \assert($foreignKey instanceof OracleForeignKey);
            $stored = $foreignKey->getColumns();
            \sort($stored, \SORT_STRING);
            if (!$foreignKey->hasStoredOrder() || $stored !== $sorted) {
                continue;
            }

            $foreignKey->alignColumns($columns);

            $current = $this->current->getForeignKeys()[$name] ?? null;
            if ($current instanceof OracleForeignKey && $current->hasStoredOrder()) {
                $current->alignColumns($columns);
            }

            return;
        }
    }

    /**
     * Single-column CHECK constraints by column.
     *
     * @return array<string, list<array{CONSTRAINT_NAME: string, SEARCH_CONDITION: string}>>
     */
    private function fetchCheckConstraints(): array
    {
        $result = [];
        foreach ($this->driver->query(self::CHECKS, [$this->getFullName()]) as $row) {
            $result[$row['COLUMN_NAME']][] = [
                'CONSTRAINT_NAME' => $row['CONSTRAINT_NAME'],
                'SEARCH_CONDITION' => (string) $row['SEARCH_CONDITION'],
            ];
        }

        return $result;
    }
}
