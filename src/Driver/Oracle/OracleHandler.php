<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle;

use Cycle\Database\Driver\Handler;
use Cycle\Database\Driver\Oracle\Schema\OracleColumn;
use Cycle\Database\Driver\Oracle\Schema\OracleTable;
use Cycle\Database\Exception\SchemaException;
use Cycle\Database\Schema\AbstractColumn;
use Cycle\Database\Schema\AbstractForeignKey;
use Cycle\Database\Schema\AbstractIndex;
use Cycle\Database\Schema\AbstractTable;

/**
 * Works with the tables of the current schema.
 */
class OracleHandler extends Handler
{
    private const INDEX_COLUMNS = <<<'SQL'
        SELECT "i"."INDEX_NAME", "i"."UNIQUENESS", "ic"."COLUMN_NAME"
        FROM "USER_INDEXES" "i"
        JOIN "USER_IND_COLUMNS" "ic" ON "ic"."INDEX_NAME" = "i"."INDEX_NAME"
        WHERE "i"."TABLE_NAME" = ?
        ORDER BY "i"."INDEX_NAME", "ic"."COLUMN_POSITION"
        SQL;

    #[\Override]
    public function getSchema(string $table, ?string $prefix = null): AbstractTable
    {
        return new OracleTable($this->driver, $table, $prefix ?? '');
    }

    #[\Override]
    public function getTableNames(string $prefix = ''): array
    {
        $query = 'SELECT "TABLE_NAME" FROM "USER_TABLES" '
            . 'WHERE "DROPPED" = \'NO\' AND "NESTED" = \'NO\' AND "IOT_TYPE" IS NULL ORDER BY "TABLE_NAME"';

        $tables = [];
        foreach ($this->driver->query($query)->fetchAll(\PDO::FETCH_NUM) as $row) {
            if ($prefix !== '' && !\str_starts_with($row[0], $prefix)) {
                continue;
            }

            $tables[] = $row[0];
        }

        return $tables;
    }

    #[\Override]
    public function hasTable(string $table): bool
    {
        $query = 'SELECT COUNT(*) FROM "USER_TABLES" WHERE "TABLE_NAME" = ? AND "DROPPED" = \'NO\'';

        return (bool) $this->driver->query($query, [$table])->fetchColumn();
    }

    #[\Override]
    public function eraseTable(AbstractTable $table): void
    {
        $this->driver->execute("TRUNCATE TABLE {$this->identify($table)}");
    }

    /**
     * `PURGE` keeps the dropped table out of the recycle bin.
     */
    #[\Override]
    public function dropTable(AbstractTable $table): void
    {
        $this->run("DROP TABLE {$this->identify($table->getInitialName())} PURGE");
    }

    #[\Override]
    public function createTable(AbstractTable $table): void
    {
        parent::createTable($table);

        foreach ($table->getColumns() as $column) {
            \assert($column instanceof OracleColumn);
            $column->getComment() === '' or $this->run($column->commentStatement($this->driver));
        }
    }

    #[\Override]
    public function createColumn(AbstractTable $table, AbstractColumn $column): void
    {
        \assert($column instanceof OracleColumn);

        $this->run("ALTER TABLE {$this->identify($table)} ADD ({$column->sqlStatement($this->driver)})");
        $column->getComment() === '' or $this->run($column->commentStatement($this->driver));
    }

    #[\Override]
    public function alterColumn(AbstractTable $table, AbstractColumn $initial, AbstractColumn $column): void
    {
        if (!$initial instanceof OracleColumn || !$column instanceof OracleColumn) {
            throw new SchemaException('Oracle handler can work only with Oracle columns');
        }

        if ($column->getName() !== $initial->getName()) {
            $this->run(\sprintf(
                'ALTER TABLE %s RENAME COLUMN %s TO %s',
                $this->identify($table),
                $this->identify($initial),
                $this->identify($column),
            ));
        }

        // The enum constraint is recreated with the new set of values.
        foreach ($initial->getConstraints() as $constraint) {
            $this->dropConstrain($table, $constraint);
        }

        if ($column->requiresRebuild($initial)) {
            $this->rebuildColumn($table, $column);
        } else {
            $operations = $column->alterOperations($this->driver, $initial);

            if ($operations['modify'] !== []) {
                $this->run(\sprintf(
                    'ALTER TABLE %s MODIFY (%s)',
                    $this->identify($table),
                    \implode(', ', $operations['modify']),
                ));
            }

            foreach ($operations['add'] as $constraint) {
                $this->run("ALTER TABLE {$this->identify($table)} ADD {$constraint}");
            }
        }

        if ($column->getComment() !== $initial->getComment()) {
            $this->run($column->commentStatement($this->driver));
        }
    }

    /**
     * A unique index without sort directions is made as a unique constraint: only a constraint can be
     * the target of a foreign key. The constraint gets an index of its own; otherwise Oracle backs it with
     * any index over the same columns, such as the primary key in another order, and the index reads back
     * as missing or non-unique.
     *
     * Oracle refuses a second index on the same column list (ORA-01408), such as the index of a foreign
     * key over the primary key columns. It allows one that differs in uniqueness if it is invisible; a
     * unique index over the primary key columns in their order is still refused (ORA-02261).
     */
    #[\Override]
    public function createIndex(AbstractTable $table, AbstractIndex $index): void
    {
        $invisible = $this->hasKeyIndex($table, $index) ? ' INVISIBLE' : '';
        // Named after the table schema: the index keeps the table name it was made with, a renamed one too.
        $tableName = $this->identify($table);
        $indexName = $this->identify($index);

        if (!$index->isUnique() || $index->getSort() !== []) {
            $sorted = [];
            /** @var string $column */
            foreach ($index->getColumns() as $column) {
                /** @var string|null $direction */
                $direction = $index->getSort()[$column] ?? null;
                $sorted[] = $this->identify($column) . (($direction ?? '') === '' ? '' : " {$direction}");
            }

            $unique = $index->isUnique() ? 'UNIQUE ' : '';
            $sorted = \implode(', ', $sorted);
            $this->run("CREATE {$unique}INDEX {$indexName} ON {$tableName} ({$sorted}){$invisible}");
            return;
        }

        $columns = \implode(', ', \array_map($this->identify(...), $index->getColumns()));
        $this->run(
            "ALTER TABLE {$tableName} ADD CONSTRAINT {$indexName} UNIQUE ({$columns}) "
            . "USING INDEX (CREATE UNIQUE INDEX {$indexName} ON {$tableName} ({$columns}){$invisible})",
        );
    }

    /**
     * Index names are unique in the whole schema, so no table is named. An index backing a unique
     * constraint goes with the constraint.
     */
    #[\Override]
    public function dropIndex(AbstractTable $table, AbstractIndex $index): void
    {
        $query = 'SELECT COUNT(*) FROM "USER_CONSTRAINTS" '
            . 'WHERE "TABLE_NAME" = ? AND "CONSTRAINT_NAME" = ? AND "CONSTRAINT_TYPE" = \'U\'';

        if ((int) $this->driver->query($query, [$table->getFullName(), $index->getName()])->fetchColumn() !== 0) {
            $this->run("ALTER TABLE {$this->identify($table)} DROP CONSTRAINT {$this->identify($index)} DROP INDEX");
            return;
        }

        $this->run("DROP INDEX {$this->identify($index)}");
    }

    public function enableForeignKeyConstraints(): void
    {
        $this->switchForeignKeys('ENABLE');
    }

    public function disableForeignKeyConstraints(): void
    {
        $this->switchForeignKeys('DISABLE');
    }

    /**
     * The segment is created with the table: a serializable transaction fails with ORA-08177 on
     * the first insert into a table whose segment creation was deferred.
     */
    #[\Override]
    protected function createStatement(AbstractTable $table): string
    {
        return parent::createStatement($table) . ' SEGMENT CREATION IMMEDIATE';
    }

    #[\Override]
    protected function run(string $statement, array $parameters = []): int
    {
        if ($this->driver instanceof OracleDriver) {
            // DDL may change a primary key
            $this->driver->resetPrimaryKeys();
        }

        return parent::run($statement, $parameters);
    }

    /**
     * Whether the table already has an index of the other uniqueness on the same columns. A descending
     * key is an expression, so it never matches.
     */
    private function hasKeyIndex(AbstractTable $table, AbstractIndex $index): bool
    {
        /** @var string $direction */
        foreach ($index->getSort() as $direction) {
            if (\strtoupper($direction) === 'DESC') {
                return false;
            }
        }

        /** @var list<array{INDEX_NAME: string, UNIQUENESS: string, COLUMN_NAME: string}> $rows */
        $rows = $this->driver->query(self::INDEX_COLUMNS, [$table->getFullName()])->fetchAll(\PDO::FETCH_ASSOC);

        $keys = [];
        foreach ($rows as $row) {
            $keys[$row['INDEX_NAME']]['unique'] = $row['UNIQUENESS'] === 'UNIQUE';
            $keys[$row['INDEX_NAME']]['columns'][] = $row['COLUMN_NAME'];
        }

        foreach ($keys as $key) {
            if ($key['unique'] !== $index->isUnique() && $key['columns'] === $index->getColumns()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Change the type by moving the data to a new column, since MODIFY cannot do it (see
     * {@see OracleColumn::requiresRebuild()}). The column moves to the end of the table. Dropping the old
     * column drops the indexes and foreign keys over it, so the ones in the database are made again.
     */
    private function rebuildColumn(AbstractTable $table, OracleColumn $column): void
    {
        $existing = new OracleTable($this->driver, $table->getFullName(), '');
        $indexes = \array_filter(
            $existing->getIndexes(),
            static fn(AbstractIndex $index): bool => \in_array($column->getName(), $index->getColumns(), true),
        );
        $foreignKeys = \array_filter(
            $existing->getForeignKeys(),
            static fn(AbstractForeignKey $key): bool => \in_array($column->getName(), $key->getColumns(), true),
        );

        $temporary = clone $column;
        $temporary->setName(\substr('tmp_' . $column->getName(), 0, 128));
        $temporary->nullable(true);

        $name = $this->identify($column);
        $temporaryName = $this->identify($temporary);

        $this->run("ALTER TABLE {$this->identify($table)} ADD ({$temporary->sqlStatement($this->driver, false)})");
        $this->run("UPDATE {$this->identify($table)} SET {$temporaryName} = {$name}");
        $this->run("ALTER TABLE {$this->identify($table)} DROP COLUMN {$name}");
        $this->run("ALTER TABLE {$this->identify($table)} RENAME COLUMN {$temporaryName} TO {$name}");

        $column->isNullable() or $this->run("ALTER TABLE {$this->identify($table)} MODIFY ({$name} NOT NULL)");

        foreach ($column->alterOperations($this->driver, $column)['add'] as $constraint) {
            $this->run("ALTER TABLE {$this->identify($table)} ADD {$constraint}");
        }

        foreach ($indexes as $index) {
            $this->createIndex($table, $index);
        }
        foreach ($foreignKeys as $foreignKey) {
            $this->createForeignKey($table, $foreignKey);
        }
    }

    /**
     * @param 'ENABLE'|'DISABLE' $action
     */
    private function switchForeignKeys(string $action): void
    {
        $query = 'SELECT "TABLE_NAME", "CONSTRAINT_NAME" FROM "USER_CONSTRAINTS" WHERE "CONSTRAINT_TYPE" = \'R\'';

        foreach ($this->driver->query($query)->fetchAll() as $row) {
            $this->run(\sprintf(
                'ALTER TABLE %s %s CONSTRAINT %s',
                $this->identify($row['TABLE_NAME']),
                $action,
                $this->identify($row['CONSTRAINT_NAME']),
            ));
        }
    }
}
