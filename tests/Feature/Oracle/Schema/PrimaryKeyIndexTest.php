<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Schema;

use Cycle\Testing\Database\Assert\SchemaAssert;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Test;

/**
 * Oracle refuses a second index on the column list of the primary key (ORA-01408); the driver makes
 * that index invisible.
 */
#[Test]
final class PrimaryKeyIndexTest extends DatabaseTestCase
{
    public function createsAnIndexOverThePrimaryKey(): void
    {
        $schema = $this->schema('table');
        $schema->integer('id')->nullable(false);
        $schema->integer('type_id')->nullable(false);
        $schema->setPrimaryKeys(['id', 'type_id']);
        $schema->index(['id', 'type_id']);
        $schema->index(['type_id', 'id']);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);
        Assert::false($this->schema('table')->index(['id', 'type_id'])->isUnique());
        Assert::same($this->visibility('table'), [
            $schema->index(['id', 'type_id'])->getName() => 'INVISIBLE',
            $schema->index(['type_id', 'id'])->getName() => 'VISIBLE',
        ]);
    }

    public function addsAnIndexOverThePrimaryKeyOfAnExistingTable(): void
    {
        $schema = $this->schema('table');
        $schema->integer('id')->nullable(false);
        $schema->integer('type_id')->nullable(false);
        $schema->setPrimaryKeys(['id', 'type_id']);
        $schema->save();

        $schema = $this->schema('table');
        $schema->index(['id', 'type_id']);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);
        Assert::same($this->visibility('table'), [$schema->index(['id', 'type_id'])->getName() => 'INVISIBLE']);
    }

    public function createsAForeignKeyOverThePrimaryKey(): void
    {
        $parent = $this->schema('parent');
        $parent->integer('id')->nullable(false);
        $parent->integer('type_id')->nullable(false);
        $parent->setPrimaryKeys(['id', 'type_id']);
        $parent->save();

        $schema = $this->schema('child');
        $schema->integer('id')->nullable(false);
        $schema->integer('type_id')->nullable(false);
        $schema->setPrimaryKeys(['id', 'type_id']);
        $schema->foreignKey(['id', 'type_id'])->references('parent', ['id', 'type_id']);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);
        Assert::true($this->schema('child')->hasIndex(['id', 'type_id']));

        $this->database->table('parent')->insertOne(['id' => 1, 'type_id' => 2]);
        $this->database->table('child')->insertOne(['id' => 1, 'type_id' => 2]);
        Assert::same($this->database->table('child')->count(), 1);
    }

    public function createsAForeignKeyOverASingleColumnPrimaryKey(): void
    {
        $parent = $this->schema('parent');
        $parent->primary('id');
        $parent->save();

        $schema = $this->schema('child');
        $schema->integer('id')->nullable(false);
        $schema->setPrimaryKeys(['id']);
        $schema->foreignKey(['id'])->references('parent', ['id']);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);
        Assert::same($this->visibility('child'), [$schema->index(['id'])->getName() => 'INVISIBLE']);
    }

    public function keepsADescendingIndexOverThePrimaryKeyVisible(): void
    {
        $schema = $this->schema('table');
        $schema->integer('id')->nullable(false);
        $schema->integer('type_id')->nullable(false);
        $schema->setPrimaryKeys(['id', 'type_id']);
        $schema->index(['id', 'type_id'])->sort(['type_id' => 'desc']);
        $schema->save();

        Assert::same(\array_values($this->visibility('table')), ['VISIBLE']);
    }

    /**
     * @return array<string, string> Index name => visibility, without the primary key index.
     */
    private function visibility(string $table): array
    {
        $rows = $this->database->query(
            'SELECT "INDEX_NAME", "VISIBILITY" FROM "USER_INDEXES" "i" WHERE "TABLE_NAME" = ? '
            . 'AND NOT EXISTS (SELECT 1 FROM "USER_CONSTRAINTS" "c" WHERE "c"."INDEX_NAME" = "i"."INDEX_NAME" '
            . 'AND "c"."CONSTRAINT_TYPE" = \'P\') ORDER BY "INDEX_NAME"',
            [$table],
        )->fetchAll();

        return \array_column($rows, 'VISIBILITY', 'INDEX_NAME');
    }
}
