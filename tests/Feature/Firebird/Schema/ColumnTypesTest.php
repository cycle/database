<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Firebird\Schema;

use Cycle\Database\Injection\Parameter;
use Cycle\Testing\Database\Assert\SchemaAssert;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;

/**
 * Abstract types map to Firebird types and read back as the same abstract types.
 */
#[Test]
final class ColumnTypesTest extends DatabaseTestCase
{
    #[DataSet(['primary', 'INTEGER', 'primary'])]
    #[DataSet(['bigPrimary', 'BIGINT', 'bigPrimary'])]
    #[DataSet(['boolean', 'BOOLEAN', 'boolean'])]
    #[DataSet(['tinyInteger', 'SMALLINT', 'smallInteger'])]
    #[DataSet(['smallInteger', 'SMALLINT', 'smallInteger'])]
    #[DataSet(['integer', 'INTEGER', 'integer'])]
    #[DataSet(['bigInteger', 'BIGINT', 'bigInteger'])]
    #[DataSet(['text', 'BLOB SUB_TYPE TEXT', 'text'])]
    #[DataSet(['json', 'BLOB SUB_TYPE TEXT', 'text'])]
    #[DataSet(['double', 'DOUBLE PRECISION', 'double'])]
    #[DataSet(['float', 'FLOAT', 'float'])]
    #[DataSet(['datetime', 'TIMESTAMP', 'datetime'])]
    #[DataSet(['date', 'DATE', 'date'])]
    #[DataSet(['time', 'TIME', 'time'])]
    #[DataSet(['binary', 'BLOB SUB_TYPE BINARY', 'binary'])]
    #[DataSet(['uuid', 'VARCHAR(36)', 'string'])]
    public function abstractTypeReadsBack(string $type, string $sql, string $readBack): void
    {
        $schema = $this->schema('table');
        $schema->primary('pk');
        $type === 'primary' || $type === 'bigPrimary'
            ? $schema->dropColumn('pk')->{$type}('column')
            : $schema->{$type}('column');
        $schema->save();

        $column = $this->fetchSchema($schema)->column('column');

        Assert::same($column->getAbstractType(), $readBack);
        Assert::true(\str_contains($column->sqlStatement($this->database->getDriver()), $sql));
        SchemaAssert::sameAsInDb($schema);
    }

    public function decimalKeepsPrecisionAndScale(): void
    {
        $schema = $this->schema('table');
        $schema->decimal('small', 4, 2);
        $schema->decimal('large', 18, 4);
        $schema->save();

        $fetched = $this->fetchSchema($schema);

        Assert::same([$fetched->column('small')->getPrecision(), $fetched->column('small')->getScale()], [4, 2]);
        Assert::same([$fetched->column('large')->getPrecision(), $fetched->column('large')->getScale()], [18, 4]);
        SchemaAssert::sameAsInDb($schema);
    }

    public function stringKeepsItsLength(): void
    {
        $schema = $this->schema('table');
        $schema->string('name', 100);
        $schema->save();

        Assert::same($this->fetchSchema($schema)->column('name')->getSize(), 100);
    }

    public function datetimePrecisionIsDropped(): void
    {
        $schema = $this->schema('table');
        $schema->datetime('at', 6);
        $schema->save();

        Assert::same($this->fetchSchema($schema)->column('at')->getSize(), 0);
        SchemaAssert::sameAsInDb($schema);
    }

    public function valuesRoundTrip(): void
    {
        $this->makeTable('table', [
            'id' => 'primary',
            'flag' => 'boolean',
            'amount' => 'decimal(10,2)',
            'text' => 'text',
            'bytes' => 'binary',
            'at' => 'datetime',
            'day' => 'date',
            'clock' => 'time',
        ]);

        $bytes = \random_bytes(64) . "\0";
        $long = \str_repeat('Ünïcødé ', 5000);
        $this->database->table('table')->insertOne([
            'flag' => true,
            'amount' => '12.34',
            'text' => $long,
            'bytes' => new Parameter($bytes, \PDO::PARAM_LOB),
            'at' => new \DateTimeImmutable('2026-12-26 10:20:30', new \DateTimeZone('UTC')),
            'day' => '2026-12-26',
            'clock' => '10:20:30',
        ]);

        $row = $this->database->select()->from('table')->fetchAll()[0];

        Assert::same($row['flag'], true);
        Assert::same($row['amount'], '12.34');
        Assert::same($row['text'], $long);
        Assert::same($row['bytes'], $bytes);
        Assert::same($row['at'], '2026-12-26 10:20:30');
        Assert::same($row['day'], '2026-12-26');
        Assert::same($row['clock'], '10:20:30');
    }

    public function commentReadsBack(): void
    {
        $schema = $this->schema('table');
        $schema->string('name')->comment('The name');
        $schema->save();

        Assert::same($this->fetchSchema($schema)->column('name')->getComment(), 'The name');
    }
}
