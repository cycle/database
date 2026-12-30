<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\SQLServer\Schema;

use Cycle\Database\Driver\Handler;
use Cycle\Database\Exception\HandlerException;
use Cycle\Database\Tests\Feature\Common\Schema\ForeignKeysTest as CommonClass;
use Cycle\Testing\Database\Assert\SchemaAssert;
use Testo\Assert;
use Testo\Test;

final class ForeignKeysTest extends CommonClass
{
    #[Test]
    public function testCreateWithoutIndex(): void
    {
        $schema = $this->schema('schema');
        Assert::false($schema->exists());
        Assert::true($this->sampleSchema('external')->exists());

        $schema->primary('id');
        $schema->integer('external_id');
        $schema->foreignKey(['external_id'], false)->references('external', ['id']);

        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
        Assert::true($this->schema('schema')->hasForeignKey(['external_id']));
        Assert::false($this->schema('schema')->hasIndex(['external_id']));
    }

    #[Test]
    public function testDisableForeignKeyConstraints(): void
    {
        $schema = $this->schema('schema');
        $this->sampleSchema('external');

        $schema->primary('id');
        $schema->integer('external_id');
        $schema->foreignKey(['external_id'])->references('external', ['id']);
        $schema->save(Handler::DO_ALL);

        $result = $schema->getDriver()->query('select * from sys.foreign_keys')->fetch();
        Assert::same((int) $result['is_disabled'], 0);

        $schema->getDriver()->getSchemaHandler()->disableForeignKeyConstraints();
        $result = $schema->getDriver()->query('select * from sys.foreign_keys')->fetch();
        Assert::same((int) $result['is_disabled'], 1);
    }

    #[Test]
    public function testEnableForeignKeyConstraints(): void
    {
        $schema = $this->schema('schema');
        $this->sampleSchema('external');

        $schema->primary('id');
        $schema->integer('external_id');
        $schema->foreignKey(['external_id'])->references('external', ['id']);
        $schema->save(Handler::DO_ALL);

        $schema->getDriver()->getSchemaHandler()->disableForeignKeyConstraints();
        $result = $schema->getDriver()->query('select * from sys.foreign_keys')->fetch();
        Assert::same((int) $result['is_disabled'], 1);
        $schema->save(Handler::DO_ALL);

        $schema->getDriver()->getSchemaHandler()->enableForeignKeyConstraints();
        $result = $schema->getDriver()->query('select * from sys.foreign_keys')->fetch();
        Assert::same((int) $result['is_disabled'], 0);
    }

    #[Test]
    public function testDefaultChangeOverUncheckedRowKeepsForeignKey(): void
    {
        $schema = $this->schemaWithStringKey();
        $schema->getDriver()->getSchemaHandler()->disableForeignKeyConstraints();
        $this->database->table('schema')->insertOne(['external_code' => 'missing']);

        $schema->string('external_code', 64)->defaultValue('none');
        $schema->save(Handler::DO_ALL);

        $saved = $this->schema('schema');
        Assert::same($saved->column('external_code')->getDefaultValue(), 'none');
        Assert::true($saved->hasForeignKey(['external_code']));
    }

    #[Test]
    public function testFailedResizeKeepsColumnAndForeignKey(): void
    {
        $schema = $this->schemaWithStringKey();

        // SQL Server requires the same length on both sides of a foreign key.
        $schema->string('external_code', 32);
        try {
            $schema->save(Handler::DO_ALL);
            Assert::fail('The column is shorter than the referenced one');
        } catch (HandlerException) {
        }

        $saved = $this->schema('schema');
        Assert::same($saved->column('external_code')->getSize(), 64);
        Assert::true($saved->hasForeignKey(['external_code']));
    }
}
