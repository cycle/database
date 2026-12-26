<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Schema;

use Cycle\Database\Exception\HandlerException;
use Cycle\Database\Schema\Reflector;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

#[Test]
final class RebuildColumnTest extends DatabaseTestCase
{
    public function changesTheTypeOfAColumnInACompositeForeignKey(): void
    {
        $this->createParent();
        $child = $this->schema('child');
        $child->primary('id');
        $child->integer('a');
        $child->integer('b');
        $child->foreignKey(['a', 'b'], false)->references('parent', ['x', 'y']);
        $child->save();

        $child = $this->schema('child');
        $child->double('b');
        $child->save();

        $child = $this->schema('child');
        Assert::same($child->column('b')->getAbstractType(), 'double');
        Assert::count($child->getForeignKeys(), 1);
        Assert::same($child->foreignKey(['a', 'b'])->getForeignKeys(), ['x', 'y']);
    }

    public function changesTheTypeOfAColumnInACompositeUniqueIndex(): void
    {
        $table = $this->schema('table');
        $table->primary('id');
        $table->integer('a');
        $table->integer('b');
        $table->index(['a', 'b'])->unique();
        $table->save();

        $table = $this->schema('table');
        $table->string('b', 20);
        $table->save();

        $table = $this->schema('table');
        Assert::same($table->column('b')->getAbstractType(), 'string');
        Assert::true($table->index(['a', 'b'])->isUnique());
    }

    public function changesTheTypeOfAColumnInACompositeIndex(): void
    {
        $table = $this->schema('table');
        $table->primary('id');
        $table->integer('a');
        $table->integer('b');
        $table->index(['a', 'b']);
        $table->save();

        $table = $this->schema('table');
        $table->string('b', 20);
        $table->save();

        $table = $this->schema('table');
        Assert::same($table->column('b')->getAbstractType(), 'string');
        Assert::true($table->hasIndex(['a', 'b']));
    }

    public function changesTheTypeOfAPrimaryKeyColumn(): void
    {
        $table = $this->schema('table');
        $table->integer('id')->nullable(false);
        $table->integer('a');
        $table->setPrimaryKeys(['id']);
        $table->save();

        $table = $this->schema('table');
        $table->string('id', 20)->nullable(false);
        $table->save();

        $table = $this->schema('table');
        Assert::same($table->column('id')->getAbstractType(), 'string');
        Assert::same($table->getPrimaryKeys(), ['id']);
    }

    public function changesTheTypeOfAColumnInACompositePrimaryKey(): void
    {
        $this->createParent();

        $parent = $this->schema('parent');
        $parent->string('y', 20)->nullable(false);
        $parent->save();

        $parent = $this->schema('parent');
        Assert::same($parent->column('y')->getAbstractType(), 'string');
        Assert::same($parent->getPrimaryKeys(), ['x', 'y']);
    }

    public function changesTheTypeOfAReferencedColumn(): void
    {
        $this->createParent();
        $child = $this->schema('child');
        $child->primary('id');
        $child->integer('a');
        $child->integer('b');
        $child->foreignKey(['a', 'b'], false)->references('parent', ['x', 'y']);
        $child->save();

        $parent = $this->schema('parent');
        $parent->double('y')->nullable(false);
        $parent->save();

        Assert::same($this->schema('parent')->column('y')->getAbstractType(), 'double');
        Assert::same($this->schema('parent')->getPrimaryKeys(), ['x', 'y']);
        Assert::count($this->schema('child')->getForeignKeys(), 1);
        Assert::same($this->schema('child')->foreignKey(['a', 'b'])->getForeignKeys(), ['x', 'y']);
    }

    public function changesTheTypeOfAColumnReferencedFromItsOwnTable(): void
    {
        $table = $this->schema('table');
        $table->integer('id')->nullable(false);
        $table->integer('parent_id')->nullable(true);
        $table->setPrimaryKeys(['id']);
        $table->foreignKey(['parent_id'], false)->references('table', ['id']);
        $table->save();

        $table = $this->schema('table');
        $table->double('id')->nullable(false);
        $table->save();

        $table = $this->schema('table');
        Assert::same($table->column('id')->getAbstractType(), 'double');
        Assert::same($table->getPrimaryKeys(), ['id']);
        Assert::same($table->foreignKey(['parent_id'])->getForeignKeys(), ['id']);
    }

    public function keepsTheKeysWhenAValueDoesNotConvert(): void
    {
        $parent = $this->schema('parent');
        $parent->integer('x')->nullable(false);
        $parent->string('y', 10)->nullable(false);
        $parent->integer('z');
        $parent->setPrimaryKeys(['x', 'y']);
        $parent->index(['y', 'z'])->unique();
        $parent->save();
        $this->createChild('string', 'CASCADE');
        $this->database->table('parent')->insertMultiple(['x', 'y', 'z'], [[1, '10', 1], [2, 'abc', 2]]);

        $parent = $this->schema('parent');
        $parent->integer('y')->nullable(false);
        $error = null;
        try {
            $parent->save();
        } catch (HandlerException $error) {
        }

        Assert::instanceOf($error, HandlerException::class);
        $parent = $this->schema('parent');
        Assert::same(\array_keys($parent->getColumns()), ['x', 'y', 'z']);
        Assert::same($parent->column('y')->getAbstractType(), 'string');
        Assert::same($parent->getPrimaryKeys(), ['x', 'y']);
        Assert::true($parent->index(['y', 'z'])->isUnique());
        Assert::same($this->schema('child')->foreignKey(['a', 'b'])->getDeleteRule(), 'CASCADE');
    }

    public function keepsTheKeysWhenANullDoesNotFitNotNull(): void
    {
        $parent = $this->schema('parent');
        $parent->integer('x')->nullable(false);
        $parent->integer('y')->nullable(true);
        $parent->setPrimaryKeys(['x']);
        $parent->index(['x', 'y'])->unique();
        $parent->save();
        $this->database->table('parent')->insertOne(['x' => 1, 'y' => null]);

        $parent = $this->schema('parent');
        $parent->double('y')->nullable(false);
        $error = null;
        try {
            $parent->save();
        } catch (HandlerException $error) {
        }

        Assert::instanceOf($error, HandlerException::class);
        $parent = $this->schema('parent');
        Assert::same(\array_keys($parent->getColumns()), ['x', 'y']);
        Assert::same($parent->column('y')->getAbstractType(), 'integer');
        Assert::true($parent->index(['x', 'y'])->isUnique());
    }

    public function changesAKeyAndTheForeignKeysOverItInOneSync(): void
    {
        $parent = $this->schema('parent');
        $parent->integer('id')->nullable(false);
        $parent->setPrimaryKeys(['id']);
        $parent->save();
        $child = $this->schema('child');
        $child->primary('id');
        $child->integer('parent_id');
        $child->foreignKey(['parent_id'], false)->references('parent', ['id'])->onDelete('CASCADE');
        $child->save();
        $this->database->table('parent')->insertOne(['id' => 7]);
        $this->database->table('child')->insertOne(['parent_id' => 7]);

        $parent = $this->schema('parent');
        $parent->string('id', 36)->nullable(false);
        $child = $this->schema('child');
        $child->string('parent_id', 36);
        $reflector = new Reflector();
        $reflector->addTable($parent);
        $reflector->addTable($child);
        $reflector->run();

        Assert::same($this->schema('parent')->column('id')->getAbstractType(), 'string');
        Assert::same($this->schema('parent')->getPrimaryKeys(), ['id']);
        $child = $this->schema('child');
        Assert::same($child->column('parent_id')->getAbstractType(), 'string');
        Assert::same($child->foreignKey(['parent_id'])->getDeleteRule(), 'CASCADE');
        Assert::same($this->database->table('child')->select('parent_id')->fetchAll(), [['parent_id' => '7']]);
    }

    public function changesAKeyAndTheForeignKeysOverItWhileTheirTableIsRenamed(): void
    {
        $parent = $this->schema('parent');
        $parent->integer('id')->nullable(false);
        $parent->setPrimaryKeys(['id']);
        $parent->save();
        $child = $this->schema('child');
        $child->primary('id');
        $child->integer('parent_id');
        $child->foreignKey(['parent_id'], false)->references('parent', ['id']);
        $child->save();

        $parent = $this->schema('parent');
        $parent->string('id', 36)->nullable(false);
        $child = $this->schema('child');
        $child->string('parent_id', 36);
        $child->setName('kid');
        $reflector = new Reflector();
        $reflector->addTable($parent);
        $reflector->addTable($child);
        $reflector->run();

        $kid = $this->schema('kid');
        Assert::same($kid->column('parent_id')->getAbstractType(), 'string');
        Assert::same($kid->foreignKey(['parent_id'])->getForeignTable(), 'parent');
        Assert::count($kid->getForeignKeys(), 1);
    }

    public function failsWhenAForeignKeyOfAnotherTableDoesNotFitTheNewType(): void
    {
        $parent = $this->schema('parent');
        $parent->integer('id')->nullable(false);
        $parent->setPrimaryKeys(['id']);
        $parent->save();
        $child = $this->schema('child');
        $child->primary('id');
        $child->integer('parent_id');
        $child->foreignKey(['parent_id'], false)->references('parent', ['id']);
        $child->save();

        $parent = $this->schema('parent');
        $parent->string('id', 36)->nullable(false);

        Expect::exception(HandlerException::class);

        $parent->save();
    }

    public function keepsTheDataTheRulesAndTheNameOfTheKey(): void
    {
        $this->database->execute(
            'CREATE TABLE "parent" ("x" NUMBER(10) NOT NULL, "y" NUMBER(10) NOT NULL, "u" NUMBER(10),'
            . ' CONSTRAINT "parent_pk" PRIMARY KEY ("x", "y"), CONSTRAINT "parent_u" UNIQUE ("u", "y"))',
        );
        $this->createChild('integer', 'SET NULL');
        $this->database->execute(
            'ALTER TABLE "child" ADD CONSTRAINT "child_u" FOREIGN KEY ("b", "a") REFERENCES "parent" ("u", "y") ON DELETE CASCADE',
        );
        $this->database->table('parent')->insertOne(['x' => 2, 'y' => 2, 'u' => 2]);
        $this->database->table('child')->insertOne(['a' => 2, 'b' => 2]);
        $this->database->table('child')->insertOne(['a' => null, 'b' => null]);

        $parent = $this->schema('parent');
        $parent->double('y')->nullable(false);
        $parent->save();

        $parent = $this->schema('parent');
        Assert::same($parent->column('y')->getAbstractType(), 'double');
        Assert::same($parent->getPrimaryKeys(), ['x', 'y']);
        Assert::same(
            $this->database->query('SELECT "CONSTRAINT_NAME" FROM "USER_CONSTRAINTS" WHERE "TABLE_NAME" = \'parent\''
                . ' AND "CONSTRAINT_TYPE" IN (\'P\', \'U\') ORDER BY "CONSTRAINT_NAME"')->fetchAll(\PDO::FETCH_COLUMN),
            ['parent_pk', 'parent_u'],
        );
        $child = $this->schema('child');
        Assert::count($child->getForeignKeys(), 2);
        Assert::same($child->getForeignKeys()['child_u']->getDeleteRule(), 'CASCADE');
        Assert::same($child->foreignKey(['a', 'b'])->getDeleteRule(), 'SET NULL');
        Assert::same($this->database->table('parent')->count(), 1);
        Assert::same($this->database->table('child')->count(), 2);
    }

    public function changesAKeyAndAForeignKeyOfItsOwnTableInOneSave(): void
    {
        $table = $this->schema('table');
        $table->integer('parent_id')->nullable(true);
        $table->integer('id')->nullable(false);
        $table->setPrimaryKeys(['id']);
        $table->foreignKey(['parent_id'], false)->references('table', ['id']);
        $table->save();
        $this->database->table('table')->insertMultiple(['id', 'parent_id'], [[1, null], [2, 1]]);

        $table = $this->schema('table');
        $table->string('parent_id', 36)->nullable(true);
        $table->string('id', 36)->nullable(false);
        $table->save();

        $table = $this->schema('table');
        Assert::same($table->column('id')->getAbstractType(), 'string');
        Assert::same($table->column('parent_id')->getAbstractType(), 'string');
        Assert::same($table->getPrimaryKeys(), ['id']);
        Assert::same($table->foreignKey(['parent_id'])->getForeignKeys(), ['id']);
        Assert::false($table->getComparator()->hasChanges());
    }

    public function failsTheSyncWhenAForeignKeyOfAnotherTableDoesNotFollow(): void
    {
        $parent = $this->schema('parent');
        $parent->integer('id')->nullable(false);
        $parent->setPrimaryKeys(['id']);
        $parent->save();
        $child = $this->schema('child');
        $child->primary('id');
        $child->integer('parent_id');
        $child->foreignKey(['parent_id'], false)->references('parent', ['id']);
        $child->save();

        $parent = $this->schema('parent');
        $parent->string('id', 36)->nullable(false);
        $reflector = new Reflector();
        $reflector->addTable($parent);
        $reflector->addTable($this->schema('child'));
        $error = null;
        try {
            $reflector->run();
        } catch (HandlerException $error) {
        }

        Assert::instanceOf($error, HandlerException::class);
        $other = $this->schema('other');
        $other->primary('id');
        $other->save();
        Assert::true($this->schema('other')->exists());
    }

    private function createChild(string $type, string $rule): void
    {
        $child = $this->schema('child');
        $child->primary('id');
        $child->integer('a');
        $child->{$type}('b');
        $child->foreignKey(['a', 'b'], false)->references('parent', ['x', 'y'])->onDelete($rule);
        $child->save();
    }

    private function createParent(): void
    {
        $parent = $this->schema('parent');
        $parent->integer('x')->nullable(false);
        $parent->integer('y')->nullable(false);
        $parent->setPrimaryKeys(['x', 'y']);
        $parent->save();
    }
}
