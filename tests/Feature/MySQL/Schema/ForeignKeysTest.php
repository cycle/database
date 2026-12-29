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
    public function testAlterColumnKeepsForeignKey(): void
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
    public function testAlterColumnWhileAddingForeignKey(): void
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
    public function testAlterColumnTogetherWithItsForeignKey(): void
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
    public function testFailedAlterColumnKeepsForeignKey(): void
    {
        $schema = $this->schemaWithStringKey();
        $code = \str_repeat('x', 40);
        $this->database->table('external')->insertOne(['code' => $code]);
        $this->database->table('schema')->insertOne(['external_code' => $code]);

        $schema->string('external_code', 32);
        try {
            $schema->save(Handler::DO_ALL);
            Assert::fail('The value does not fit the new size');
        } catch (HandlerException) {
        }

        $saved = $this->schema('schema');
        Assert::same($saved->column('external_code')->getSize(), 64);
        Assert::true($saved->hasForeignKey(['external_code']));
    }

    private function externalWithCode(): void
    {
        $external = $this->schema('external');
        $external->primary('id');
        $external->string('code', 64);
        $external->index(['code'])->unique(true);
        $external->save(Handler::DO_ALL);
    }

    private function schemaWithStringKey(): AbstractTable
    {
        $this->externalWithCode();

        $schema = $this->schema('schema');
        $schema->primary('id');
        $schema->string('external_code', 64);
        $schema->foreignKey(['external_code'])
            ->references('external', ['code'])
            ->onDelete(AbstractForeignKey::CASCADE);
        $schema->save(Handler::DO_ALL);

        return $schema;
    }

    private function keyOf(AbstractTable $schema): AbstractForeignKey
    {
        return \array_values($schema->getForeignKeys())[0];
    }
}
