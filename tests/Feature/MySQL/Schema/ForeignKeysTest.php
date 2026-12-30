<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\MySQL\Schema;

use Cycle\Database\Driver\Handler;
use Cycle\Database\Exception\HandlerException;
use Cycle\Database\Schema\AbstractForeignKey;
use Cycle\Database\Schema\AbstractTable;
use Cycle\Database\Tests\Feature\Common\Schema\ForeignKeysTest as CommonClass;
use Cycle\Testing\Database\Assert\SchemaAssert;
use Testo\Assert;
use Testo\Test;

final class ForeignKeysTest extends CommonClass
{
    #[Test]
    public function testDisableForeignKeyConstraints(): void
    {
        $schema = $this->schema('schema');

        $result = $schema->getDriver()->query('SELECT @@foreign_key_checks;')->fetch();
        Assert::same((int) $result['@@foreign_key_checks'], 1);

        $schema->getDriver()->getSchemaHandler()->disableForeignKeyConstraints();
        $result = $schema->getDriver()->query('SELECT @@foreign_key_checks;')->fetch();

        Assert::same((int) $result['@@foreign_key_checks'], 0);
    }

    #[Test]
    public function testEnableForeignKeyConstraints(): void
    {
        $schema = $this->schema('schema');

        $schema->getDriver()->getSchemaHandler()->disableForeignKeyConstraints();
        $result = $schema->getDriver()->query('SELECT @@foreign_key_checks;')->fetch();
        Assert::same((int) $result['@@foreign_key_checks'], 0);

        $schema->getDriver()->getSchemaHandler()->enableForeignKeyConstraints();
        $result = $schema->getDriver()->query('SELECT @@foreign_key_checks;')->fetch();

        Assert::same((int) $result['@@foreign_key_checks'], 1);
    }

    #[Test]
    public function testResizeColumnKeepsForeignKey(): void
    {
        $schema = $this->schemaWithStringKey();
        $name = $this->keyOf($schema)->getName();

        $schema->string('external_code', 32);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
        $saved = $this->schema('schema');
        Assert::same($saved->column('external_code')->getSize(), 32);
        Assert::same($this->keyOf($saved)->getName(), $name);
        Assert::same($this->keyOf($saved)->getDeleteRule(), AbstractForeignKey::CASCADE);
    }

    #[Test]
    public function testResizeColumnWhileAddingForeignKey(): void
    {
        $this->externalWithCode();
        $schema = $this->schema('schema');
        $schema->primary('id');
        $schema->string('external_code', 64);
        $schema->save(Handler::DO_ALL);

        $schema->string('external_code', 32);
        $schema->foreignKey(['external_code'])->references('external', ['code']);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
        Assert::true($this->schema('schema')->hasForeignKey(['external_code']));
    }

    #[Test]
    public function testResizeColumnTogetherWithItsForeignKey(): void
    {
        $schema = $this->schemaWithStringKey();

        $schema->string('external_code', 32);
        $schema->foreignKey(['external_code'])->setName('renamed_key')->onDelete(AbstractForeignKey::NO_ACTION);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
        $saved = $this->schema('schema');
        Assert::same($saved->column('external_code')->getSize(), 32);
        Assert::same($this->keyOf($saved)->getName(), 'renamed_key');
        Assert::same($this->keyOf($saved)->getDeleteRule(), AbstractForeignKey::NO_ACTION);
    }

    #[Test]
    public function testFailedResizeKeepsInitialForeignKey(): void
    {
        // Without a strict mode MySQL truncates the value and the resize succeeds.
        $this->database->execute("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
        $schema = $this->schemaWithStringKey();
        $code = \str_repeat('x', 40);
        $this->database->table('external')->insertOne(['code' => $code]);
        $this->database->table('schema')->insertOne(['external_code' => $code]);

        $schema->string('external_code', 32);
        $schema->foreignKey(['external_code'])->onDelete(AbstractForeignKey::NO_ACTION);
        try {
            $schema->save(Handler::DO_ALL);
            Assert::fail('The value does not fit the new size');
        } catch (HandlerException) {
        }

        $saved = $this->schema('schema');
        Assert::same($saved->column('external_code')->getSize(), 64);
        Assert::true($saved->hasForeignKey(['external_code']));
        Assert::same($this->keyOf($saved)->getDeleteRule(), AbstractForeignKey::CASCADE);
        Assert::same($this->database->table('schema')->select('external_code')->fetchAll()[0]['external_code'], $code);
    }

    #[Test]
    public function testDefaultChangeOverOrphanRowKeepsForeignKey(): void
    {
        $schema = $this->schemaWithStringKey();
        $this->insertOrphan($schema);

        $schema->string('external_code', 64)->defaultValue('none');
        $schema->save(Handler::DO_ALL);

        $saved = $this->schema('schema');
        Assert::same($saved->column('external_code')->getDefaultValue(), 'none');
        Assert::true($saved->hasForeignKey(['external_code']));
    }

    #[Test]
    public function testResizeColumnWithoutAlteringForeignKeys(): void
    {
        $schema = $this->schemaWithStringKey();

        $schema->string('external_code', 32);
        $schema->foreignKey(['external_code'])->onDelete(AbstractForeignKey::NO_ACTION);
        $schema->save(Handler::DO_ALL ^ Handler::ALTER_FOREIGN_KEYS);

        $saved = $this->schema('schema');
        Assert::same($saved->column('external_code')->getSize(), 32);
        Assert::same($this->keyOf($saved)->getDeleteRule(), AbstractForeignKey::CASCADE);
    }

    #[Test]
    public function testResizeOverOrphanRowKeepsColumnAndForeignKey(): void
    {
        $schema = $this->schemaWithStringKey();
        $name = $this->keyOf($schema)->getName();
        $this->insertOrphan($schema);

        $schema->string('external_code', 32);
        $this->assertSaveFails($schema);

        $saved = $this->schema('schema');
        Assert::same($saved->column('external_code')->getSize(), 64);
        Assert::same($this->keyOf($saved)->getName(), $name);
    }

    #[Test]
    public function testTypeThatDoesNotFitForeignKeyKeepsColumnAndForeignKey(): void
    {
        $schema = $this->schemaWithStringKey();
        $name = $this->keyOf($schema)->getName();

        $schema->integer('external_code');
        $this->assertSaveFails($schema);

        $saved = $this->schema('schema');
        Assert::same($saved->column('external_code')->getAbstractType(), 'string');
        Assert::same($this->keyOf($saved)->getName(), $name);
        Assert::same($this->keyOf($saved)->getDeleteRule(), AbstractForeignKey::CASCADE);
    }

    #[Test]
    public function testRetypeAllColumnsOfForeignKey(): void
    {
        foreach (['by_string' => 'string', 'by_integer' => 'integer'] as $table => $type) {
            $external = $this->schema($table);
            $external->primary('id');
            $external->column('code')->type($type);
            $external->column('region')->type($type);
            $external->index(['code', 'region'])->unique(true);
            $external->save(Handler::DO_ALL);
        }
        $schema = $this->schema('schema');
        $schema->primary('id');
        $schema->string('code');
        $schema->string('region');
        $schema->foreignKey(['code', 'region'])->references('by_string', ['code', 'region']);
        $schema->save(Handler::DO_ALL);

        $schema->integer('code');
        $schema->integer('region');
        $schema->foreignKey(['code', 'region'])->references('by_integer', ['code', 'region']);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
        $saved = $this->schema('schema');
        Assert::same($saved->column('region')->getAbstractType(), 'integer');
        Assert::same($this->keyOf($saved)->getForeignTable(), 'by_integer');
    }

    private function insertOrphan(AbstractTable $schema): void
    {
        $handler = $schema->getDriver()->getSchemaHandler();
        $handler->disableForeignKeyConstraints();
        $this->database->table('schema')->insertOne(['external_code' => 'missing']);
        $handler->enableForeignKeyConstraints();
    }

    private function assertSaveFails(AbstractTable $schema): void
    {
        try {
            $schema->save(Handler::DO_ALL);
        } catch (HandlerException) {
            return;
        }

        Assert::fail('The change must be rejected');
    }
}
