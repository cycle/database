<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Schema;

use Cycle\Testing\Database\Assert\SchemaAssert;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * How each abstract type is stored, and that the dictionary reads it back the same.
 */
#[Test]
final class ColumnTypesTest extends DatabaseTestCase
{
    public static function typeProvider(): iterable
    {
        // abstract type, declared arguments, internal type, size, abstract type read back
        yield 'boolean' => ['boolean', [], 'number', 1, 'boolean'];
        yield 'tinyInteger' => ['tinyInteger', [], 'number', 3, 'tinyInteger'];
        yield 'smallInteger' => ['smallInteger', [], 'number', 5, 'smallInteger'];
        yield 'integer' => ['integer', [], 'number', 10, 'integer'];
        yield 'bigInteger' => ['bigInteger', [], 'number', 19, 'bigInteger'];
        yield 'string' => ['string', [64], 'varchar2', 64, 'string'];
        yield 'text' => ['text', [], 'clob', 0, 'text'];
        yield 'longText' => ['longText', [], 'clob', 0, 'text'];
        yield 'json' => ['json', [], 'clob', 0, 'text'];
        yield 'double' => ['double', [], 'float', 126, 'double'];
        yield 'float' => ['float', [], 'float', 63, 'float'];
        yield 'date' => ['date', [], 'date', 0, 'date'];
        yield 'time is text' => ['time', [], 'varchar2', 8, 'string'];
        yield 'datetime' => ['datetime', [], 'timestamp', 0, 'timestamp'];
        yield 'datetime with fractions' => ['datetime', [6], 'timestamp', 6, 'timestamp'];
        yield 'binary' => ['binary', [], 'blob', 0, 'binary'];
        yield 'uuid' => ['uuid', [], 'varchar2', 36, 'string'];
    }

    #[DataProvider('typeProvider')]
    public function storesTheTypeAndReadsItBack(
        string $type,
        array $arguments,
        string $internalType,
        int $size,
        string $readType,
    ): void {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->{$type}('value', ...$arguments);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);

        $column = $this->schema('table')->column('value');
        Assert::same($column->getInternalType(), $internalType);
        Assert::same($column->getSize(), $size);
        Assert::same($column->getAbstractType(), $readType);
    }

    public function decimalKeepsPrecisionAndScale(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->decimal('value', 12, 4);
        $schema->save();

        $column = $this->schema('table')->column('value');
        Assert::same($column->getAbstractType(), 'decimal');
        Assert::same($column->getPrecision(), 12);
        Assert::same($column->getScale(), 4);
    }

    public function primaryKeyIsAnIdentity(): void
    {
        $schema = $this->schema('table');
        $schema->bigPrimary('id');
        $schema->save();

        $column = $this->schema('table')->column('id');
        Assert::same($column->getAbstractType(), 'bigPrimary');
        Assert::same($this->schema('table')->getPrimaryKeys(), ['id']);
    }

    public function stringIsSizedInCharacters(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'name' => 'string(3)']);

        $this->database->table('table')->insertOne(['name' => 'жжж']);

        Assert::same($this->database->select('name')->from('table')->fetchAll(), [['name' => 'жжж']]);
    }

    public function commentIsReadBack(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->string('name')->comment('Имя');
        $schema->save();

        Assert::same($this->schema('table')->column('name')->getComment(), 'Имя');
    }
}
