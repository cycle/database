<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\MySQL\Schema;

use Cycle\Database\Driver\Handler;
use Cycle\Database\Exception\HandlerException;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Schema\AbstractColumn;
use Cycle\Database\Tests\Feature\Common\Schema\DatetimeColumnTest as CommonClass;
use Cycle\Testing\Database\Assert\SchemaAssert;
use Cycle\Testing\Database\Attribute\OnlyDriver;
use Cycle\Testing\Database\Driver;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[OnlyDriver(Driver::MySQL)]
final class DatetimeColumnTest extends CommonClass
{
    public static function fractionalCurrentTimestampProvider(): iterable
    {
        yield 'datetime(6)' => ['datetime', 6];
        yield 'datetime(3)' => ['datetime', 3];
        yield 'timestamp(6)' => ['timestamp', 6];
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
    public function testCurrentTimestampFragmentWithSizeHasNoChangesAfterSave(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->datetime('target', size: 6)->nullable(false)->defaultValue(new Fragment('CURRENT_TIMESTAMP(6)'));
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);

        $saved = $this->schema('table');
        $saved->datetime('target', size: 6)->nullable(false)->defaultValue(new Fragment('CURRENT_TIMESTAMP(6)'));
        Assert::false($saved->getComparator()->hasChanges());
    }
}
