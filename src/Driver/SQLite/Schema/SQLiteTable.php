<?php

/**
 * This file is part of Cycle ORM package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\SQLite\Schema;

use Cycle\Database\Schema\AbstractColumn;
use Cycle\Database\Schema\AbstractForeignKey;
use Cycle\Database\Schema\AbstractIndex;
use Cycle\Database\Schema\AbstractTable;

class SQLiteTable extends AbstractTable
{
    /**
     * Memoized `PRAGMA TABLE_INFO` result. It is requested by {@see fetchColumns()} and
     * {@see fetchPrimaryKeys()}, and the latter is called more than once per introspection.
     */
    private ?array $tableInfo = null;

    #[\Override]
    protected function resetIntrospectionCache(): void
    {
        $this->tableInfo = null;
    }

    #[\Override]
    protected function fetchColumns(): array
    {
        // PRAGMA TABLE_INFO does not report CHECK constraints, so the enum values are parsed from the table SQL.
        $definition = $this->driver->query(
            "SELECT sql FROM sqlite_master WHERE type = 'table' and name = ?",
            [$this->getFullName()],
        )->fetchColumn();

        $result = [];
        foreach ($this->columnSchemas(['table' => $definition]) as $schema) {
            //Making new column instance
            $result[] = SQLiteColumn::createInstance(
                $this->getFullName(),
                $schema + [
                    'quoted'     => $this->driver->quote($schema['name']),
                    'identifier' => $this->driver->identifier($schema['name']),
                ],
                $this->driver->getTimezone(),
            );
        }

        return $result;
    }

    #[\Override]
    protected function fetchIndexes(): array
    {
        $primaryKeys = $this->fetchPrimaryKeys();
        $query = "PRAGMA index_list({$this->driver->quote($this->getFullName())})";

        $result = [];
        foreach ($this->driver->query($query) as $schema) {
            $index = SQLiteIndex::createInstance(
                $this->getFullName(),
                $schema,
                // 3+ format
                $this->driver->query(
                    "PRAGMA INDEX_XINFO({$this->driver->quote($schema['name'])})",
                )->fetchAll(),
                // legacy format
                $this->driver->query(
                    "PRAGMA INDEX_INFO({$this->driver->quote($schema['name'])})",
                )->fetchAll(),
            );

            if ($index->getColumns() === $primaryKeys) {
                // skip auto-generated index
                continue;
            }

            //Index schema and all related columns
            $result[] = $index;
        }

        return $result;
    }

    #[\Override]
    protected function fetchReferences(): array
    {
        $query = "PRAGMA foreign_key_list({$this->driver->quote($this->getFullName())})";

        // join keys together
        $fks = [];
        $columns = [];
        $foreign = [];
        /** @var array{id: int, from: string, to: string, ...<string, mixed>} $schema */
        foreach ($this->driver->query($query) as $schema) {
            if (!isset($fks[$schema['id']])) {
                $fks[$schema['id']] = $schema;
            }
            $columns[$schema['id']][] = $schema['from'];
            $foreign[$schema['id']][] = $schema['to'];
        }

        $result = [];
        foreach ($fks as $name => $schema) {
            $schema['from'] = $columns[$name];
            $schema['to'] = $foreign[$name];
            $result[] = SQLiteForeignKey::createInstance(
                $this->getFullName(),
                $this->getPrefix(),
                $schema,
            );
        }

        return $result;
    }

    /**
     * Fetching primary keys from table.
     */
    #[\Override]
    protected function fetchPrimaryKeys(): array
    {
        $primaryKeys = [];
        foreach ($this->columnSchemas() as $column) {
            if (!empty($column['pk'])) {
                $primaryKeys[] = $column['name'];
            }
        }

        return $primaryKeys;
    }

    #[\Override]
    protected function createColumn(string $name): AbstractColumn
    {
        return new SQLiteColumn($this->getFullName(), $name, $this->driver->getTimezone());
    }

    #[\Override]
    protected function createIndex(string $name): AbstractIndex
    {
        return new SQLiteIndex($this->getFullName(), $name);
    }

    #[\Override]
    protected function createForeign(string $name): AbstractForeignKey
    {
        return new SQLiteForeignKey($this->getFullName(), $this->getPrefix(), $name);
    }

    /**
     * @param array $include Include following parameters into each line.
     */
    private function columnSchemas(array $include = []): array
    {
        $this->tableInfo ??= $this->driver->query(
            'PRAGMA TABLE_INFO(' . $this->driver->quote($this->getFullName()) . ')',
        )->fetchAll();

        if ($include === []) {
            return $this->tableInfo;
        }

        $result = [];

        foreach ($this->tableInfo as $column) {
            $result[] = $column + $include;
        }

        return $result;
    }
}
