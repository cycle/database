<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\SQLServer;

use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Driver\SQLite\Schema\SQLiteColumn;
use Cycle\Database\Driver\SQLServer\Schema\SQLServerColumn;
use Cycle\Database\Driver\SQLServer\Schema\SQLServerForeignKey;
use Cycle\Database\Driver\SQLServer\SQLServerHandler;
use Cycle\Database\Exception\SchemaException;
use Cycle\Database\Schema\AbstractTable;
use Cycle\Database\Schema\ComparatorInterface;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

#[Test]
final class SQLServerHandlerTest
{
    public function testAlterColumnRejectsForeignColumns(): never
    {
        $handler = (new SQLServerHandler())->withDriver(\Mockery::mock(DriverInterface::class));

        Expect::exception(SchemaException::class)
            ->withMessage('SQlServer handler can work only with SQLServer columns');

        $handler->alterColumn(
            \Mockery::mock(AbstractTable::class),
            new SQLiteColumn('table', 'column'),
            new SQLiteColumn('table', 'column'),
        );
    }

    public function testAlterColumnRestoresOnlyExistingForeignKeys(): void
    {
        $statements = [];
        $driver = \Mockery::mock(DriverInterface::class);
        $driver->allows('identifier')->andReturnUsing(static fn(string $name): string => "[$name]");
        $driver->allows('execute')->andReturnUsing(static function (string $query) use (&$statements): int {
            $statements[] = $query;
            return 0;
        });

        $existing = $this->foreignKey('existing', ['code', 'type']);
        $added = $this->foreignKey('added', ['code']);
        $renamed = $this->foreignKey('new_name', ['code']);
        $comparator = \Mockery::mock(ComparatorInterface::class);
        $comparator->allows('addedForeignKeys')->andReturn([$added]);
        $comparator->allows('alteredForeignKeys')->andReturn([
            [$renamed, $this->foreignKey('old_name', ['code'])],
        ]);
        $table = \Mockery::mock(AbstractTable::class);
        $table->allows([
            'getFullName' => 'table',
            'getIndexes' => [],
            'getForeignKeys' => [$existing, $added, $renamed, $this->foreignKey('other', ['type'])],
            'getComparator' => $comparator,
        ]);

        (new SQLServerHandler())->withDriver($driver)->alterColumn(
            $table,
            (new SQLServerColumn('table', 'code'))->string(64),
            (new SQLServerColumn('table', 'code'))->string(32),
        );

        Assert::same($statements, [
            'ALTER TABLE [table] DROP CONSTRAINT [existing]',
            'ALTER TABLE [table] DROP CONSTRAINT [old_name]',
            'ALTER TABLE [table] ALTER COLUMN [code] varchar(32) NULL',
            'ALTER TABLE [table] ADD CONSTRAINT [existing] FOREIGN KEY ([code], [type]) '
            . 'REFERENCES [external] ([code], [type]) ON DELETE NO ACTION ON UPDATE NO ACTION',
            'ALTER TABLE [table] ADD CONSTRAINT [old_name] FOREIGN KEY ([code]) '
            . 'REFERENCES [external] ([code]) ON DELETE NO ACTION ON UPDATE NO ACTION',
        ]);
        Assert::same($renamed->getName(), 'new_name');
    }

    private function foreignKey(string $name, array $columns): SQLServerForeignKey
    {
        $key = new SQLServerForeignKey('table', '', $name);
        $key->columns($columns)->references('external', $columns);

        return $key;
    }
}
