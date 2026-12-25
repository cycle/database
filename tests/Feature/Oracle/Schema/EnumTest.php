<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Schema;

use Cycle\Database\Exception\StatementException\ConstrainException;
use Cycle\Testing\Database\Assert\SchemaAssert;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

/**
 * An enum is a VARCHAR2 column with a `CHECK ("column" IN (…))` constraint.
 */
#[Test]
final class EnumTest extends DatabaseTestCase
{
    public function readsValuesFromTheCheckConstraint(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->enum('status', ['active', "it's", 'disabled'])->defaultValue('active');
        $schema->save();

        SchemaAssert::sameAsInDb($schema);

        $column = $this->schema('table')->column('status');
        Assert::same($column->getAbstractType(), 'enum');
        Assert::same($column->getEnumValues(), ['active', 'disabled', "it's"]);
        Assert::same($column->getInternalType(), 'varchar2');
        Assert::same($column->getSize(), 8);
    }

    public function rejectsAnotherValue(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'status' => "enum(active,disabled)"]);

        Expect::exception(ConstrainException::class);

        $this->database->table('table')->insertOne(['status' => 'deleted']);
    }

    public function changesTheValues(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->enum('status', ['a', 'b']);
        $schema->save();

        $schema = $this->schema('table');
        $schema->enum('status', ['a', 'b', 'longer']);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);
        Assert::same($this->schema('table')->column('status')->getEnumValues(), ['a', 'b', 'longer']);

        $this->database->table('table')->insertOne(['status' => 'longer']);
    }

    public function plainCheckIsNoEnum(): void
    {
        $this->database->getDriver()->execute(
            'CREATE TABLE "table" ("id" NUMBER(10) PRIMARY KEY, "code" VARCHAR2(8 CHAR) CHECK (LENGTH("code") > 2))',
        );

        Assert::same($this->schema('table')->column('code')->getAbstractType(), 'string');
    }
}
