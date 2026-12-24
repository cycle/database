<?php

/**
 * This file is part of Cycle ORM package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Postgres\Schema;

use Cycle\Database\Driver\HandlerInterface;
use Cycle\Database\Driver\Postgres\PostgresDriver;
use Cycle\Database\Schema\AbstractColumn;
use Cycle\Database\Schema\AbstractForeignKey;
use Cycle\Database\Schema\AbstractIndex;
use Cycle\Database\Schema\AbstractTable;

/**
 * @property PostgresDriver $driver
 *
 * @method PostgresColumn[] getColumns()
 */
class PostgresTable extends AbstractTable
{
    /**
     * Memoized result of the index introspection query, shared between {@see fetchIndexes()}
     * and {@see fetchPrimaryKeys()}.
     */
    private ?array $indexRows = null;

    /**
     * Sequence object name usually defined only for primary keys and required by ORM to correctly
     * resolve inserted row id.
     */
    private ?string $primarySequence = null;

    /**
     * Sequence object name usually defined only for primary keys and required by ORM to correctly
     * resolve inserted row id.
     *
     * The name is in the `regclass` text form of the connection: quoted where needed and qualified
     * with a schema outside the `search_path`, so it can be passed to `currval()` as is.
     * Null when the primary key is composite or its column takes no value from a sequence, and for
     * a partition whose identity column is inherited: the sequence belongs to the partitioned table.
     */
    public function getSequence(): ?string
    {
        return $this->primarySequence;
    }

    #[\Override]
    public function getName(): string
    {
        return $this->removeSchemaFromTableName($this->getFullName());
    }

    /**
     * SQLServer will reload schemas after successful save.
     */
    #[\Override]
    public function save(int $operation = HandlerInterface::DO_ALL, bool $reset = true): void
    {
        parent::save($operation, $reset);

        if ($reset) {
            foreach ($this->fetchColumns() as $column) {
                $currentColumn = $this->current->findColumn($column->getName());
                if ($currentColumn !== null && $column->compare($currentColumn)) {
                    //Ensure constrained columns
                    $this->current->registerColumn($column);
                }
            }
        }
    }

    #[\Override]
    public function getDependencies(): array
    {
        $tables = [];
        foreach ($this->current->getForeignKeys() as $foreignKey) {
            [$tableSchema, $tableName] = $this->driver->parseSchemaAndTable($foreignKey->getForeignTable());
            $tables[] = $tableSchema . '.' . $tableName;
        }

        return $tables;
    }

    #[\Override]
    protected function resetIntrospectionCache(): void
    {
        $this->indexRows = null;
    }

    #[\Override]
    protected function fetchColumns(): array
    {
        [$tableSchema, $tableName] = $this->driver->parseSchemaAndTable($this->getFullName());

        if ($this->prefetch !== null) {
            $schemas = $this->prefetch->data['columns'];
            $primaryKeys = $this->prefetch->data['primaryKeys'];
            $checkConstraints = $this->prefetch->data['checkConstraints'];
            $enumValues = $this->prefetch->data['enumValues'];
        } else {
            // The identity sequence comes from pg_depend: pg_get_serial_sequence() fails on a schema without USAGE.
            $query = $this->driver->query(
                'SELECT columns.*, pg_type.*, pg_description.description,
                       identity_sequence.objid::regclass::text AS identity_sequence
                   FROM information_schema.columns
                   JOIN pg_catalog.pg_type
                       ON (pg_type.typname = columns.udt_name)
                   JOIN pg_catalog.pg_statio_all_tables
	                   ON (pg_statio_all_tables.relname = columns.table_name
	                   AND pg_statio_all_tables.schemaname = columns.table_schema)
                   LEFT JOIN pg_catalog.pg_description
	                   ON (pg_description.objoid = pg_statio_all_tables.relid
	                   AND pg_description.objsubid = columns.ordinal_position)
                   LEFT JOIN pg_catalog.pg_depend AS identity_sequence
                       ON (identity_sequence.refobjid = pg_statio_all_tables.relid
                       AND identity_sequence.refobjsubid = columns.ordinal_position
                       AND identity_sequence.classid = \'pg_catalog.pg_class\'::regclass
                       AND identity_sequence.refclassid = \'pg_catalog.pg_class\'::regclass
                       AND identity_sequence.deptype = \'i\')
                   WHERE columns.table_schema = ?
                   AND columns.table_name = ?',
                [$tableSchema, $tableName],
            );

            $primaryKeys = \array_column($this->driver->query(
                'SELECT key_column_usage.column_name
                    FROM information_schema.table_constraints
                    JOIN information_schema.key_column_usage
                        ON (
                                key_column_usage.table_name = table_constraints.table_name AND
                                key_column_usage.table_schema = table_constraints.table_schema AND
                                key_column_usage.constraint_name = table_constraints.constraint_name
                            )
                    WHERE table_constraints.constraint_type = \'PRIMARY KEY\' AND
                          key_column_usage.ordinal_position IS NOT NULL AND
                          table_constraints.table_schema = ? AND
                          table_constraints.table_name = ?',
                [$tableSchema, $tableName],
            )->fetchAll(), 'column_name');

            $schemas = $query->fetchAll();

            $checkConstraints = $this->fetchCheckConstraints($tableSchema, $tableName, $schemas);
            $enumValues = $this->fetchEnumValues($schemas);
        }

        $this->primarySequence = null;
        $result = [];
        foreach ($schemas as $schema) {
            $name = $schema['column_name'];
            if ($primaryKeys === [$name]) {
                $this->primarySequence = self::resolveSequence($schema['column_default'], $schema['identity_sequence']);
            }

            $schema['is_primary'] = \in_array($schema['column_name'], $primaryKeys, true);

            $result[] = PostgresColumn::createInstance(
                $tableSchema . '.' . $tableName,
                $schema,
                $this->driver,
                $checkConstraints,
                $enumValues,
            );
        }

        return $result;
    }

    #[\Override]
    protected function fetchIndexes(bool $all = false): array
    {
        [$tableSchema, $tableName] = $this->driver->parseSchemaAndTable($this->getFullName());

        $result = [];
        foreach ($this->indexRows() as $schema) {
            if ($schema['contype'] === 'p') {
                //Skipping primary keys
                continue;
            }
            $result[] = PostgresIndex::createInstance($tableSchema . '.' . $tableName, $schema);
        }

        return $result;
    }

    #[\Override]
    protected function fetchReferences(): array
    {
        [$tableSchema, $tableName] = $this->driver->parseSchemaAndTable($this->getFullName());

        if ($this->prefetch !== null) {
            $rows = $this->prefetch->data['references'];
        } else {
            //Mindblowing
            $query = 'SELECT tc.constraint_name, tc.constraint_schema, tc.table_name, kcu.column_name, rc.update_rule, '
                . 'rc.delete_rule, ccu.table_name AS foreign_table_name, '
                . "ccu.column_name AS foreign_column_name\n"
                . "FROM information_schema.table_constraints AS tc\n"
                . "JOIN information_schema.key_column_usage AS kcu\n"
                . "   ON tc.constraint_name = kcu.constraint_name\n"
                . "JOIN information_schema.constraint_column_usage AS ccu\n"
                . "   ON ccu.constraint_name = tc.constraint_name\n"
                . "JOIN information_schema.referential_constraints AS rc\n"
                . "   ON rc.constraint_name = tc.constraint_name\n"
                . "WHERE constraint_type = 'FOREIGN KEY' AND tc.table_schema = ? AND tc.table_name = ?";

            $rows = $this->driver->query($query, [$tableSchema, $tableName]);
        }

        $fks = [];
        $columns = [];
        $foreign = [];
        /** @var array{constraint_name: string, column_name: string, foreign_column_name: string, ...<string, mixed>} $schema */
        foreach ($rows as $schema) {
            if (!isset($fks[$schema['constraint_name']])) {
                $fks[$schema['constraint_name']] = $schema;
            }
            $columns[$schema['constraint_name']][] = $schema['column_name'];
            $foreign[$schema['constraint_name']][] = $schema['foreign_column_name'];
        }

        $result = [];
        foreach ($fks as $name => $schema) {
            $schema['column_name'] = $columns[$name];
            $schema['foreign_column_name'] = $foreign[$name];
            $result[] = PostgresForeignKey::createInstance(
                $tableSchema . '.' . $tableName,
                $this->getPrefix(),
                $schema,
            );
        }

        return $result;
    }

    #[\Override]
    protected function fetchPrimaryKeys(): array
    {
        [$tableSchema, $tableName] = $this->driver->parseSchemaAndTable($this->getFullName());

        foreach ($this->indexRows() as $schema) {
            if ($schema['contype'] !== 'p') {
                continue;
            }

            //To simplify definitions
            $index = PostgresIndex::createInstance($tableSchema . '.' . $tableName, $schema);

            return $index->getColumns();
        }

        return [];
    }

    /**
     * @psalm-param non-empty-string $name
     */
    #[\Override]
    protected function createColumn(string $name): AbstractColumn
    {
        return new PostgresColumn(
            $this->getNormalizedTableName(),
            $this->removeSchemaFromTableName($name),
            $this->driver->getTimezone(),
        );
    }

    /**
     * @psalm-param non-empty-string $name
     */
    #[\Override]
    protected function createIndex(string $name): AbstractIndex
    {
        return new PostgresIndex(
            $this->getNormalizedTableName(),
            $this->removeSchemaFromTableName($name),
        );
    }

    /**
     * @psalm-param non-empty-string $name
     */
    #[\Override]
    protected function createForeign(string $name): AbstractForeignKey
    {
        return new PostgresForeignKey(
            $this->getNormalizedTableName(),
            $this->getPrefix(),
            $this->removeSchemaFromTableName($name),
        );
    }

    /**
     * @psalm-param non-empty-string $name
     */
    #[\Override]
    protected function prefixTableName(string $name): string
    {
        [$schema, $name] = $this->driver->parseSchemaAndTable($name);

        return $schema . '.' . parent::prefixTableName($name);
    }

    /**
     * Get table name with schema. If table doesn't contain schema, schema will be added from config
     */
    protected function getNormalizedTableName(): string
    {
        [$schema, $name] = $this->driver->parseSchemaAndTable($this->getFullName());

        return $schema . '.' . $name;
    }

    /**
     * Return table name without schema
     *
     * @psalm-param non-empty-string $name
     */
    protected function removeSchemaFromTableName(string $name): string
    {
        if (\str_contains($name, '.')) {
            [, $name] = \explode('.', $name, 2);
        }

        return $name;
    }

    private static function resolveSequence(mixed $default, mixed $identitySequence): ?string
    {
        // Read from the default, not pg_depend: a default may name a sequence the column does not own.
        if (
            \is_string($default)
            && \preg_match("/^nextval\\('((?:[^']|'')+)'(?:::regclass)?\\)$/", $default, $matches)
        ) {
            return \str_replace("''", "'", $matches[1]);
        }

        return \is_string($identitySequence) ? $identitySequence : null;
    }

    /**
     * Both {@see fetchIndexes()} and {@see fetchPrimaryKeys()} are based on the same data set,
     * so it is fetched once and split by the constraint type in PHP.
     */
    private function indexRows(): array
    {
        if ($this->indexRows !== null) {
            return $this->indexRows;
        }

        if ($this->prefetch !== null) {
            return $this->indexRows = $this->prefetch->data['indexRows'];
        }

        [$tableSchema, $tableName] = $this->driver->parseSchemaAndTable($this->getFullName());

        $query = <<<SQL
            SELECT i.indexname, i.indexdef, c.contype
            FROM pg_indexes i
            LEFT JOIN pg_namespace ns
                ON nspname = i.schemaname
            LEFT JOIN pg_constraint c
                ON c.conname = i.indexname
                AND c.connamespace = ns.oid
            WHERE i.schemaname = ? AND i.tablename = ?
            SQL;

        return $this->indexRows = $this->driver->query($query, [$tableSchema, $tableName])->fetchAll();
    }

    /**
     * Fetch all single-column CHECK constraints of the table at once (they are used to detect
     * enums emulated via CHECK), keyed by the textual representation of {@see pg_constraint.conkey}.
     *
     * @param array $schemas Rows of the column introspection query.
     *
     * @return array<string, list<array>>
     */
    private function fetchCheckConstraints(string $tableSchema, string $tableName, array $schemas): array
    {
        if (!$this->hasConstrainedColumns($schemas)) {
            return [];
        }

        $query = <<<SQL
            SELECT c.conname, c.conkey, pg_get_constraintdef(c.oid) as consrc
            FROM pg_constraint c
            JOIN pg_class cl
                ON cl.oid = c.conrelid
            JOIN pg_namespace ns
                ON ns.oid = cl.relnamespace
            WHERE ns.nspname = ? AND cl.relname = ? AND c.contype = 'c'
            SQL;

        $result = [];
        foreach ($this->driver->query($query, [$tableSchema, $tableName]) as $constraint) {
            $result[(string) $constraint['conkey']][] = $constraint;
        }

        return $result;
    }

    /**
     * Only `character`-like columns with a size may carry an emulated enum constraint,
     * see {@see PostgresColumn::createInstance()}.
     */
    private function hasConstrainedColumns(array $schemas): bool
    {
        foreach ($schemas as $schema) {
            if (
                $schema['character_maximum_length'] !== null
                && \str_contains((string) $schema['data_type'], 'char')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fetch value ranges of all native enum types used by the table with a single query.
     *
     * @param array $schemas Rows of the column introspection query.
     *
     * @return array<string, list<string>> Keyed as `<type schema>.<type name>`.
     */
    private function fetchEnumValues(array $schemas): array
    {
        $types = [];
        foreach ($schemas as $schema) {
            if ($schema['data_type'] === 'USER-DEFINED' && $schema['typtype'] === 'e') {
                $types[$schema['udt_schema'] . '.' . $schema['udt_name']] = [
                    $schema['udt_schema'],
                    $schema['udt_name'],
                ];
            }
        }

        if ($types === []) {
            return [];
        }

        $placeholders = \implode(', ', \array_fill(0, \count($types), '(?, ?)'));
        $parameters = \array_merge(...\array_values($types));

        $query = <<<SQL
            SELECT ns.nspname, t.typname, e.enumlabel
            FROM pg_enum e
            JOIN pg_type t
                ON t.oid = e.enumtypid
            JOIN pg_namespace ns
                ON ns.oid = t.typnamespace
            WHERE (ns.nspname, t.typname) IN ({$placeholders})
            ORDER BY e.enumsortorder
            SQL;

        $result = [];
        foreach ($this->driver->query($query, $parameters) as $row) {
            $result[$row['nspname'] . '.' . $row['typname']][] = $row['enumlabel'];
        }

        return $result;
    }
}
