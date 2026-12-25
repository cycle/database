<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Oracle\Schema;

use Cycle\Database\Driver\Oracle\Schema\OracleColumn;
use Cycle\Database\Driver\Oracle\Schema\OracleForeignKey;
use Cycle\Database\Driver\Oracle\Schema\OracleIndex;
use Cycle\Database\Driver\Oracle\Schema\OracleTable;
use Cycle\Database\Tests\Unit\Stub\FakeOracleDriver;
use Testo\Assert;
use Testo\Test;

#[Test]
final class OracleTableTest
{
    public function readsTheTableFromTheDictionary(): void
    {
        $driver = FakeOracleDriver::make();
        $driver->fakePdo()
            ->willReturn([]) // session
            ->willReturn([['COUNT(*)' => '1']])
            ->willReturn([
                ['CONSTRAINT_NAME' => 'nn', 'SEARCH_CONDITION' => '"id" IS NOT NULL', 'COLUMN_NAME' => 'id'],
                ['CONSTRAINT_NAME' => 'empty', 'SEARCH_CONDITION' => null, 'COLUMN_NAME' => 'status'],
                ['CONSTRAINT_NAME' => 'enum', 'SEARCH_CONDITION' => '"status" IN (\'a\', \'b\')', 'COLUMN_NAME' => 'status'],
                ['CONSTRAINT_NAME' => 'pos', 'SEARCH_CONDITION' => '"parent_id" IS NOT NULL AND "parent_id" > 0', 'COLUMN_NAME' => 'parent_id'],
                ['CONSTRAINT_NAME' => 'pos2', 'SEARCH_CONDITION' => '"parent_id" IN (\'1\')', 'COLUMN_NAME' => 'parent_id'],
            ])
            ->willReturn([
                self::column('id', 'NUMBER', precision: '10', scale: '0', nullable: 'N', identity: 'YES'),
                self::column('status', 'VARCHAR2', length: '1'),
                self::column('parent_id', 'NUMBER', precision: '10', scale: '0', comment: 'Parent'),
            ])
            ->willReturn([
                ['INDEX_NAME' => 'ix_a', 'COLUMN_NAME' => 'status', 'DESCEND' => 'ASC', 'UNIQUENESS' => 'NONUNIQUE', 'COLUMN_EXPRESSION' => null],
                ['INDEX_NAME' => 'ix_a', 'COLUMN_NAME' => 'parent_id', 'DESCEND' => 'ASC', 'UNIQUENESS' => 'NONUNIQUE', 'COLUMN_EXPRESSION' => null],
                ['INDEX_NAME' => 'uq', 'COLUMN_NAME' => 'parent_id', 'DESCEND' => 'ASC', 'UNIQUENESS' => 'UNIQUE', 'COLUMN_EXPRESSION' => null],
            ])
            ->willReturn([
                ['CONSTRAINT_NAME' => 'fk', 'DELETE_RULE' => 'CASCADE', 'COLUMN_NAME' => 'parent_id', 'R_TABLE_NAME' => 'p_items', 'R_COLUMN_NAME' => 'id'],
                ['CONSTRAINT_NAME' => 'fk', 'DELETE_RULE' => 'CASCADE', 'COLUMN_NAME' => 'status', 'R_TABLE_NAME' => 'p_items', 'R_COLUMN_NAME' => 'code'],
                ['CONSTRAINT_NAME' => 'fk2', 'DELETE_RULE' => 'NO ACTION', 'COLUMN_NAME' => 'id', 'R_TABLE_NAME' => 'p_other', 'R_COLUMN_NAME' => 'id'],
            ])
            ->willReturn([['COLUMN_NAME' => 'id'], ['COLUMN_NAME' => 'status']]);

        $table = new OracleTable($driver, 'items', 'p_');

        Assert::true($table->exists());
        Assert::same(\array_keys($table->getColumns()), ['id', 'status', 'parent_id']);
        Assert::same($table->column('id')->getAbstractType(), 'primary');
        Assert::same($table->column('status')->getEnumValues(), ['a', 'b']);
        Assert::same($table->column('parent_id')->getComment(), 'Parent');

        $indexes = \array_values($table->getIndexes());
        Assert::count($indexes, 2);
        Assert::same($indexes[0]->getColumns(), ['status', 'parent_id']);
        Assert::true($indexes[1]->isUnique());

        $keys = \array_values($table->getForeignKeys());
        Assert::count($keys, 2);
        Assert::same($keys[0]->getColumns(), ['parent_id', 'status']);
        Assert::same($keys[0]->getForeignKeys(), ['id', 'code']);
        Assert::same($keys[0]->getForeignTable(), 'p_items');
        Assert::same($keys[0]->getDeleteRule(), 'CASCADE');
        Assert::same($keys[1]->getForeignTable(), 'p_other');

        Assert::same($table->getPrimaryKeys(), ['id', 'status']);
        // The second check of the column is an enum; the first one, with more than IS NOT NULL, is not.
        Assert::same($table->column('parent_id')->getEnumValues(), ['1']);

        $executed = $driver->fakePdo()->executed;
        foreach (\array_slice($executed, 1) as $query) {
            Assert::same($query['params'], [1 => 'p_items']);
        }
    }

    public function createsOracleElements(): void
    {
        $driver = FakeOracleDriver::make();
        $driver->fakePdo()->willReturn([])->willReturn([['COUNT(*)' => '0']]);
        $table = new OracleTable($driver, 't', '');

        Assert::instanceOf($table->column('c'), OracleColumn::class);
        Assert::instanceOf($table->index(['c']), OracleIndex::class);
        Assert::instanceOf($table->foreignKey(['c']), OracleForeignKey::class);
        Assert::same($table->column('c')->getTable(), 't');
    }

    private static function column(
        string $name,
        string $type,
        ?string $length = '0',
        ?string $precision = null,
        ?string $scale = null,
        string $nullable = 'Y',
        string $identity = 'NO',
        ?string $comment = null,
    ): array {
        return [
            'COLUMN_NAME' => $name,
            'DATA_TYPE' => $type,
            'CHAR_LENGTH' => $length,
            'DATA_PRECISION' => $precision,
            'DATA_SCALE' => $scale,
            'NULLABLE' => $nullable,
            'DATA_DEFAULT' => null,
            'IDENTITY_COLUMN' => $identity,
            'COMMENTS' => $comment,
        ];
    }
}
