<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Firebird\Schema;

use Cycle\Database\Driver\Handler;
use Cycle\Database\Exception\HandlerException;
use Cycle\Database\Exception\SchemaException;
use Cycle\Database\Exception\StatementException\ConstrainException;
use Cycle\Testing\Database\Assert\SchemaAssert;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

/**
 * Schema changes Firebird makes its own way.
 */
#[Test]
final class FirebirdSchemaTest extends DatabaseTestCase
{
    public function typeChangeMovesTheDataToANewColumn(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'value' => 'string(32)']);
        $this->database->table('table')->insertMultiple(['value'], [['1'], ['22']]);
        $this->makeIndex('table', ['value']);

        $schema = $this->schema('table');
        $schema->integer('value')->nullable(false);
        $schema->save();

        $fetched = $this->fetchSchema($schema);
        Assert::same($fetched->column('value')->getAbstractType(), 'integer');
        Assert::false($fetched->column('value')->isNullable());
        Assert::true($fetched->hasIndex(['value']));
        Assert::same(\array_column($this->database->select('value')->from('table')->orderBy('id')->fetchAll(), 'value'), [1, 22]);
    }

    /**
     * A column added in a transaction takes no data until the transaction commits: the copy would lose it.
     */
    public function typeChangeInATransactionIsRefusedBeforeAnyChange(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'value' => 'string(32)']);
        $this->database->table('table')->insertOne(['value' => '7']);

        $schema = $this->schema('table');
        $schema->integer('value');

        $this->database->begin();
        try {
            $schema->save();
            Assert::fail('The type change has to be refused.');
        } catch (SchemaException) {
        } finally {
            $this->database->rollback();
        }

        Assert::same($this->fetchSchema($schema)->column('value')->getAbstractType(), 'string');
        Assert::same($this->database->select('value')->from('table')->fetchAll(), [['value' => '7']]);
    }

    public function shorterStringMovesTheDataToANewColumn(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'value' => 'string(255)']);
        $this->database->table('table')->insertOne(['value' => 'short']);

        $schema = $this->schema('table');
        $schema->string('value', 10);
        $schema->save();

        Assert::same($this->fetchSchema($schema)->column('value')->getSize(), 10);
        Assert::same($this->database->select('value')->from('table')->fetchAll(), [['value' => 'short']]);
    }

    public function longerStringIsAlteredInPlace(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'value' => 'string(10)', 'after' => 'integer']);

        $schema = $this->schema('table');
        $schema->string('value', 100);
        $schema->save();

        $fetched = $this->fetchSchema($schema);
        Assert::same($fetched->column('value')->getSize(), 100);
        // In place: the column keeps its position.
        Assert::same(\array_keys($fetched->getColumns()), ['id', 'value', 'after']);
    }

    public function enumIsACheckConstraint(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->enum('status', ['active', 'disabled']);
        $schema->save();

        Assert::same($this->fetchSchema($schema)->column('status')->getEnumValues(), ['active', 'disabled']);

        Expect::exception(ConstrainException::class);
        $this->database->table('table')->insertOne(['status' => 'unknown']);
    }

    public function enumValuesChange(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->enum('status', ['active', 'disabled']);
        $schema->save();

        $schema = $this->schema('table');
        $schema->enum('status', ['active', 'deleted', 'disabled']);
        $schema->save();

        Assert::same($this->fetchSchema($schema)->column('status')->getEnumValues(), ['active', 'deleted', 'disabled']);
        SchemaAssert::sameAsInDb($schema);
    }

    public function descendingIndexReadsBack(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->integer('a');
        $schema->integer('b');
        $schema->index(['a DESC', 'b DESC']);
        $schema->save(Handler::DO_ALL);

        $indexes = \array_values($this->fetchSchema($schema)->getIndexes());
        Assert::same($indexes[0]->getSort(), ['a' => 'DESC', 'b' => 'DESC']);
        SchemaAssert::sameAsInDb($schema);
    }

    public function indexMixingDirectionsIsRefused(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->integer('a');
        $schema->integer('b');
        $schema->index(['a', 'b DESC']);

        Expect::exception(SchemaException::class);
        $schema->save(Handler::DO_ALL);
    }

    public function uniqueIndexIsATargetOfAForeignKey(): void
    {
        $this->makeTable('parent', ['id' => 'primary', 'code' => 'string(8)']);
        $this->makeIndex('parent', ['code'], true);

        $schema = $this->schema('child');
        $schema->primary('id');
        $schema->string('parent_code', 8);
        $schema->foreignKey(['parent_code'])->references('parent', ['code']);
        $schema->save(Handler::DO_ALL);

        Assert::true($this->fetchSchema($schema)->hasForeignKey(['parent_code']));
        Assert::true($this->schema('parent')->index(['code'])->isUnique());

        $schema = $this->schema('parent');
        $schema->dropIndex(['code']);
        $schema = $this->schema('child');
        $schema->dropForeignKey(['parent_code']);
        $schema->save(Handler::DO_ALL);
        $schema = $this->schema('parent');
        $schema->dropIndex(['code']);
        $schema->save(Handler::DO_ALL);

        Assert::false($this->schema('parent')->hasIndex(['code']));
    }

    public function uniqueIndexOverThePrimaryKeyStaysAnIndex(): void
    {
        $this->makeTable('table', ['id' => 'primary']);
        $this->makeIndex('table', ['id'], true);

        Assert::true($this->schema('table')->index(['id'])->isUnique());
    }

    public function tableCannotBeRenamed(): void
    {
        $this->makeTable('table', ['id' => 'primary']);

        $schema = $this->schema('table');
        $schema->setName('renamed');

        Expect::exception(SchemaException::class);
        $schema->save();
    }

    public function widerStringUnderAUniqueConstraintKeepsIt(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'code' => 'string(20)']);
        $this->makeIndex('table', ['code'], true);

        $schema = $this->schema('table');
        $schema->string('code', 40);
        $schema->save();

        $fetched = $this->fetchSchema($schema);
        Assert::same($fetched->column('code')->getSize(), 40);
        Assert::true($fetched->index(['code'])->isUnique());
        SchemaAssert::sameAsInDb($schema);
    }

    public function widerIdentityKeepsThePrimaryKeyAndTheRows(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'name' => 'string']);
        $this->database->table('table')->insertOne(['name' => 'a']);

        $schema = $this->schema('table');
        $schema->bigPrimary('id');
        $schema->save();

        $fetched = $this->fetchSchema($schema);
        Assert::same($fetched->column('id')->getAbstractType(), 'bigPrimary');
        Assert::same($fetched->getPrimaryKeys(), ['id']);
        Assert::same($this->database->insert('table')->values(['name' => 'b'])->run(), 2);
    }

    public function typeChangeOfACompositeKeyMemberKeepsTheKey(): void
    {
        $schema = $this->schema('table');
        $schema->integer('a');
        $schema->integer('b');
        $schema->setPrimaryKeys(['a', 'b']);
        $schema->save();

        $schema = $this->schema('table');
        $schema->bigInteger('b');
        $schema->save();

        $fetched = $this->fetchSchema($schema);
        Assert::same($fetched->column('b')->getAbstractType(), 'bigInteger');
        Assert::same($fetched->getPrimaryKeys(), ['a', 'b']);
        Assert::same(\array_keys($fetched->getColumns()), ['a', 'b']);
    }

    public function rebuiltColumnKeepsTheForeignKeysThatReferenceIt(): void
    {
        $this->makeTable('parent', ['id' => 'primary', 'code' => 'string(10)']);
        $this->makeIndex('parent', ['code'], true);
        $this->makeTable('child', ['id' => 'primary', 'code' => 'string(10)']);
        $this->makeFK('child', 'code', 'parent', 'code');

        $schema = $this->schema('parent');
        $schema->string('code', 5);
        $schema->save();

        Assert::same($this->fetchSchema($schema)->column('code')->getSize(), 5);
        Assert::true($this->schema('parent')->index(['code'])->isUnique());
        Assert::true($this->schema('child')->hasForeignKey(['code']));
    }

    public function rebuildKeepsTheComment(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->string('body')->comment('keep me');
        $schema->save();

        $schema = $this->schema('table');
        $schema->text('body')->comment('keep me');
        $schema->save();

        Assert::same($this->fetchSchema($schema)->column('body')->getComment(), 'keep me');
        SchemaAssert::sameAsInDb($schema);
    }

    public function failedCopyLeavesTheColumnAsItWas(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'value' => 'string(10)']);
        $this->database->table('table')->insertOne(['value' => 'abc']);

        $schema = $this->schema('table');
        $schema->integer('value');

        try {
            $schema->save();
            Assert::fail('"abc" is no integer.');
        } catch (HandlerException) {
        }

        $fetched = $this->schema('table');
        Assert::same(\array_keys($fetched->getColumns()), ['id', 'value']);
        Assert::same($fetched->column('value')->getAbstractType(), 'string');
        Assert::same($this->database->select('value')->from('table')->fetchAll(), [['value' => 'abc']]);
    }

    public function indexedColumnCannotBecomeABlob(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'value' => 'string(10)']);
        $this->makeIndex('table', ['value']);

        $schema = $this->schema('table');
        $schema->text('value');

        try {
            $schema->save();
            Assert::fail('A BLOB takes no index.');
        } catch (SchemaException) {
        }

        $fetched = $this->schema('table');
        Assert::same($fetched->column('value')->getAbstractType(), 'string');
        Assert::true($fetched->hasIndex(['value']));
    }

    public function identityCannotBeAddedOrRemoved(): void
    {
        $schema = $this->schema('table');
        $schema->integer('id')->nullable(false);
        $schema->setPrimaryKeys(['id']);
        $schema->save();

        $schema = $this->schema('table');
        $schema->primary('id');

        Expect::exception(SchemaException::class);
        $schema->save();
    }

    public function stringDefaultNowStaysText(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->string('word', 10)->defaultValue('now');
        $schema->save();

        Assert::same($this->fetchSchema($schema)->column('word')->getDefaultValue(), 'now');
        SchemaAssert::sameAsInDb($schema);
    }

    public function systemTablesAndOverlongNamesAreNoTables(): void
    {
        $handler = $this->database->getDriver()->getSchemaHandler();

        Assert::false($handler->hasTable('RDB$RELATIONS'));
        Assert::false($handler->hasTable(\str_repeat('x', 64)));
    }
}
