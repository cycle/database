<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\SQLite\Schema;

use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;

/**
 * SQLite has no catalog for CHECK constraints, so enum values are parsed from `sqlite_master.sql`,
 * which holds the table SQL as it was written (or, on builds like DoltLite, in a canonical form).
 */
#[Test]
final class EnumIntrospectionTest extends DatabaseTestCase
{
    public function readsValuesWithSeparatorsAndQuotes(): void
    {
        $schema = $this->database->table('enums')->getSchema();
        $schema->primary('id');
        $schema->enum('status', ['a,b', "it's", 'x)', 'plain']);
        $schema->save();

        $column = $this->database->table('enums')->getSchema()->column('status');

        Assert::same($column->getEnumValues(), ['a,b', "it's", 'x)', 'plain']);
    }

    #[DataSet([<<<'SQL'
        CREATE TABLE enums( "id" integer PRIMARY KEY NOT NULL, "status" enum(8) NULL DEFAULT 'x' CHECK("status" IN('x', 'y')), "name" text)
        SQL], 'single line without spaces before brackets')]
    #[DataSet([<<<'SQL'
        CREATE TABLE enums (
            id integer PRIMARY KEY NOT NULL,
            status enum(8) NULL CHECK (status IN ('x', 'y')),
            name text
        )
        SQL], 'unquoted column name')]
    #[DataSet([<<<'SQL'
        CREATE TABLE enums (
            "id" integer PRIMARY KEY NOT NULL,
            "status" enum(8) NULL
                CHECK ( "status" in ( 'x' ,
                    'y' ) ),
            "name" text
        )
        SQL], 'constraint spread over lines')]
    public function readsValuesFromTableSqlNotWrittenByCycle(string $sql): void
    {
        $this->database->getDriver()->execute($sql);

        $column = $this->database->table('enums')->getSchema()->column('status');

        Assert::same($column->getAbstractType(), 'enum');
        Assert::same($column->getEnumValues(), ['x', 'y']);
    }

    public function doesNotTakeValuesOfColumnWhoseNameEndsWithTheSameName(): void
    {
        $this->database->getDriver()->execute(<<<'SQL'
            CREATE TABLE enums (id integer PRIMARY KEY NOT NULL, my_kind enum(4) CHECK (my_kind IN ('c', 'd')), kind enum(4) CHECK (kind IN ('a', 'b')))
            SQL);

        $schema = $this->database->table('enums')->getSchema();

        Assert::same($schema->column('kind')->getEnumValues(), ['a', 'b']);
        Assert::same($schema->column('my_kind')->getEnumValues(), ['c', 'd']);
    }

    public function skipsConstraintWithExtraConditionOnLongValueList(): void
    {
        $values = \implode(', ', \array_fill(0, 20, "'it''s'"));
        $this->database->getDriver()->execute(<<<SQL
            CREATE TABLE enums (id integer PRIMARY KEY NOT NULL, status enum(8) CHECK (status IN ({$values}) OR status IS NULL), CHECK (status IN ('x', 'y')))
            SQL);

        $column = $this->database->table('enums')->getSchema()->column('status');

        Assert::same($column->getEnumValues(), ['x', 'y']);
    }
}
