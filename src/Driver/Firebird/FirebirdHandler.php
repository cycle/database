<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Firebird;

use Cycle\Database\Driver\Firebird\Schema\FirebirdColumn;
use Cycle\Database\Driver\Firebird\Schema\FirebirdIndex;
use Cycle\Database\Driver\Firebird\Schema\FirebirdTable;
use Cycle\Database\Driver\Handler;
use Cycle\Database\Exception\SchemaException;
use Cycle\Database\Schema\AbstractColumn;
use Cycle\Database\Schema\AbstractForeignKey;
use Cycle\Database\Schema\AbstractIndex;
use Cycle\Database\Schema\AbstractTable;

/**
 * Before any DDL the driver drops its prepared statements: Firebird refuses to change a table that an
 * open statement uses.
 */
class FirebirdHandler extends Handler
{
    /**
     * Characters in a Firebird 4+ identifier.
     */
    private const MAX_NAME_LENGTH = 63;

    /**
     * Foreign keys of any table that reference a key over the given column of the given table.
     */
    private const REFERENCING_KEYS = <<<'SQL'
        SELECT DISTINCT TRIM("c"."RDB$RELATION_NAME") AS "table", TRIM("c"."RDB$CONSTRAINT_NAME") AS "name"
        FROM "RDB$RELATION_CONSTRAINTS" "c"
        JOIN "RDB$REF_CONSTRAINTS" "r" ON "r"."RDB$CONSTRAINT_NAME" = "c"."RDB$CONSTRAINT_NAME"
        JOIN "RDB$RELATION_CONSTRAINTS" "u" ON "u"."RDB$CONSTRAINT_NAME" = "r"."RDB$CONST_NAME_UQ"
        JOIN "RDB$INDEX_SEGMENTS" "s" ON "s"."RDB$INDEX_NAME" = "u"."RDB$INDEX_NAME"
        WHERE "u"."RDB$RELATION_NAME" = ? AND "s"."RDB$FIELD_NAME" = ?
        SQL;

    private const PRIMARY_KEY_NAME = <<<'SQL'
        SELECT TRIM("RDB$CONSTRAINT_NAME") FROM "RDB$RELATION_CONSTRAINTS"
        WHERE "RDB$RELATION_NAME" = ? AND "RDB$CONSTRAINT_TYPE" = 'PRIMARY KEY'
        SQL;

    #[\Override]
    public function getSchema(string $table, ?string $prefix = null): AbstractTable
    {
        return new FirebirdTable($this->driver, $table, $prefix ?? '');
    }

    #[\Override]
    public function getTableNames(string $prefix = ''): array
    {
        $query = 'SELECT TRIM("RDB$RELATION_NAME") FROM "RDB$RELATIONS" '
            . 'WHERE COALESCE("RDB$SYSTEM_FLAG", 0) = 0 AND "RDB$VIEW_BLR" IS NULL AND "RDB$RELATION_TYPE" = 0 '
            . 'ORDER BY "RDB$RELATION_NAME"';

        $tables = [];
        foreach ($this->driver->query($query)->fetchAll(\PDO::FETCH_NUM) as $row) {
            if ($prefix !== '' && !\str_starts_with($row[0], $prefix)) {
                continue;
            }

            $tables[] = $row[0];
        }

        return $tables;
    }

    /**
     * A name longer than Firebird allows names no table: bound as a parameter, it would fail the query.
     */
    #[\Override]
    public function hasTable(string $table): bool
    {
        if (\mb_strlen($table) > self::MAX_NAME_LENGTH) {
            return false;
        }

        $query = 'SELECT COUNT(*) FROM "RDB$RELATIONS" WHERE "RDB$RELATION_NAME" = ? '
            . 'AND COALESCE("RDB$SYSTEM_FLAG", 0) = 0 AND "RDB$VIEW_BLR" IS NULL';

        return (bool) $this->driver->query($query, [$table])->fetchColumn();
    }

    /**
     * Firebird has no `TRUNCATE`.
     */
    #[\Override]
    public function eraseTable(AbstractTable $table): void
    {
        $this->driver->execute("DELETE FROM {$this->identify($table)}");
    }

    /**
     * @throws SchemaException Firebird cannot rename a table.
     */
    #[\Override]
    public function renameTable(string $table, string $name): void
    {
        throw new SchemaException("Firebird cannot rename a table: '{$table}' to '{$name}'.");
    }

    #[\Override]
    public function createTable(AbstractTable $table): void
    {
        parent::createTable($table);

        foreach ($table->getColumns() as $column) {
            \assert($column instanceof FirebirdColumn);
            $column->getComment() === '' or $this->run($column->commentStatement($this->driver));
        }
    }

    #[\Override]
    public function createColumn(AbstractTable $table, AbstractColumn $column): void
    {
        \assert($column instanceof FirebirdColumn);

        $this->run("ALTER TABLE {$this->identify($table)} ADD {$column->sqlStatement($this->driver)}");
        $column->getComment() === '' or $this->run($column->commentStatement($this->driver));
    }

    #[\Override]
    public function dropColumn(AbstractTable $table, AbstractColumn $column): void
    {
        foreach ($column->getConstraints() as $constraint) {
            $this->dropConstrain($table, $constraint);
        }

        $this->run("ALTER TABLE {$this->identify($table)} DROP {$this->identify($column)}");
    }

    /**
     * In a transaction, queries see the column as it was until the transaction commits: a value written after
     * the change is cast to the old type, and a rebuilt column is unknown to them.
     */
    #[\Override]
    public function alterColumn(AbstractTable $table, AbstractColumn $initial, AbstractColumn $column): void
    {
        if (!$initial instanceof FirebirdColumn || !$column instanceof FirebirdColumn) {
            throw new SchemaException('Firebird handler can work only with Firebird columns');
        }

        $column->hasIdentityChange($initial) and throw new SchemaException(\sprintf(
            "Firebird cannot make column '%s' an identity or stop it being one.",
            $initial->getName(),
        ));

        $rebuild = $column->requiresRebuild($initial);
        $copy = $this->driver->getTransactionLevel() === 0;
        $rebuild && !$copy and $this->assertEmpty($table, $initial);

        // The enum constraint is recreated with the new set of values. It goes first: Firebird does not
        // rename a column that a CHECK constraint names.
        foreach ($initial->getConstraints() as $constraint) {
            $this->dropConstrain($table, $constraint);
        }

        if ($column->getName() !== $initial->getName()) {
            $this->run(\sprintf(
                'ALTER TABLE %s ALTER COLUMN %s TO %s',
                $this->identify($table),
                $this->identify($initial),
                $this->identify($column),
            ));
        }

        $alter = function () use ($table, $initial, $column, $rebuild, $copy): void {
            if ($rebuild) {
                $this->rebuildColumn($table, $column, $copy);
                return;
            }

            $operations = $column->alterOperations($this->driver, $initial);

            foreach ($operations['alter'] as $operation) {
                $this->run("ALTER TABLE {$this->identify($table)} {$operation}");
            }

            foreach ($operations['add'] as $constraint) {
                $this->run("ALTER TABLE {$this->identify($table)} ADD {$constraint}");
            }
        };

        $column->hasTypeChange($initial) ? $this->withoutKeys($table, $column, $alter) : $alter();

        // The new column of a rebuild has no comment yet.
        if ($rebuild ? $column->getComment() !== '' : $column->getComment() !== $initial->getComment()) {
            $this->run($column->commentStatement($this->driver));
        }
    }

    /**
     * A unique index is made as a unique constraint: only a primary key or a unique constraint can be the
     * target of a foreign key. Its index takes the name of the constraint. Firebird refuses a second key
     * over the columns of the primary key, so a unique index over them stays a plain index.
     */
    #[\Override]
    public function createIndex(AbstractTable $table, AbstractIndex $index): void
    {
        if (!$index->isUnique() || $this->isPrimaryKey($table, $index->getColumns())) {
            parent::createIndex($table, $index);
            return;
        }

        \assert($index instanceof FirebirdIndex);
        $this->run(\sprintf(
            'ALTER TABLE %s ADD CONSTRAINT %s UNIQUE (%s) USING %sINDEX %s',
            $this->identify($table),
            $this->identify($index),
            \implode(', ', \array_map($this->identify(...), $index->getColumns())),
            $index->isDescending() ? 'DESCENDING ' : '',
            $this->identify($index),
        ));
    }

    /**
     * An index backing a unique constraint goes with the constraint.
     */
    #[\Override]
    public function dropIndex(AbstractTable $table, AbstractIndex $index): void
    {
        $query = 'SELECT COUNT(*) FROM "RDB$RELATION_CONSTRAINTS" '
            . 'WHERE "RDB$RELATION_NAME" = ? AND "RDB$CONSTRAINT_NAME" = ? AND "RDB$CONSTRAINT_TYPE" = \'UNIQUE\'';

        if ((int) $this->driver->query($query, [$table->getFullName(), $index->getName()])->fetchColumn() !== 0) {
            $this->dropConstrain($table, $index->getName());
            return;
        }

        parent::dropIndex($table, $index);
    }

    #[\Override]
    protected function run(string $statement, array $parameters = []): int
    {
        if ($this->driver instanceof FirebirdDriver) {
            // DDL may change a primary key, and an open statement over a table blocks changing it.
            $this->driver->resetPrimaryKeys();
            $this->driver->releaseTables();
        }

        return parent::run($statement, $parameters);
    }

    /**
     * Whether the columns, in any order, are the primary key of the table in the database.
     *
     * @param list<string> $columns
     */
    private function isPrimaryKey(AbstractTable $table, array $columns): bool
    {
        if (!$this->hasTable($table->getFullName())) {
            $primaryKeys = $table->getPrimaryKeys();
        } else {
            $primaryKeys = (new FirebirdTable($this->driver, $table->getFullName(), ''))->getPrimaryKeys();
        }

        \sort($columns);
        \sort($primaryKeys);

        return $columns === $primaryKeys;
    }

    /**
     * Run a type change with the keys over the column out of the way, and make them again afterwards, also
     * when the change fails: Firebird changes no type under an index of a key, and drops the indexes and keys
     * over a column it drops. These are the primary key, the indexes and unique constraints, the foreign keys
     * of the table, and the foreign keys of any table that reference a key over the column.
     *
     * @param \Closure(): void $change
     *
     * @throws SchemaException The column turns into a BLOB, which takes no index.
     */
    private function withoutKeys(AbstractTable $table, FirebirdColumn $column, \Closure $change): void
    {
        $name = $column->getName();
        $existing = new FirebirdTable($this->driver, $table->getFullName(), '');

        $primaryKey = \in_array($name, $existing->getPrimaryKeys(), true) ? $existing->getPrimaryKeys() : [];
        $indexes = \array_filter(
            $existing->getIndexes(),
            static fn(AbstractIndex $index): bool => \in_array($name, $index->getColumns(), true),
        );
        $foreignKeys = \array_filter(
            $existing->getForeignKeys(),
            static fn(AbstractForeignKey $key): bool => \in_array($name, $key->getColumns(), true),
        );
        $referencing = $this->referencingKeys($table, $name, \array_keys($foreignKeys));

        if ($column->isBlob() && ($primaryKey !== [] || $indexes !== [] || $foreignKeys !== [] || $referencing !== [])) {
            throw new SchemaException(\sprintf(
                "Firebird cannot index column '%s' as a BLOB: drop its keys and indexes first.",
                $name,
            ));
        }

        $primaryKeyName = $primaryKey === [] ? null : (string) $this->driver->query(
            self::PRIMARY_KEY_NAME,
            [$table->getFullName()],
        )->fetchColumn();

        foreach ($referencing as [$owner, $key]) {
            $this->dropForeignKey($owner, $key);
        }
        foreach ($foreignKeys as $key) {
            $this->dropForeignKey($table, $key);
        }
        foreach ($indexes as $index) {
            $this->dropIndex($table, $index);
        }
        $primaryKeyName === null or $this->dropConstrain($table, $primaryKeyName);

        try {
            $change();
        } finally {
            $primaryKeyName === null or $this->run(\sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s PRIMARY KEY (%s)',
                $this->identify($table),
                $this->identify($primaryKeyName),
                \implode(', ', \array_map($this->identify(...), $primaryKey)),
            ));
            foreach ($indexes as $index) {
                $this->createIndex($table, $index);
            }
            foreach ($foreignKeys as $key) {
                $this->createForeignKey($table, $key);
            }
            foreach ($referencing as [$owner, $key]) {
                $this->createForeignKey($owner, $key);
            }
        }
    }

    /**
     * Foreign keys of other tables, or of this one but over other columns, that reference a key over the column.
     *
     * @param list<string> $skip Names of the keys already over the column.
     * @return list<array{FirebirdTable, AbstractForeignKey}>
     */
    private function referencingKeys(AbstractTable $table, string $column, array $skip): array
    {
        /** @var list<array{table: string, name: string}> $rows */
        $rows = $this->driver->query(self::REFERENCING_KEYS, [$table->getFullName(), $column])->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $owner = new FirebirdTable($this->driver, $row['table'], '');
            foreach ($owner->getForeignKeys() as $key) {
                if ($key->getName() === $row['name'] && !\in_array($key->getName(), $skip, true)) {
                    $result[] = [$owner, $key];
                }
            }
        }

        return $result;
    }

    /**
     * Refuse a rebuild in a transaction unless the table has no rows this transaction wrote and no rows
     * committed by now. A snapshot transaction does not see the rows committed after it started, but an
     * autonomous one, started now, does. Rows another transaction has not committed yet stay unseen.
     *
     * A SERIALIZABLE transaction is refused without reading the table: it would lock the table and wait for
     * every connection that wrote to it, and an autocommit connection keeps that lock while it stays open.
     *
     * @throws SchemaException
     */
    private function assertEmpty(AbstractTable $table, FirebirdColumn $column): void
    {
        $isolation = "SELECT RDB\$GET_CONTEXT('SYSTEM', 'ISOLATION_LEVEL') FROM RDB\$DATABASE";
        $this->driver->query($isolation)->fetchColumn() === 'CONSISTENCY' and throw new SchemaException(\sprintf(
            "Firebird cannot change the type of column '%s' inside a SERIALIZABLE transaction.",
            $column->getName(),
        ));

        $exists = "EXISTS(SELECT 1 FROM {$this->identify($table)})";
        $hasRows = "EXECUTE BLOCK RETURNS (\"rows\" BOOLEAN) AS BEGIN \"rows\" = {$exists}; "
            . "IF (NOT \"rows\") THEN IN AUTONOMOUS TRANSACTION DO \"rows\" = {$exists}; SUSPEND; END";

        // Truthy rather than `true`: a stringified fetch gives '1'.
        $this->driver->query($hasRows)->fetchColumn() and throw new SchemaException(\sprintf(
            "Firebird cannot change the type of column '%s' inside a transaction while table '%s' has rows.",
            $column->getName(),
            $table->getFullName(),
        ));
    }

    /**
     * Change the type by moving the data to a new column, since `ALTER COLUMN … TYPE` cannot do it (see
     * {@see FirebirdColumn::requiresRebuild()}). The column moves to the end of the table. A copy that fails,
     * on a value the new type does not take, drops the new column again and leaves the old one as it was.
     *
     * DDL takes effect for queries only when its transaction commits: a column added in a transaction takes
     * no data from it, so the copy needs every statement to commit on its own. An empty table has nothing to
     * copy and is rebuilt in a transaction too; until that commits, the queries of the transaction do not
     * know the new column.
     */
    private function rebuildColumn(AbstractTable $table, FirebirdColumn $column, bool $copy): void
    {
        $tableName = $this->identify($table);
        $temporary = clone $column;
        $temporary->setName(\substr('tmp_' . $column->getName(), 0, self::MAX_NAME_LENGTH));
        $temporary->nullable(true);

        $name = $this->identify($column);
        $temporaryName = $this->identify($temporary);

        $this->run("ALTER TABLE {$tableName} ADD {$temporary->sqlStatement($this->driver, false)}");
        try {
            $copy and $this->run("UPDATE {$tableName} SET {$temporaryName} = {$name}");
        } catch (\Throwable $e) {
            try {
                $this->run("ALTER TABLE {$tableName} DROP {$temporaryName}");
            } catch (\Throwable) {
                // The copy error tells why.
            }

            throw $e;
        }
        $this->run("ALTER TABLE {$tableName} DROP {$name}");
        $this->run("ALTER TABLE {$tableName} ALTER COLUMN {$temporaryName} TO {$name}");

        $column->isNullable() or $this->run("ALTER TABLE {$tableName} ALTER COLUMN {$name} SET NOT NULL");

        foreach ($column->alterOperations($this->driver, $column)['add'] as $constraint) {
            $this->run("ALTER TABLE {$tableName} ADD {$constraint}");
        }
    }
}
