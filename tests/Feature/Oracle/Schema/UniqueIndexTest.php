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
 * A unique constraint gets an index of its own: Oracle would back it with any index over the same
 * columns, and the index would not read back.
 */
#[Test]
final class UniqueIndexTest extends DatabaseTestCase
{
    public function createsAUniqueIndexOverThePrimaryKeyInAnotherOrder(): void
    {
        $schema = $this->schema('table');
        $schema->integer('id')->nullable(false);
        $schema->integer('type_id')->nullable(false);
        $schema->setPrimaryKeys(['id', 'type_id']);
        $schema->index(['type_id', 'id'])->unique();
        $schema->save();

        SchemaAssert::sameAsInDb($schema);
        Assert::true($this->schema('table')->index(['type_id', 'id'])->isUnique());
        Assert::same($this->constraintIndexes('table'), [
            $schema->index(['type_id', 'id'])->getName() => $schema->index(['type_id', 'id'])->getName(),
        ]);
    }

    public function dropsAUniqueIndexOverThePrimaryKeyInAnotherOrder(): void
    {
        $schema = $this->schema('table');
        $schema->integer('id')->nullable(false);
        $schema->integer('type_id')->nullable(false);
        $schema->setPrimaryKeys(['id', 'type_id']);
        $schema->index(['type_id', 'id'])->unique();
        $schema->save();

        $schema = $this->schema('table');
        $schema->dropIndex(['type_id', 'id']);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);
        Assert::same($this->schema('table')->getPrimaryKeys(), ['id', 'type_id']);
        Assert::same($this->constraintIndexes('table'), []);
    }

    public function addsAUniqueIndexToARenamedTable(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->integer('a');
        $schema->save();

        $schema = $this->schema('table');
        $schema->index(['a'])->unique();
        $schema->setName('renamed');
        $schema->save();

        Assert::true($this->schema('renamed')->index(['a'])->isUnique());
    }

    public function addsAnIndexToARenamedTable(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->integer('a');
        $schema->save();

        $schema = $this->schema('table');
        $schema->index(['a'])->sort(['a' => 'DESC']);
        $schema->setName('renamed');
        $schema->save();

        Assert::true($this->schema('renamed')->hasIndex(['a DESC']));
    }

    public function switchesTheUniquenessOfAnIndexOverThePrimaryKeyInAnotherOrder(): void
    {
        $schema = $this->schema('table');
        $schema->integer('id')->nullable(false);
        $schema->integer('type_id')->nullable(false);
        $schema->setPrimaryKeys(['id', 'type_id']);
        $schema->index(['type_id', 'id']);
        $schema->save();

        foreach ([true, false, true] as $unique) {
            $schema = $this->schema('table');
            $schema->index(['type_id', 'id'])->unique($unique);
            $schema->save();

            SchemaAssert::sameAsInDb($schema);
            Assert::same($this->schema('table')->index(['type_id', 'id'])->isUnique(), $unique);
        }
    }

    public function makesTheIndexOfAConstraintInvisibleNextToAnIndexOverTheSameColumns(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->integer('a')->nullable(false);
        $schema->integer('b')->nullable(false);
        $schema->save();
        $this->database->execute('CREATE INDEX "table_ab" ON "table" ("a", "b")');

        $index = $this->schema('table')->index(['a', 'b'])->unique()->setName('table_uq');
        $this->database->getDriver()->getSchemaHandler()->createIndex($this->schema('table'), $index);

        Assert::same($this->constraintIndexes('table'), ['table_uq' => 'table_uq']);
        Assert::same(
            $this->database->query('SELECT "VISIBILITY" FROM "USER_INDEXES" WHERE "INDEX_NAME" = ?', ['table_uq'])->fetchColumn(),
            'INVISIBLE',
        );
        $this->database->table('table')->insertOne(['a' => 1, 'b' => 1]);
        Expect::exception(ConstrainException::class);
        $this->database->table('table')->insertOne(['a' => 1, 'b' => 1]);
    }

    /**
     * @return array<string, string> Unique constraint name => the name of the index behind it.
     */
    private function constraintIndexes(string $table): array
    {
        $rows = $this->database->query(
            'SELECT "CONSTRAINT_NAME", "INDEX_NAME" FROM "USER_CONSTRAINTS" '
            . 'WHERE "TABLE_NAME" = ? AND "CONSTRAINT_TYPE" = \'U\' ORDER BY "CONSTRAINT_NAME"',
            [$table],
        )->fetchAll();

        return \array_column($rows, 'INDEX_NAME', 'CONSTRAINT_NAME');
    }
}
