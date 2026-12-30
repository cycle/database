<?php

/**
 * This file is part of Cycle ORM package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\MySQL;

use Cycle\Database\Driver\Handler;
use Cycle\Database\Driver\MySQL\Exception\MySQLException;
use Cycle\Database\Driver\MySQL\Schema\MySQLTable;
use Cycle\Database\Exception\HandlerException;
use Cycle\Database\Exception\SchemaException;
use Cycle\Database\Schema\AbstractColumn;
use Cycle\Database\Schema\AbstractForeignKey;
use Cycle\Database\Schema\AbstractIndex;
use Cycle\Database\Schema\AbstractTable;
use Cycle\Database\Schema\ComparatorInterface;

class MySQLHandler extends Handler
{
    /**
     * A column can't be changed because of a foreign key over it: ER_FK_COLUMN_CANNOT_CHANGE and, on MySQL 8,
     * ER_FK_INCOMPATIBLE_COLUMNS.
     */
    private const FOREIGN_KEY_ERRNOS = [1832, 3780];

    /**
     * @psalm-param non-empty-string $table
     */
    public function getSchema(string $table, ?string $prefix = null): AbstractTable
    {
        return new MySQLTable($this->driver, $table, $prefix ?? '');
    }

    public function getTableNames(string $prefix = ''): array
    {
        $result = [];
        foreach ($this->driver->query('SHOW TABLES')->fetchAll(\PDO::FETCH_NUM) as $row) {
            if ($prefix !== '' && !\str_starts_with($row[0], $prefix)) {
                continue;
            }

            $result[] = $row[0];
        }

        return $result;
    }

    /**
     * @psalm-param non-empty-string $table
     */
    public function hasTable(string $table): bool
    {
        $query = 'SELECT COUNT(*) FROM `information_schema`.`tables` WHERE `table_schema` = ? AND `table_name` = ?';

        return (bool) $this->driver->query(
            $query,
            [$this->driver->getSource(), $table],
        )->fetchColumn();
    }

    public function eraseTable(AbstractTable $table): void
    {
        $this->driver->execute(
            "TRUNCATE TABLE {$this->driver->identifier($table->getFullName())}",
        );
    }

    #[\Override]
    public function createTable(AbstractTable $table): void
    {
        $this->run($this->createStatement($table));

        $inline = $this->autoIncrementIndexes($table);
        foreach ($table->getIndexes() as $index) {
            if (!\in_array($index, $inline, true)) {
                $this->createIndex($table, $index);
            }
        }
    }

    public function alterColumn(
        AbstractTable $table,
        AbstractColumn $initial,
        AbstractColumn $column,
    ): void {
        $this->run(
            "ALTER TABLE {$this->identify($table)}
                    CHANGE {$this->identify($initial)} {$column->sqlStatement($this->driver)}",
        );
    }

    public function dropIndex(AbstractTable $table, AbstractIndex $index): void
    {
        $this->run(
            "DROP INDEX {$this->identify($index)} ON {$this->identify($table)}",
        );
    }

    public function alterIndex(AbstractTable $table, AbstractIndex $initial, AbstractIndex $index): void
    {
        $this->run(
            "ALTER TABLE {$this->identify($table)}
                    DROP INDEX  {$this->identify($initial)},
                    ADD {$index->sqlStatement($this->driver, false)}",
        );
    }

    public function dropForeignKey(AbstractTable $table, AbstractForeignKey $foreignKey): void
    {
        $this->run(
            "ALTER TABLE {$this->identify($table)} DROP FOREIGN KEY {$this->identify($foreignKey)}",
        );
    }

    public function enableForeignKeyConstraints(): void
    {
        $this->run('SET FOREIGN_KEY_CHECKS=1;');
    }

    public function disableForeignKeyConstraints(): void
    {
        $this->run('SET FOREIGN_KEY_CHECKS=0;');
    }

    #[\Override]
    public function syncTable(AbstractTable $table, int $operation = self::DO_ALL): void
    {
        // DDL in MySQL is not transactional, so a missing key fails the change before anything is renamed or dropped.
        // A changed primary key is rejected by the parent with its own message.
        $comparator = $table->getComparator();
        $comparator->isPrimaryChanged()
            or $this->keyIndexes($table, $comparator->addedColumns(), $comparator->addedIndexes());

        parent::syncTable($table, $operation);
    }

    /**
     * Get statement needed to create table.
     *
     * @throws SchemaException
     */
    protected function createStatement(AbstractTable $table): string
    {
        $table instanceof MySQLTable or throw new SchemaException('MySQLHandler can process only MySQL tables');

        $statement = parent::createStatement($table);

        // MySQL rejects an AUTO_INCREMENT column without a key, so an index created after the table is too late.
        $indexes = \array_map(
            fn(AbstractIndex $index): string => $index->sqlStatement($this->getDriver(), false),
            $this->autoIncrementIndexes($table),
        );
        if ($indexes !== []) {
            // The parent statement ends with "\n)".
            $statement = \substr($statement, 0, -2) . ",\n    " . \implode(",\n    ", $indexes) . "\n)";
        }

        return $statement . " ENGINE {$table->getEngine()}";
    }

    #[\Override]
    protected function executeChanges(AbstractTable $table, int $operation, ComparatorInterface $comparator): void
    {
        $create = ($operation & self::CREATE_COLUMNS) !== 0;
        $alter = ($operation & self::ALTER_COLUMNS) !== 0;
        // The key added with a new AUTO_INCREMENT column refers to a renamed column by its new name.
        $alterFirst = $create && $alter && $this->keyCoversRenamedColumn($table, $comparator);

        $this->dropConstrains($table, $operation, $comparator);
        $create && !$alterFirst and $this->createColumns($table, $comparator);
        $alter and $this->alterColumns($table, $comparator, $operation);
        $alterFirst and $this->createColumns($table, $comparator);
        $this->setConstrains($table, $operation, $comparator);
    }

    /**
     * Which changes a foreign key allows depends on the server, its version and sql_mode, so every column is changed
     * with the keys in place first. Only the columns the server refuses are changed together with their keys.
     */
    #[\Override]
    protected function alterColumns(
        AbstractTable $table,
        ComparatorInterface $comparator,
        int $operation = self::DO_ALL,
    ): void {
        $refused = [];
        $foreignKeys = [];
        /** @var array{AbstractColumn, AbstractColumn} $pair */
        foreach ($comparator->alteredColumns() as $pair) {
            [$current, $initial] = $pair;

            $this->assertValid($current);
            try {
                $this->alterColumn($table, $initial, $current);
            } catch (HandlerException $e) {
                $keys = self::isForeignKeyError($e)
                    ? $this->existingForeignKeys($table, $comparator, $current, $operation)
                    : [];
                $keys === [] and throw $e;

                $refused[] = $pair;
                $foreignKeys += $keys;
            }
        }

        $refused === [] or $this->alterColumnsWithForeignKeys($table, $refused, $foreignKeys);
    }

    #[\Override]
    protected function createColumns(AbstractTable $table, ComparatorInterface $comparator): void
    {
        $columns = $comparator->addedColumns();
        $indexes = $this->keyIndexes($table, $columns, $comparator->addedIndexes());
        if ($indexes === []) {
            parent::createColumns($table, $comparator);
            return;
        }

        // MySQL rejects an AUTO_INCREMENT column without a key, and the key may cover other new columns,
        // so the columns and the key are added in one statement.
        $parts = [];
        foreach ($columns as $column) {
            $this->assertValid($column);
            $parts[] = "ADD COLUMN {$column->sqlStatement($this->getDriver())}";
        }
        foreach ($indexes as $index) {
            $parts[] = "ADD {$index->sqlStatement($this->getDriver(), false)}";
        }

        $this->run("ALTER TABLE {$this->identify($table)} " . \implode(', ', $parts));
    }

    #[\Override]
    protected function createIndexes(AbstractTable $table, ComparatorInterface $comparator): void
    {
        $created = $this->keyIndexes($table, $comparator->addedColumns(), $comparator->addedIndexes());
        foreach ($comparator->addedIndexes() as $index) {
            if (!\in_array($index, $created, true)) {
                $this->createIndex($table, $index);
            }
        }
    }

    /**
     * Indexes that give AUTO_INCREMENT columns of the table the key MySQL requires.
     *
     * @return list<AbstractIndex>
     *
     * @throws SchemaException When such a column has no key.
     */
    protected function autoIncrementIndexes(AbstractTable $table): array
    {
        return $this->keyIndexes($table, $table->getColumns(), $table->getIndexes());
    }

    /**
     * @throws MySQLException
     */
    protected function assertValid(AbstractColumn $column): void
    {
        if (
            $column->getDefaultValue() !== null
            && \in_array(
                $column->getAbstractType(),
                ['text', 'tinyText', 'longText', 'blob', 'tinyBlob', 'longBlob', 'json'],
            )
        ) {
            throw new MySQLException(
                "Column {$column} of type text/blob/json can not have non empty default value",
            );
        }
    }

    private static function isForeignKeyError(HandlerException $e): bool
    {
        $error = $e->getPrevious()?->getPrevious();

        return $error instanceof \PDOException
            && \in_array((int) ($error->errorInfo[1] ?? 0), self::FOREIGN_KEY_ERRNOS, true);
    }

    /**
     * Change the columns and re-create the foreign keys over them.
     *
     * DDL in MySQL is not transactional, but a single ALTER TABLE is applied as a whole or not at all. MySQL can't drop
     * and add a key of the same name in one statement, so the keys are added under a temporary name with the change
     * and get their own name back after it. When the change or a key fails, the columns and the keys stay as they were.
     *
     * @param non-empty-list<array{AbstractColumn, AbstractColumn}> $columns Pairs of current and initial state.
     * @param array<string, AbstractForeignKey> $foreignKeys
     */
    private function alterColumnsWithForeignKeys(AbstractTable $table, array $columns, array $foreignKeys): void
    {
        $driver = $this->getDriver();
        $drop = $change = $add = $rename = [];
        foreach ($foreignKeys as $name => $foreign) {
            $temporary = (clone $foreign)->setName('fk_' . \hash('xxh128', "{$table->getFullName()}.{$name}"));

            $drop[] = "DROP FOREIGN KEY {$this->identify($foreign)}";
            $add[] = "ADD {$temporary->sqlStatement($driver)}";
            $rename[] = "DROP FOREIGN KEY {$this->identify($temporary)}";
            $rename[] = "ADD {$foreign->sqlStatement($driver)}";
        }
        foreach ($columns as [$current, $initial]) {
            $change[] = "CHANGE {$this->identify($initial)} {$current->sqlStatement($driver)}";
        }

        $this->run("ALTER TABLE {$this->identify($table)} " . \implode(', ', [...$drop, ...$change, ...$add]));
        $this->run("ALTER TABLE {$this->identify($table)} " . \implode(', ', $rename));
    }

    /**
     * Foreign keys over the column that are in the database, by their name there. A key added by the same sync is
     * created after the columns are altered. An altered one has its initial name until then, and its initial definition
     * as well unless the sync alters foreign keys.
     *
     * @return array<string, AbstractForeignKey>
     */
    private function existingForeignKeys(
        AbstractTable $table,
        ComparatorInterface $comparator,
        AbstractColumn $column,
        int $operation,
    ): array {
        $added = $comparator->addedForeignKeys();
        $initials = [];
        /** @var array{AbstractForeignKey, AbstractForeignKey} $pair */
        foreach ($comparator->alteredForeignKeys() as $pair) {
            $initials[$pair[0]->getName()] = $pair[1];
        }

        $result = [];
        foreach ($table->getForeignKeys() as $foreign) {
            if (!\in_array($column->getName(), $foreign->getColumns(), true) || \in_array($foreign, $added, true)) {
                continue;
            }

            $initial = $initials[$foreign->getName()] ?? $foreign;
            $result[$initial->getName()] = $operation & self::ALTER_FOREIGN_KEYS
                ? (clone $foreign)->setName($initial->getName())
                : $initial;
        }

        return $result;
    }

    /**
     * Indexes that give the AUTO_INCREMENT columns among the given ones the key MySQL requires.
     *
     * InnoDB and MEMORY require such a column to be the first column of some key; other engines, such as MyISAM,
     * Aria and BLACKHOLE, also accept it further in a key.
     *
     * @param AbstractColumn[] $columns
     * @param AbstractIndex[] $indexes
     *
     * @return list<AbstractIndex>
     *
     * @throws SchemaException When such a column has no key.
     */
    private function keyIndexes(AbstractTable $table, array $columns, array $indexes): array
    {
        $anyPosition = $table instanceof MySQLTable
            && !\in_array(\strtolower($table->getEngine()), ['innodb', 'memory', 'heap'], true);
        $covers = static fn(array $keyColumns, string $name): bool => $anyPosition
            ? \in_array($name, $keyColumns, true)
            : ($keyColumns[0] ?? null) === $name;

        $primaryKeys = $table->getPrimaryKeys();
        $result = [];
        foreach ($columns as $column) {
            if (
                ($column->getAttributes()['autoIncrement'] ?? false) !== true
                || ($primaryKeys[0] ?? null) === $column->getName()
            ) {
                continue;
            }

            $found = $covers($primaryKeys, $column->getName());
            foreach ($indexes as $index) {
                if ($covers($index->getColumns(), $column->getName())) {
                    $found = true;
                    \in_array($index, $result, true) or $result[] = $index;
                }
            }

            $found or throw new SchemaException(\sprintf(
                $anyPosition
                    ? 'AUTO_INCREMENT column `%s` of table `%s` must be in the primary key or in an index'
                    : 'AUTO_INCREMENT column `%s` of table `%s` must be the first column of the primary key or of an index',
                $column->getName(),
                $table->getFullName(),
            ));
        }

        return $result;
    }

    /**
     * Whether a key added with a new AUTO_INCREMENT column covers a column renamed in the same change.
     */
    private function keyCoversRenamedColumn(AbstractTable $table, ComparatorInterface $comparator): bool
    {
        $renamed = [];
        /** @var array{AbstractColumn, AbstractColumn} $pair */
        foreach ($comparator->alteredColumns() as $pair) {
            [$current, $initial] = $pair;
            $current->getName() === $initial->getName() or $renamed[] = $current->getName();
        }

        if ($renamed === []) {
            return false;
        }

        foreach ($this->keyIndexes($table, $comparator->addedColumns(), $comparator->addedIndexes()) as $index) {
            if (\array_intersect($index->getColumns(), $renamed) !== []) {
                return true;
            }
        }

        return false;
    }
}
