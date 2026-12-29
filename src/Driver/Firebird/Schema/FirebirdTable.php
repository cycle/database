<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Firebird\Schema;

use Cycle\Database\Schema\AbstractColumn;
use Cycle\Database\Schema\AbstractForeignKey;
use Cycle\Database\Schema\AbstractIndex;
use Cycle\Database\Schema\AbstractTable;

/**
 * Reads a table through the `RDB$*` system tables, whose names are `CHAR` padded with spaces.
 */
class FirebirdTable extends AbstractTable
{
    private const COLUMNS = <<<'SQL'
        SELECT TRIM("rf"."RDB$FIELD_NAME") AS "name", "f"."RDB$FIELD_TYPE" AS "type",
            "f"."RDB$FIELD_SUB_TYPE" AS "subType", "f"."RDB$CHARACTER_LENGTH" AS "length",
            "f"."RDB$FIELD_PRECISION" AS "precision", "f"."RDB$FIELD_SCALE" AS "scale",
            COALESCE("rf"."RDB$NULL_FLAG", "f"."RDB$NULL_FLAG", 0) AS "notNull",
            CAST(COALESCE("rf"."RDB$DEFAULT_SOURCE", "f"."RDB$DEFAULT_SOURCE") AS VARCHAR(8191)) AS "default",
            "rf"."RDB$IDENTITY_TYPE" AS "identity",
            CAST("rf"."RDB$DESCRIPTION" AS VARCHAR(8191)) AS "comment"
        FROM "RDB$RELATION_FIELDS" "rf"
        JOIN "RDB$FIELDS" "f" ON "f"."RDB$FIELD_NAME" = "rf"."RDB$FIELD_SOURCE"
        WHERE "rf"."RDB$RELATION_NAME" = ?
        ORDER BY "rf"."RDB$FIELD_POSITION"
        SQL;

    /**
     * Indexes backing a primary or a foreign key are part of the key, not table indexes.
     */
    private const INDEXES = <<<'SQL'
        SELECT TRIM("i"."RDB$INDEX_NAME") AS "name", "i"."RDB$UNIQUE_FLAG" AS "unique",
            "i"."RDB$INDEX_TYPE" AS "descending", TRIM("s"."RDB$FIELD_NAME") AS "column"
        FROM "RDB$INDICES" "i"
        JOIN "RDB$INDEX_SEGMENTS" "s" ON "s"."RDB$INDEX_NAME" = "i"."RDB$INDEX_NAME"
        WHERE "i"."RDB$RELATION_NAME" = ? AND COALESCE("i"."RDB$SYSTEM_FLAG", 0) = 0
            AND NOT EXISTS (
                SELECT 1 FROM "RDB$RELATION_CONSTRAINTS" "c"
                WHERE "c"."RDB$INDEX_NAME" = "i"."RDB$INDEX_NAME"
                    AND "c"."RDB$CONSTRAINT_TYPE" IN ('PRIMARY KEY', 'FOREIGN KEY')
            )
        ORDER BY "i"."RDB$INDEX_NAME", "s"."RDB$FIELD_POSITION"
        SQL;

    private const REFERENCES = <<<'SQL'
        SELECT TRIM("c"."RDB$CONSTRAINT_NAME") AS "name", TRIM("r"."RDB$UPDATE_RULE") AS "updateRule",
            TRIM("r"."RDB$DELETE_RULE") AS "deleteRule", TRIM("s"."RDB$FIELD_NAME") AS "column",
            TRIM("rc"."RDB$RELATION_NAME") AS "foreignTable", TRIM("rs"."RDB$FIELD_NAME") AS "foreignColumn"
        FROM "RDB$RELATION_CONSTRAINTS" "c"
        JOIN "RDB$REF_CONSTRAINTS" "r" ON "r"."RDB$CONSTRAINT_NAME" = "c"."RDB$CONSTRAINT_NAME"
        JOIN "RDB$RELATION_CONSTRAINTS" "rc" ON "rc"."RDB$CONSTRAINT_NAME" = "r"."RDB$CONST_NAME_UQ"
        JOIN "RDB$INDEX_SEGMENTS" "s" ON "s"."RDB$INDEX_NAME" = "c"."RDB$INDEX_NAME"
        JOIN "RDB$INDEX_SEGMENTS" "rs"
            ON "rs"."RDB$INDEX_NAME" = "rc"."RDB$INDEX_NAME" AND "rs"."RDB$FIELD_POSITION" = "s"."RDB$FIELD_POSITION"
        WHERE "c"."RDB$RELATION_NAME" = ? AND "c"."RDB$CONSTRAINT_TYPE" = 'FOREIGN KEY'
        ORDER BY "c"."RDB$CONSTRAINT_NAME", "s"."RDB$FIELD_POSITION"
        SQL;
    private const PRIMARY_KEYS = <<<'SQL'
        SELECT TRIM("s"."RDB$FIELD_NAME") AS "column"
        FROM "RDB$RELATION_CONSTRAINTS" "c"
        JOIN "RDB$INDEX_SEGMENTS" "s" ON "s"."RDB$INDEX_NAME" = "c"."RDB$INDEX_NAME"
        WHERE "c"."RDB$RELATION_NAME" = ? AND "c"."RDB$CONSTRAINT_TYPE" = 'PRIMARY KEY'
        ORDER BY "s"."RDB$FIELD_POSITION"
        SQL;

    /**
     * CHECK constraints with their text; each one is enforced by an insert and an update trigger.
     */
    private const CHECKS = <<<'SQL'
        SELECT DISTINCT TRIM("c"."RDB$CONSTRAINT_NAME") AS "name",
            CAST("t"."RDB$TRIGGER_SOURCE" AS VARCHAR(8191)) AS "source"
        FROM "RDB$RELATION_CONSTRAINTS" "c"
        JOIN "RDB$CHECK_CONSTRAINTS" "cc" ON "cc"."RDB$CONSTRAINT_NAME" = "c"."RDB$CONSTRAINT_NAME"
        JOIN "RDB$TRIGGERS" "t" ON "t"."RDB$TRIGGER_NAME" = "cc"."RDB$TRIGGER_NAME"
        WHERE "c"."RDB$RELATION_NAME" = ? AND "c"."RDB$CONSTRAINT_TYPE" = 'CHECK'
        SQL;

    #[\Override]
    protected function fetchColumns(): array
    {
        $checks = $this->fetchCheckConstraints();

        $result = [];
        foreach ($this->driver->query(self::COLUMNS, [$this->getFullName()])->fetchAll() as $schema) {
            $result[] = FirebirdColumn::createInstance($this->getFullName(), $schema, $this->driver, $checks);
        }

        return $result;
    }

    #[\Override]
    protected function fetchIndexes(): array
    {
        $indexes = [];
        foreach ($this->driver->query(self::INDEXES, [$this->getFullName()])->fetchAll() as $row) {
            $indexes[$row['name']][] = $row;
        }

        $result = [];
        foreach ($indexes as $schema) {
            $result[] = FirebirdIndex::createInstance($this->getFullName(), $schema);
        }

        return $result;
    }

    #[\Override]
    protected function fetchReferences(): array
    {
        $references = [];
        foreach ($this->driver->query(self::REFERENCES, [$this->getFullName()])->fetchAll() as $row) {
            $name = $row['name'];
            $references[$name] ??= [
                'name' => $name,
                'updateRule' => $row['updateRule'],
                'deleteRule' => $row['deleteRule'],
                'columns' => [],
                'foreignTable' => $row['foreignTable'],
                'foreignColumns' => [],
            ];
            $references[$name]['columns'][] = $row['column'];
            $references[$name]['foreignColumns'][] = $row['foreignColumn'];
        }

        $result = [];
        foreach ($references as $schema) {
            $result[] = FirebirdForeignKey::createInstance($this->getFullName(), $this->getPrefix(), $schema);
        }

        return $result;
    }

    #[\Override]
    protected function fetchPrimaryKeys(): array
    {
        $result = [];
        foreach ($this->driver->query(self::PRIMARY_KEYS, [$this->getFullName()])->fetchAll() as $row) {
            $result[] = $row['column'];
        }

        return $result;
    }

    #[\Override]
    protected function createColumn(string $name): AbstractColumn
    {
        return new FirebirdColumn($this->getFullName(), $name, $this->driver->getTimezone());
    }

    #[\Override]
    protected function createIndex(string $name): AbstractIndex
    {
        return new FirebirdIndex($this->getFullName(), $name);
    }

    #[\Override]
    protected function createForeign(string $name): AbstractForeignKey
    {
        return new FirebirdForeignKey($this->getFullName(), $this->getPrefix(), $name);
    }

    /**
     * A Firebird name takes up to 63 characters, one less than the generic name keeps.
     */
    #[\Override]
    protected function createIdentifier(string $type, array $columns): string
    {
        $name = parent::createIdentifier($type, $columns);

        return \strlen($name) > 63 ? \hash('xxh128', $name) : $name;
    }

    /**
     * @return list<array{name: string, source: string}>
     */
    private function fetchCheckConstraints(): array
    {
        $result = [];
        foreach ($this->driver->query(self::CHECKS, [$this->getFullName()])->fetchAll() as $row) {
            $result[] = ['name' => $row['name'], 'source' => (string) $row['source']];
        }

        return $result;
    }
}
