<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Common\Schema;

use Cycle\Database\Driver\Handler;
use Cycle\Database\Exception\HandlerException;
use Cycle\Database\Schema\AbstractColumn;
use Cycle\Database\Schema\AbstractForeignKey;
use Cycle\Database\Schema\AbstractTable;
use Cycle\Testing\Database\Assert\SchemaAssert;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Test;

abstract class ForeignKeysTest extends DatabaseTestCase
{
    public function sampleSchema(string $table): AbstractTable
    {
        $schema = $this->schema($table);

        if (!$schema->exists()) {
            $schema->primary('id');

            $schema->integer('secondary_id');
            $schema->index(['secondary_id'])->unique(true); //Index is required

            $schema->integer('secondary_id_2');
            $schema->integer('secondary_id_3');
            $schema->index(['secondary_id_2', 'secondary_id_3'])->unique(true); //Index is required

            $schema->string('first_name')->nullable(false);
            $schema->string('last_name')->nullable(false);
            $schema->string('email', 64)->nullable(false);
            $schema->enum('status', ['active', 'disabled'])->defaultValue('active');
            $schema->double('balance')->defaultValue(0);
            $schema->boolean('flagged')->defaultValue(true);

            $schema->text('bio');

            //Some dates
            $schema->timestamp('timestamp')->defaultValue(AbstractColumn::DATETIME_NOW);
            $schema->datetime('datetime')->defaultValue('2017-01-01 00:00:00');
            $schema->date('datetime')->nullable(true);
            $schema->time('datetime')->defaultValue('00:00');

            $schema->save(Handler::DO_ALL);
        }

        return $schema;
    }

    #[Test]
    public function testCreateWithReferenceToExistedTable(): void
    {
        $schema = $this->schema('schema');
        Assert::false($schema->exists());
        Assert::true($this->sampleSchema('external')->exists());

        $schema->primary('id');
        $schema->integer('external_id');
        $schema->foreignKey(['external_id'])->references('external', ['id']);

        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
        Assert::true($this->schema('schema')->hasForeignKey(['external_id']));
    }

    #[Test]
    public function testCreateWithReferenceToExistedTableWithName(): void
    {
        $schema = $this->schema('schema');
        Assert::false($schema->exists());
        Assert::true($this->sampleSchema('external')->exists());

        $schema->primary('id');
        $schema->integer('external_id');
        $schema->foreignKey(['external_id'])->references('external', ['id']);

        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
        Assert::true($this->schema('schema')->hasForeignKey(['external_id']));
    }

    #[Test]
    public function testCreateWithReferenceToExistedTableCascade(): void
    {
        $schema = $this->schema('schema');
        Assert::false($schema->exists());
        Assert::true($this->sampleSchema('external')->exists());

        $schema->primary('id');
        $schema->integer('external_id');

        $schema->foreignKey(['external_id'])->references('external', ['id'])
            ->onDelete(AbstractForeignKey::CASCADE)
            ->onUpdate(AbstractForeignKey::CASCADE);

        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
        Assert::true($this->schema('schema')->hasForeignKey(['external_id']));
    }

    #[Test]
    public function testCreateWithReferenceToExistedTableNoAction(): void
    {
        $schema = $this->schema('schema');
        Assert::false($schema->exists());
        Assert::true($this->sampleSchema('external')->exists());

        $schema->primary('id');
        $schema->integer('external_id');

        $schema->foreignKey(['external_id'])->references('external', ['id'])
            ->onDelete(AbstractForeignKey::NO_ACTION)
            ->onUpdate(AbstractForeignKey::NO_ACTION);

        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
        Assert::true($this->schema('schema')->hasForeignKey(['external_id']));
    }

    #[Test]
    public function testDropExistedReference(): void
    {
        $schema = $this->schema('schema');
        Assert::false($schema->exists());
        Assert::true($this->sampleSchema('external')->exists());

        $schema->primary('id');
        $schema->integer('external_id');

        $schema->foreignKey(['external_id'])->references('external', ['id'])
            ->onDelete(AbstractForeignKey::NO_ACTION)
            ->onUpdate(AbstractForeignKey::NO_ACTION);

        $schema->save(Handler::DO_ALL);
        Assert::true($this->schema('schema')->hasForeignKey(['external_id']));

        $schema->dropForeignKey(['external_id']);
        $schema->save(Handler::DO_ALL);

        Assert::false($this->schema('schema')->hasForeignKey(['external_id']));
    }

    #[Test]
    public function testChangeReferenceForeignKey(): void
    {
        $schema = $this->schema('schema');
        Assert::false($schema->exists());
        Assert::true($this->sampleSchema('external')->exists());

        $schema->primary('id');
        $schema->integer('external_id');

        $schema->foreignKey(['external_id'])->references('external', ['id'])
            ->onDelete(AbstractForeignKey::NO_ACTION)
            ->onUpdate(AbstractForeignKey::NO_ACTION);

        $schema->save(Handler::DO_ALL);
        Assert::true($this->schema('schema')->hasForeignKey(['external_id']));

        $schema->foreignKey(['external_id'])->references('external', ['secondary_id']);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
    }

    #[Test]
    public function testChangeReferenceForeignTable(): void
    {
        $schema = $this->schema('schema');
        Assert::false($schema->exists());
        Assert::true($this->sampleSchema('external')->exists());

        $schema->primary('id');
        $schema->integer('external_id');

        $schema->foreignKey(['external_id'])->references('external', ['id'])
            ->onDelete(AbstractForeignKey::NO_ACTION)
            ->onUpdate(AbstractForeignKey::NO_ACTION);

        $schema->save(Handler::DO_ALL);
        Assert::true($this->schema('schema')->hasForeignKey(['external_id']));

        Assert::true($this->sampleSchema('external2')->exists());

        $schema->foreignKey(['external_id'])->references('external2', ['secondary_id']);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
    }

    #[Test]
    public function testChangeUpdateRuleToCascade(): void
    {
        $schema = $this->schema('schema');
        Assert::false($schema->exists());
        Assert::true($this->sampleSchema('external')->exists());

        $schema->primary('id');
        $schema->integer('external_id');

        $schema->foreignKey(['external_id'])->references('external', ['id'])
            ->onDelete(AbstractForeignKey::NO_ACTION)
            ->onUpdate(AbstractForeignKey::NO_ACTION);

        $schema->save(Handler::DO_ALL);
        Assert::true($this->schema('schema')->hasForeignKey(['external_id']));

        $schema->foreignKey(['external_id'])->onUpdate(AbstractForeignKey::CASCADE);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
    }

    #[Test]
    public function testChangeUpdateRuleToNoAction(): void
    {
        $schema = $this->schema('schema');
        Assert::false($schema->exists());
        Assert::true($this->sampleSchema('external')->exists());

        $schema->primary('id');
        $schema->integer('external_id');

        $schema->foreignKey(['external_id'])->references('external', ['id'])
            ->onDelete(AbstractForeignKey::CASCADE)
            ->onUpdate(AbstractForeignKey::CASCADE);

        $schema->save(Handler::DO_ALL);
        Assert::true($this->schema('schema')->hasForeignKey(['external_id']));

        $schema->foreignKey(['external_id'])->onUpdate(AbstractForeignKey::NO_ACTION);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
    }

    #[Test]
    public function testChangeDeleteRuleToCascade(): void
    {
        $schema = $this->schema('schema');
        Assert::false($schema->exists());
        Assert::true($this->sampleSchema('external')->exists());

        $schema->primary('id');
        $schema->integer('external_id');

        $schema->foreignKey(['external_id'])->references('external', ['id'])
            ->onDelete(AbstractForeignKey::NO_ACTION)
            ->onUpdate(AbstractForeignKey::NO_ACTION);

        $schema->save(Handler::DO_ALL);
        Assert::true($this->schema('schema')->hasForeignKey(['external_id']));

        $schema->foreignKey(['external_id'])->onDelete(AbstractForeignKey::CASCADE);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
    }

    #[Test]
    public function testChangeDeleteRuleToNoAction(): void
    {
        $schema = $this->schema('schema');
        Assert::false($schema->exists());
        Assert::true($this->sampleSchema('external')->exists());

        $schema->primary('id');
        $schema->integer('external_id');

        $schema->foreignKey(['external_id'])->references('external', ['id'])
            ->onDelete(AbstractForeignKey::CASCADE)
            ->onUpdate(AbstractForeignKey::CASCADE);

        $schema->save(Handler::DO_ALL);
        Assert::true($this->schema('schema')->hasForeignKey(['external_id']));

        $schema->foreignKey(['external_id'])->onDelete(AbstractForeignKey::NO_ACTION);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
    }

    #[Test]
    public function testCompositeKeys(): void
    {
        $schema = $this->schema('schema');
        Assert::false($schema->exists());
        Assert::true($this->sampleSchema('external')->exists());

        $schema->primary('id');
        $schema->integer('external_id');
        $schema->integer('external_id_2');

        $schema
            ->foreignKey(['external_id', 'external_id_2'])
            ->references('external', ['secondary_id_2', 'secondary_id_3'])
            ->onDelete(AbstractForeignKey::CASCADE)
            ->onUpdate(AbstractForeignKey::CASCADE);

        $schema->save(Handler::DO_ALL);

        Assert::true($this->schema('schema')->hasForeignKey(['external_id', 'external_id_2']));

        $schema->foreignKey(['external_id', 'external_id_2'])->onDelete(AbstractForeignKey::NO_ACTION);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
    }

    #[Test]
    public function testCreateWithIndex(): void
    {
        $schema = $this->schema('schema');
        Assert::false($schema->exists());
        Assert::true($this->sampleSchema('external')->exists());

        $schema->primary('id');
        $schema->integer('external_id');
        $schema->foreignKey(['external_id'])->references('external', ['id']);

        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
        Assert::true($this->schema('schema')->hasForeignKey(['external_id']));
        Assert::true($this->schema('schema')->hasIndex(['external_id']));
    }

    #[Test]
    public function testAlterColumnKeepsForeignKey(): void
    {
        $schema = $this->schemaWithStringKey();
        $name = $this->keyOf($schema)->getName();

        $schema->string('external_code', 64)->nullable(false);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
        $saved = $this->schema('schema');
        Assert::false($saved->column('external_code')->isNullable());
        Assert::same($this->keyOf($saved)->getName(), $name);
        Assert::same($this->keyOf($saved)->getDeleteRule(), AbstractForeignKey::CASCADE);
    }

    #[Test]
    public function testAlterColumnWhileAddingForeignKey(): void
    {
        $this->externalWithCode();
        $schema = $this->schema('schema');
        $schema->primary('id');
        $schema->string('external_code', 64)->nullable(true);
        $schema->save(Handler::DO_ALL);

        $schema->string('external_code', 64)->nullable(false);
        $schema->foreignKey(['external_code'], false)->references('external', ['code']);
        $schema->save(Handler::DO_ALL);

        Assert::true($this->schema('schema')->hasForeignKey(['external_code']));
    }

    #[Test]
    public function testAlterColumnTogetherWithItsForeignKey(): void
    {
        $schema = $this->schemaWithStringKey();

        $schema->string('external_code', 64)->nullable(false);
        $schema->foreignKey(['external_code'])->setName('renamed_key')->onDelete(AbstractForeignKey::NO_ACTION);
        $schema->save(Handler::DO_ALL);

        SchemaAssert::sameAsInDb($schema);
        $saved = $this->schema('schema');
        Assert::false($saved->column('external_code')->isNullable());
        Assert::same($this->keyOf($saved)->getName(), 'renamed_key');
        Assert::same($this->keyOf($saved)->getDeleteRule(), AbstractForeignKey::NO_ACTION);
    }

    #[Test]
    public function testAlterColumnWithoutAlteringForeignKeys(): void
    {
        $schema = $this->schemaWithStringKey();

        $schema->string('external_code', 64)->nullable(false);
        $schema->foreignKey(['external_code'])->onDelete(AbstractForeignKey::NO_ACTION);
        $schema->save(Handler::DO_ALL ^ Handler::ALTER_FOREIGN_KEYS);

        $saved = $this->schema('schema');
        Assert::false($saved->column('external_code')->isNullable());
        Assert::same($this->keyOf($saved)->getDeleteRule(), AbstractForeignKey::CASCADE);
    }

    #[Test]
    public function testFailedAlterColumnKeepsInitialForeignKey(): void
    {
        $schema = $this->schemaWithStringKey();
        $this->database->table('schema')->insertOne(['external_code' => null]);

        $schema->string('external_code', 64)->nullable(false);
        $schema->foreignKey(['external_code'])->onDelete(AbstractForeignKey::NO_ACTION);
        try {
            $schema->save(Handler::DO_ALL);
            Assert::fail('A NULL value does not fit a NOT NULL column');
        } catch (HandlerException) {
        }

        $saved = $this->schema('schema');
        Assert::true($saved->column('external_code')->isNullable());
        Assert::true($saved->hasForeignKey(['external_code']));
        Assert::same($this->keyOf($saved)->getDeleteRule(), AbstractForeignKey::CASCADE);
    }

    protected function externalWithCode(): void
    {
        $external = $this->schema('external');
        $external->primary('id');
        $external->string('code', 64);
        $external->index(['code'])->unique(true);
        $external->save(Handler::DO_ALL);
    }

    /**
     * Table "schema" with a nullable `external_code` that refers to `external.code` on delete cascade.
     */
    protected function schemaWithStringKey(): AbstractTable
    {
        $this->externalWithCode();

        $schema = $this->schema('schema');
        $schema->primary('id');
        $schema->string('external_code', 64)->nullable(true);
        $schema->foreignKey(['external_code'])
            ->references('external', ['code'])
            ->onDelete(AbstractForeignKey::CASCADE);
        $schema->save(Handler::DO_ALL);

        return $schema;
    }

    protected function keyOf(AbstractTable $schema): AbstractForeignKey
    {
        return \array_values($schema->getForeignKeys())[0];
    }
}
