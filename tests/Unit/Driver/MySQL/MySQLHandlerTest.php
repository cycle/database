<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\MySQL;

use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Driver\Handler;
use Cycle\Database\Driver\MySQL\MySQLHandler;
use Cycle\Database\Driver\MySQL\Schema\MySQLColumn;
use Cycle\Database\Driver\MySQL\Schema\MySQLForeignKey;
use Cycle\Database\Driver\MySQL\Schema\MySQLIndex;
use Cycle\Database\Exception\HandlerException;
use Cycle\Database\Exception\StatementException;
use Cycle\Database\Schema\AbstractForeignKey;
use Cycle\Database\Schema\AbstractTable;
use Cycle\Database\Schema\Comparator;
use Cycle\Database\Schema\State;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;

#[Test]
final class MySQLHandlerTest
{
    /** @var list<string> */
    private array $statements = [];

    public function testColumnIsAlteredWithTheForeignKeyInPlace(): void
    {
        $this->sync(
            $this->state([$this->column('a', 64)], [$this->foreignKey('key', ['a'])]),
            $this->state([$this->column('a', 128)], [$this->foreignKey('key', ['a'])]),
        );

        Assert::same($this->statements, ['ALTER TABLE `table` CHANGE `a` `a` varchar (128) NULL']);
    }

    #[DataSet([1832], 'ER_FK_COLUMN_CANNOT_CHANGE')]
    #[DataSet([3780], 'ER_FK_INCOMPATIBLE_COLUMNS')]
    public function testRefusedColumnIsAlteredTogetherWithItsForeignKeys(int $errno): void
    {
        $this->sync(
            $this->state(
                [$this->column('a', 64), $this->column('b', 64)],
                [
                    $this->foreignKey('both', ['a', 'b']),
                    $this->foreignKey('other', ['b']),
                ],
            ),
            $this->state(
                [$this->column('a', 32), $this->column('b', 64)],
                [
                    $this->foreignKey('added', ['a']),
                    $this->foreignKey('both', ['a', 'b']),
                    $this->foreignKey('other', ['b']),
                ],
            ),
            errors: [$errno],
        );

        $both = 'fk_' . \hash('xxh128', 'table.both');
        Assert::same($this->statements, [
            'ALTER TABLE `table` CHANGE `a` `a` varchar (32) NULL',
            'ALTER TABLE `table` DROP FOREIGN KEY `both`, CHANGE `a` `a` varchar (32) NULL, '
            . "ADD CONSTRAINT `{$both}` FOREIGN KEY (`a`, `b`) "
            . 'REFERENCES `external` (`a`, `b`) ON DELETE CASCADE ON UPDATE NO ACTION',
            "ALTER TABLE `table` DROP FOREIGN KEY `{$both}`, "
            . 'ADD CONSTRAINT `both` FOREIGN KEY (`a`, `b`) '
            . 'REFERENCES `external` (`a`, `b`) ON DELETE CASCADE ON UPDATE NO ACTION',
            'ALTER TABLE `table` ADD CONSTRAINT `added` FOREIGN KEY (`a`) '
            . 'REFERENCES `external` (`a`) ON DELETE CASCADE ON UPDATE NO ACTION',
        ]);
    }

    public function testRefusedColumnsAreAlteredAtOnce(): void
    {
        $this->sync(
            $this->state(
                [$this->column('a', 64), $this->column('b', 64), $this->column('c', 64)],
                [$this->foreignKey('both', ['a', 'b']), $this->foreignKey('single', ['a'])],
            ),
            $this->state(
                [$this->column('a', 32), $this->column('b', 32), $this->column('c', 32)],
                [$this->foreignKey('both', ['a', 'b']), $this->foreignKey('single', ['a'])],
            ),
            errors: [1832, 1832],
        );

        $both = 'fk_' . \hash('xxh128', 'table.both');
        $single = 'fk_' . \hash('xxh128', 'table.single');
        $toBoth = 'FOREIGN KEY (`a`, `b`) REFERENCES `external` (`a`, `b`) ON DELETE CASCADE ON UPDATE NO ACTION';
        $toSingle = 'FOREIGN KEY (`a`) REFERENCES `external` (`a`) ON DELETE CASCADE ON UPDATE NO ACTION';
        Assert::same($this->statements, [
            'ALTER TABLE `table` CHANGE `a` `a` varchar (32) NULL',
            'ALTER TABLE `table` CHANGE `b` `b` varchar (32) NULL',
            'ALTER TABLE `table` CHANGE `c` `c` varchar (32) NULL',
            'ALTER TABLE `table` DROP FOREIGN KEY `both`, DROP FOREIGN KEY `single`, '
            . 'CHANGE `a` `a` varchar (32) NULL, CHANGE `b` `b` varchar (32) NULL, '
            . "ADD CONSTRAINT `{$both}` {$toBoth}, ADD CONSTRAINT `{$single}` {$toSingle}",
            "ALTER TABLE `table` DROP FOREIGN KEY `{$both}`, ADD CONSTRAINT `both` {$toBoth}, "
            . "DROP FOREIGN KEY `{$single}`, ADD CONSTRAINT `single` {$toSingle}",
        ]);
    }

    #[DataSet([Handler::DO_ALL, 'NO ACTION'], 'new definition')]
    #[DataSet([Handler::DO_ALL ^ Handler::ALTER_FOREIGN_KEYS, 'CASCADE'], 'initial definition')]
    public function testAlteredForeignKeyKeepsItsInitialName(int $operation, string $rule): void
    {
        $renamed = $this->foreignKey('new_name', ['a'])->onDelete(AbstractForeignKey::NO_ACTION);
        $this->sync(
            $this->state([$this->column('a', 64)], [$this->foreignKey('old_name', ['a'])]),
            $this->state([$this->column('a', 32)], [$renamed]),
            $operation,
            [1832],
        );

        $temporary = 'fk_' . \hash('xxh128', 'table.old_name');
        $definition = "FOREIGN KEY (`a`) REFERENCES `external` (`a`) ON DELETE {$rule} ON UPDATE NO ACTION";
        Assert::same(\array_slice($this->statements, 1, 2), [
            'ALTER TABLE `table` DROP FOREIGN KEY `old_name`, CHANGE `a` `a` varchar (32) NULL, '
            . "ADD CONSTRAINT `{$temporary}` {$definition}",
            "ALTER TABLE `table` DROP FOREIGN KEY `{$temporary}`, ADD CONSTRAINT `old_name` {$definition}",
        ]);
        Assert::same(\array_slice($this->statements, 3), $operation === Handler::DO_ALL ? [
            'ALTER TABLE `table` DROP FOREIGN KEY `old_name`',
            "ALTER TABLE `table` ADD CONSTRAINT `new_name` {$definition}",
        ] : []);
        Assert::same($renamed->getName(), 'new_name');
    }

    #[DataSet([1406, 'a'], 'not a foreign key error')]
    #[DataSet([1832, 'b'], 'no foreign key over the column')]
    public function testOtherErrorIsThrown(int $errno, string $keyColumn): void
    {
        try {
            $this->sync(
                $this->state([$this->column('a', 64)], [$this->foreignKey('key', [$keyColumn])]),
                $this->state([$this->column('a', 32)], [$this->foreignKey('key', [$keyColumn])]),
                errors: [$errno],
            );
            Assert::fail('The error is not thrown');
        } catch (HandlerException $e) {
            Assert::same($e->getMessage(), "Error {$errno}");
        }

        Assert::same($this->statements, ['ALTER TABLE `table` CHANGE `a` `a` varchar (32) NULL']);
    }

    public function testFailedChangeWithForeignKeysIsNotContinued(): void
    {
        try {
            $this->sync(
                $this->state([$this->column('a', 64)], [$this->foreignKey('key', ['a'])]),
                $this->state([$this->column('a', 32)], [$this->foreignKey('key', ['a'])]),
                errors: [1832, 1406],
            );
            Assert::fail('The error is not thrown');
        } catch (HandlerException $e) {
            Assert::same($e->getMessage(), 'Error 1406');
        }

        Assert::count($this->statements, 2);
    }

    #[DataSet([Handler::CREATE_COLUMNS | Handler::ALTER_COLUMNS, ['ADD COLUMN `b`', 'CHANGE `a`']], 'both')]
    #[DataSet([Handler::CREATE_COLUMNS, ['ADD COLUMN `b`']], 'create')]
    #[DataSet([Handler::ALTER_COLUMNS, ['CHANGE `a`']], 'alter')]
    #[DataSet([Handler::ALTER_INDEXES, []], 'none')]
    public function testColumnsFollowTheOperation(int $operation, array $expected): void
    {
        $this->sync(
            $this->state([$this->column('a', 64)]),
            $this->state([$this->column('a', 32), $this->column('b', 64)]),
            $operation,
        );

        Assert::same(\array_map(
            static fn(string $sql): string => \preg_replace('/^ALTER TABLE `table` ((?:ADD COLUMN|CHANGE) `\w+`).*$/', '$1', $sql),
            $this->statements,
        ), $expected);
    }

    public function testRenamedColumnIsAlteredBeforeTheKeyOverIt(): void
    {
        $initial = $this->state([$this->column('a', 64)]);
        $current = $this->state([$this->column('a', 64)]);
        $current->findColumn('a')->setName('renamed');
        $current->registerColumn((new MySQLColumn('table', 'number'))->integer(autoIncrement: true)->nullable(false));
        $current->registerIndex((new MySQLIndex('table', 'key'))->columns(['number', 'renamed']));

        $this->sync($initial, $current, Handler::CREATE_COLUMNS | Handler::ALTER_COLUMNS);

        Assert::same($this->statements, [
            'ALTER TABLE `table` CHANGE `a` `renamed` varchar (64) NULL',
            'ALTER TABLE `table` ADD COLUMN `number` int(11) NOT NULL AUTO_INCREMENT, '
            . 'ADD INDEX `key` (`number`, `renamed`)',
        ]);
    }

    /**
     * @param list<int> $errors Error numbers of the first statements.
     */
    private function sync(State $initial, State $current, int $operation = Handler::DO_ALL, array $errors = []): void
    {
        $this->statements = [];
        $driver = \Mockery::mock(DriverInterface::class);
        $driver->allows('identifier')->andReturnUsing(static fn(string $name): string => "`{$name}`");
        $driver->allows('execute')->andReturnUsing(function (string $query) use (&$errors): int {
            $this->statements[] = \preg_replace('/\s+/', ' ', $query);
            $errno = \array_shift($errors);
            if ($errno !== null) {
                $error = new \PDOException("Error {$errno}");
                $error->errorInfo = ['HY000', $errno, "Error {$errno}"];
                throw new StatementException($error, $query);
            }

            return 0;
        });

        $table = \Mockery::mock(AbstractTable::class);
        $table->allows([
            'getFullName' => 'table',
            'getPrimaryKeys' => [],
            'getForeignKeys' => $current->getForeignKeys(),
            'getComparator' => new Comparator($initial, $current),
        ]);

        (new MySQLHandler())->withDriver($driver)->syncTable($table, $operation);
    }

    /**
     * @param list<MySQLColumn> $columns
     * @param list<MySQLForeignKey> $foreignKeys
     */
    private function state(array $columns, array $foreignKeys = []): State
    {
        $state = new State('table');
        \array_map($state->registerColumn(...), $columns);
        \array_map($state->registerForeignKey(...), $foreignKeys);

        return $state;
    }

    private function column(string $name, int $size): MySQLColumn
    {
        return (new MySQLColumn('table', $name))->string($size);
    }

    private function foreignKey(string $name, array $columns): MySQLForeignKey
    {
        $key = new MySQLForeignKey('table', '', $name);
        $key->columns($columns)->references('external', $columns)->onDelete(AbstractForeignKey::CASCADE);

        return $key;
    }
}
