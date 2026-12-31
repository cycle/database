<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\MySQL\Schema;

use Cycle\Database\Driver\Handler;
use Cycle\Database\Exception\HandlerException;
use Cycle\Database\Injection\Expression;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\FragmentInterface;
use Cycle\Database\Schema\AbstractColumn;
use Cycle\Database\Tests\Feature\Common\Schema\DatetimeColumnTest as CommonClass;
use Cycle\Testing\Database\Assert\SchemaAssert;
use Cycle\Testing\Database\Attribute\OnlyDriver;
use Cycle\Testing\Database\Driver;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[OnlyDriver(Driver::MySQL, Driver::MariaDB)]
final class DatetimeColumnTest extends CommonClass
{
    public static function fractionalCurrentTimestampProvider(): iterable
    {
        yield 'datetime(6)' => ['datetime', 6];
        yield 'datetime(3)' => ['datetime', 3];
        yield 'timestamp(6)' => ['timestamp', 6];
    }

    public static function currentTimestampFragmentProvider(): iterable
    {
        yield 'CURRENT_TIMESTAMP(6)' => [new Fragment('CURRENT_TIMESTAMP(6)')];
        yield 'lowercase' => [new Fragment('current_timestamp')];
        yield 'NOW()' => [new Fragment('NOW()')];
        yield 'in parentheses with spaces' => [new Fragment('( now( 6 ) )')];
        yield 'expression' => [new Expression('NOW()')];
    }

    public static function expressionCurrentTimestampProvider(): iterable
    {
        yield 'time' => ['time', [], AbstractColumn::DATETIME_NOW];
        yield 'time(6)' => ['time', ['size' => 6], AbstractColumn::DATETIME_NOW];
        yield 'time(3) fragment in parentheses' => ['time', ['size' => 3], new Fragment('(now(3))')];
        yield 'date' => ['date', [], AbstractColumn::DATETIME_NOW];
        yield 'date fragment in parentheses' => ['date', [], new Fragment('(now())')];
    }

    #[Test]
    public function testTimestampDatetimeZero(): void
    {
        Expect::exception(HandlerException::class)->withMessageContaining(
            "SQLSTATE[42000]: Syntax error or access violation: 1067 Invalid default value for 'target'",
        );
        parent::testTimestampDatetimeZero();
    }

    #[Test]
    public function testTimeWithSize(): void
    {
        $schema = $this->schema('table');

        $schema->primary('id');
        $schema->time('time_data', size: 3);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);

        Assert::same($schema->column('time_data')->getInternalType(), 'time');
        Assert::same($schema->column('time_data')->getSize(), 3);
    }

    #[Test]
    public function testTimestampWithSize(): void
    {
        $schema = $this->schema('table');

        $schema->primary('id');
        $schema->timestamp('timestamp_data', size: 3);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);

        Assert::same($schema->column('timestamp_data')->getInternalType(), 'timestamp');
        Assert::same($schema->column('timestamp_data')->getSize(), 3);
    }

    #[Test]
    public function testDatetimeWithSize(): void
    {
        $schema = $this->schema('table');

        $schema->primary('id');
        $schema->datetime('datetime_data', size: 3);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);

        Assert::same($schema->column('datetime_data')->getInternalType(), 'datetime');
        Assert::same($schema->column('datetime_data')->getSize(), 3);
    }

    #[Test]
    #[DataProvider('fractionalCurrentTimestampProvider')]
    public function testCurrentTimestampWithSize(string $type, int $size): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->$type('target', size: $size)->nullable(false)->defaultValue(AbstractColumn::DATETIME_NOW);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);

        $saved = $this->schema('table');
        Assert::same($saved->column('target')->getSize(), $size);
        Assert::equals($saved->column('target')->getDefaultValue(), new Fragment(AbstractColumn::DATETIME_NOW));

        $saved->$type('target', size: $size)->nullable(false)->defaultValue(AbstractColumn::DATETIME_NOW);
        Assert::false($saved->getComparator()->hasChanges());

        $this->database->table('table')->insertOne(['id' => 1]);
        Assert::notNull($this->database->table('table')->select('target')->fetchAll()[0]['target']);
    }

    #[Test]
    public function testExistingCurrentTimestampWithSizeIsReflected(): void
    {
        $this->database->execute(
            'CREATE TABLE `table` (
                `id` int NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `target` datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
            )',
        );

        $schema = $this->schema('table');
        Assert::equals($schema->column('target')->getDefaultValue(), new Fragment(AbstractColumn::DATETIME_NOW));

        $schema->datetime('target', size: 6)->nullable(false)->defaultValue(AbstractColumn::DATETIME_NOW);
        Assert::false($schema->getComparator()->hasChanges());
    }

    #[Test]
    public function testAddCurrentTimestampToExistingColumnWithSize(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->datetime('target', size: 6)->nullable(false);
        $schema->save(Handler::DO_ALL);
        $this->database->table('table')->insertOne(['id' => 1, 'target' => '2026-01-01 00:00:00.123456']);

        $schema = $this->schema('table');
        $schema->datetime('target', size: 6)->nullable(false)->defaultValue(AbstractColumn::DATETIME_NOW);
        Assert::true($schema->getComparator()->hasChanges());
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);

        $saved = $this->schema('table');
        Assert::same($saved->column('target')->getSize(), 6);
        Assert::equals($saved->column('target')->getDefaultValue(), new Fragment(AbstractColumn::DATETIME_NOW));

        $this->database->table('table')->insertOne(['id' => 2]);
        Assert::same($this->database->table('table')->count(), 2);
    }

    #[Test]
    public function testChangeColumnWithCurrentTimestampKeepsPrecision(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->timestamp('target', size: 3)->nullable(false)->defaultValue(AbstractColumn::DATETIME_NOW);
        $schema->save(Handler::DO_ALL);

        $schema = $this->schema('table');
        $schema->timestamp('target', size: 3)->nullable(true)->defaultValue(AbstractColumn::DATETIME_NOW);
        Assert::true($schema->getComparator()->hasChanges());
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);

        $saved = $this->schema('table');
        Assert::same($saved->column('target')->getSize(), 3);
        Assert::true($saved->column('target')->isNullable());
        Assert::equals($saved->column('target')->getDefaultValue(), new Fragment(AbstractColumn::DATETIME_NOW));
    }

    #[Test]
    #[DataProvider('currentTimestampFragmentProvider')]
    public function testCurrentTimestampFragmentWithSizeHasNoChangesAfterSave(FragmentInterface $default): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->datetime('target', size: 6)->nullable(false)->defaultValue($default);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);

        $saved = $this->schema('table');
        Assert::same($saved->column('target')->getSize(), 6);
        $saved->datetime('target', size: 6)->nullable(false)->defaultValue($default);
        Assert::false($saved->getComparator()->hasChanges());

        $this->database->table('table')->insertOne(['id' => 1]);
        Assert::notNull($this->database->table('table')->select('target')->fetchAll()[0]['target']);
    }

    #[Test]
    #[DataProvider('expressionCurrentTimestampProvider')]
    public function testCurrentTimestampOnDateAndTime(string $type, array $size, string|FragmentInterface $default): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->$type('target', ...$size)->nullable(false)->defaultValue($default);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);

        $saved = $this->schema('table');
        Assert::equals($saved->column('target')->getDefaultValue(), new Fragment(AbstractColumn::DATETIME_NOW));
        $saved->$type('target', ...$size)->nullable(false)->defaultValue($default);
        Assert::false($saved->getComparator()->hasChanges());

        $saved->$type('target', ...$size)->nullable(true)->defaultValue($default);
        $saved->save(Handler::DO_ALL);
        SchemaAssert::sameAsInDb($saved);

        $this->database->table('table')->insertOne(['id' => 1]);
        Assert::notNull($this->database->table('table')->select('target')->fetchAll()[0]['target']);
    }

    #[Test]
    #[DataProvider('expressionCurrentTimestampProvider')]
    public function testAddAndRenameCurrentTimestampColumnOnDateAndTime(
        string $type,
        array $size,
        string|FragmentInterface $default,
    ): void {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->save(Handler::DO_ALL);
        $this->database->table('table')->insertOne(['id' => 1]);

        $schema = $this->schema('table');
        $schema->$type('target', ...$size)->nullable(false)->defaultValue($default);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
        Assert::notNull($this->database->table('table')->select('target')->fetchAll()[0]['target']);

        $schema = $this->schema('table');
        $schema->renameColumn('target', 'renamed');
        $schema->save(Handler::DO_ALL);

        $saved = $this->schema('table');
        Assert::false($saved->hasColumn('target'));
        Assert::equals($saved->column('renamed')->getDefaultValue(), new Fragment(AbstractColumn::DATETIME_NOW));
        $saved->$type('renamed', ...$size)->nullable(false)->defaultValue($default);
        Assert::false($saved->getComparator()->hasChanges());
    }

    #[Test]
    public function testExistingExpressionDefaultIsReflected(): void
    {
        $this->database->execute(
            'CREATE TABLE `table` (
                `id` int NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `target` datetime(6) NOT NULL DEFAULT (now(6))
            )',
        );

        $schema = $this->schema('table');
        Assert::equals($schema->column('target')->getDefaultValue(), new Fragment(AbstractColumn::DATETIME_NOW));

        $schema->datetime('target', size: 6)->nullable(false)->defaultValue(AbstractColumn::DATETIME_NOW);
        Assert::false($schema->getComparator()->hasChanges());
    }

    #[Test]
    public function testAlterColumnPreservesTimestampExpression(): void
    {
        $this->database->execute(
            "CREATE TABLE `table` (
                `id` int NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `created_at` datetime NOT NULL,
                `target` timestamp NOT NULL DEFAULT (ADDTIME(`created_at`, '02:00:00'))
            )",
        );

        $schema = $this->schema('table');
        $schema->column('target')->nullable(true);
        $schema->save(Handler::DO_ALL);

        Assert::true($this->fetchSchema($schema)->column('target')->isNullable());
        $this->database->table('table')->insertOne(['created_at' => '2026-01-01 12:00:00']);
        Assert::same($this->database->query('SELECT `target` FROM `table`')->fetchColumn(), '2026-01-01 14:00:00');
    }

    #[Test]
    public function testExistingZeroTimestampWithSizeIsReflected(): void
    {
        $mode = $this->database->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $this->database->execute("SET SESSION sql_mode = ''");
        try {
            $this->database->execute(
                "CREATE TABLE `table` (
                    `id` int NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    `target` timestamp(6) NOT NULL DEFAULT '0000-00-00 00:00:00.000000'
                )",
            );
        } finally {
            $this->database->execute('SET SESSION sql_mode = ?', [$mode]);
        }

        $schema = $this->schema('table');
        $schema->timestamp('target', size: 6)->nullable(false)->defaultValue(0);

        Assert::equals($schema->column('target')->getDefaultValue(), $this->schema('table')->column('target')->getDefaultValue());
        Assert::false($schema->getComparator()->hasChanges());
    }
}
