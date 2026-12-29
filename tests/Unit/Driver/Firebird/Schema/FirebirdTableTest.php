<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Firebird\Schema;

use Cycle\Database\Tests\Unit\Stub\FakeFirebirdDriver;
use Testo\Assert;
use Testo\Test;

/**
 * The introspection reads every part of a table from the `RDB$*` system tables, each by the full table name.
 */
#[Test]
final class FirebirdTableTest
{
    public function readsTheWholeTable(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->routedPdo()
            ->on('COUNT(*) FROM "RDB$RELATIONS"', [[1]])
            ->on('"RDB$CHECK_CONSTRAINTS"', [
                ['name' => 'OTHER', 'source' => 'CHECK ("id" > 0)'],
                // A source Firebird no longer keeps.
                ['name' => 'LOST', 'source' => null],
                ['name' => 'STATUS_ENUM', 'source' => "CHECK (\"status\" IN ('a', 'b'))"],
            ])
            ->on('"RDB$RELATION_FIELDS"', [
                self::column('id', 8),
                self::column('status', 37),
                self::column('code', 37),
            ])
            ->on('"RDB$INDICES"', [
                ['name' => 'idx_code', 'unique' => 1, 'descending' => null, 'column' => 'code'],
                ['name' => 'idx_pair', 'unique' => null, 'descending' => null, 'column' => 'status'],
                ['name' => 'idx_pair', 'unique' => null, 'descending' => null, 'column' => 'code'],
            ])
            ->on('"RDB$REF_CONSTRAINTS"', [
                self::reference('fk_one', 'code', 'parent', 'code'),
                self::reference('fk_two', 'id', 'other', 'a'),
                self::reference('fk_two', 'status', 'other', 'b'),
            ])
            ->on('"RDB$CONSTRAINT_TYPE" = \'PRIMARY KEY\'', [['column' => 'id'], ['column' => 'code']]);

        $table = $driver->getSchemaHandler()->getSchema('items', 'p_');

        Assert::same($table->getFullName(), 'p_items');
        Assert::same(\array_keys($table->getColumns()), ['id', 'status', 'code']);
        Assert::same($table->column('status')->getEnumValues(), ['a', 'b']);
        Assert::same($table->column('code')->getEnumValues(), []);

        $indexes = [];
        foreach ($table->getIndexes() as $index) {
            $indexes[$index->getName()] = [$index->getColumns(), $index->isUnique()];
        }
        Assert::same($indexes, ['idx_code' => [['code'], true], 'idx_pair' => [['status', 'code'], false]]);

        $keys = [];
        foreach ($table->getForeignKeys() as $key) {
            $keys[$key->getName()] = [$key->getColumns(), $key->getForeignTable(), $key->getForeignKeys()];
        }
        Assert::same($keys, [
            'fk_one' => [['code'], 'parent', ['code']],
            'fk_two' => [['id', 'status'], 'other', ['a', 'b']],
        ]);

        Assert::same($table->getPrimaryKeys(), ['id', 'code']);

        foreach ($driver->routedPdo()->executed as $statement) {
            Assert::same($statement['params'], [1 => ['p_items', \PDO::PARAM_STR]], $statement['sql']);
        }
        Assert::same(\count($driver->routedPdo()->executed), 6);
    }

    public function generatedNameOfSixtyThreeCharactersIsKept(): void
    {
        // The table, `_foreign_parent_field_1_parent_field_2_` and a 13 character uniqid.
        $name = self::foreignKeyName('pivot_entit');

        Assert::same(\strlen($name), 63);
        Assert::string($name)->startsWith('pivot_entit_foreign_parent_field_1_parent_field_2_');
    }

    public function generatedNameOfSixtyFourCharactersIsHashed(): void
    {
        Assert::string(self::foreignKeyName('pivot_entity'))->matchesRegex('/^[0-9a-f]{32}$/');
    }

    private static function foreignKeyName(string $table): string
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->routedPdo()->on('COUNT(*) FROM "RDB$RELATIONS"', [[0]]);

        $schema = $driver->getSchemaHandler()->getSchema($table);
        $schema->bigInteger('parent_field_1');
        $schema->bigInteger('parent_field_2');

        return $schema->foreignKey(['parent_field_1', 'parent_field_2'])->getName();
    }

    /**
     * @return array<string, mixed>
     */
    private static function column(string $name, int $type): array
    {
        return [
            'name' => $name,
            'type' => $type,
            'subType' => 0,
            'length' => $type === 37 ? 10 : null,
            'precision' => null,
            'scale' => 0,
            'notNull' => 0,
            'default' => null,
            'identity' => null,
            'comment' => null,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function reference(string $name, string $column, string $table, string $foreign): array
    {
        return [
            'name' => $name,
            'updateRule' => 'RESTRICT',
            'deleteRule' => 'CASCADE',
            'column' => $column,
            'foreignTable' => $table,
            'foreignColumn' => $foreign,
        ];
    }
}
