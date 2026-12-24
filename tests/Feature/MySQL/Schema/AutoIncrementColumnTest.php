<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\MySQL\Schema;

use Cycle\Database\Driver\HandlerInterface;
use Cycle\Database\Exception\DBALException;
use Cycle\Database\Exception\SchemaException;
use Cycle\Database\Schema\Reflector;
use Cycle\Testing\Database\Assert\SchemaAssert;
use Cycle\Testing\Database\Attribute\ExceptDriver;
use Cycle\Testing\Database\DatabaseTestCase;
use Cycle\Testing\Database\Driver;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

final class AutoIncrementColumnTest extends DatabaseTestCase
{
    public static function primaryTypesProvider(): iterable
    {
        yield 'primary' => ['primary', 'primary'];
        yield 'smallPrimary' => ['smallPrimary', 'smallPrimary'];
        yield 'bigPrimary' => ['bigPrimary', 'bigPrimary'];
    }

    public static function addedIndexProvider(): iterable
    {
        yield 'unique index' => [true];
        yield 'index' => [false];
    }

    public static function notLeadingKeyProvider(): iterable
    {
        yield 'index' => [['id'], ['title', 'number']];
        yield 'primary key' => [['id', 'number'], null];
    }

    #[Test]
    public function testAutoIncrementColumnIsNotAddedToPrimaryKey(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->integer('number', autoIncrement: true);
        $schema->bigInteger('big_number', autoIncrement: true);
        $schema->setPrimaryKeys(['id']);

        Assert::same($schema->getPrimaryKeys(), ['id']);
        Assert::same($schema->column('number')->getAbstractType(), 'integer');
        Assert::same($schema->column('big_number')->getAbstractType(), 'bigInteger');
    }

    #[Test]
    public function testCreateTableWithAutoIncrementColumnOutsidePrimaryKey(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->string('title')->nullable(true);
        $schema->setPrimaryKeys(['id']);
        $schema->index(['number'])->unique();
        $schema->save();

        SchemaAssert::sameAsInDb($schema);

        $saved = $this->schema('auto_increment');
        Assert::same($saved->getPrimaryKeys(), ['id']);
        Assert::same($saved->column('number')->getAbstractType(), 'integer');
        Assert::true($saved->hasIndex(['number']));

        $table = $this->database->table('auto_increment');
        $table->insertOne(['id' => 'a', 'title' => 'first']);
        $table->insertOne(['id' => 'b', 'title' => 'second']);
        Assert::same($table->select('id', 'number')->orderBy('id')->fetchAll(), [['id' => 'a', 'number' => 1], ['id' => 'b', 'number' => 2]]);
    }

    #[Test]
    public function testCreateTableWithNonUniqueIndexOnAutoIncrementColumn(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->bigInteger('number', autoIncrement: true)->nullable(false);
        $schema->setPrimaryKeys(['id']);
        $schema->index(['number']);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);
        Assert::same($this->schema('auto_increment')->getPrimaryKeys(), ['id']);
    }

    #[Test]
    public function testCreateTableWithAutoIncrementColumnNotFirstInPrimaryKey(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->setPrimaryKeys(['id', 'number']);
        $schema->index(['number'])->unique();
        $schema->save();

        SchemaAssert::sameAsInDb($schema);
        Assert::same($this->schema('auto_increment')->getPrimaryKeys(), ['id', 'number']);
    }

    #[Test]
    public function testAutoIncrementColumnWithoutKeyThrowsException(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->setPrimaryKeys(['id']);

        Expect::exception(SchemaException::class)->withMessageContaining('`number`');

        $schema->save();
    }

    #[Test]
    #[DataProvider('addedIndexProvider')]
    public function testAddAutoIncrementColumnToExistingTable(bool $unique): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->string('title')->nullable(true);
        $schema->setPrimaryKeys(['id']);
        $schema->index(['title']);
        $schema->save();

        $table = $this->database->table('auto_increment');
        $table->insertOne(['id' => 'a', 'title' => 'first']);
        $table->insertOne(['id' => 'b', 'title' => 'second']);

        $schema = $this->schema('auto_increment');
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->index(['number'])->unique($unique);
        $schema->string('note')->nullable(true);
        $schema->index(['note']);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);

        $saved = $this->schema('auto_increment');
        Assert::same($saved->getPrimaryKeys(), ['id']);
        Assert::true($saved->hasIndex(['number']));
        Assert::true($saved->hasIndex(['note']));

        $table->insertOne(['id' => 'c', 'title' => 'third']);
        Assert::same(
            $table->select('id', 'number')->orderBy('id')->fetchAll(),
            [['id' => 'a', 'number' => 1], ['id' => 'b', 'number' => 2], ['id' => 'c', 'number' => 3]],
        );
    }

    #[Test]
    public function testAddAutoIncrementColumnWithoutKeyThrowsException(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->string('old')->nullable(true);
        $schema->setPrimaryKeys(['id']);
        $schema->index(['old']);
        $schema->save();

        $schema = $this->schema('auto_increment');
        $schema->dropIndex(['old']);
        $schema->dropColumn('old');
        $schema->string('note')->nullable(true);
        $schema->integer('number', autoIncrement: true)->nullable(false);

        try {
            $schema->save();
            Assert::fail('SchemaException expected');
        } catch (SchemaException $e) {
            Assert::string($e->getMessage())->contains('`number`');
        }

        $saved = $this->schema('auto_increment');
        Assert::false($saved->hasColumn('number'));
        Assert::false($saved->hasColumn('note'));
        Assert::true($saved->hasColumn('old'));
        Assert::true($saved->hasIndex(['old']));
    }

    #[Test]
    public function testAddAutoIncrementColumnWithIndexOverRenamedColumn(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->string('title')->nullable(true);
        $schema->setPrimaryKeys(['id']);
        $schema->save();

        $schema = $this->schema('auto_increment');
        $schema->renameColumn('title', 'label');
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->index(['number', 'label']);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);

        $saved = $this->schema('auto_increment');
        Assert::true($saved->hasColumn('label'));
        Assert::false($saved->hasColumn('title'));
        Assert::true($saved->hasIndex(['number', 'label']));
    }

    #[Test]
    // The MariaDB image has no BLACKHOLE storage engine.
    #[ExceptDriver(Driver::MariaDB)]
    public function testBlackholeTableAcceptsAutoIncrementColumnNotFirstInPrimaryKey(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->setEngine('BLACKHOLE');
        $schema->string('grp', 10)->nullable(false);
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->setPrimaryKeys(['grp', 'number']);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);
        Assert::same($this->schema('auto_increment')->getPrimaryKeys(), ['grp', 'number']);
    }

    #[Test]
    public function testAddPrimaryAutoIncrementColumnReportsPrimaryKeyChange(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->setPrimaryKeys(['id']);
        $schema->save();

        $schema = $this->schema('auto_increment');
        $schema->bigPrimary('number');

        Expect::exception(DBALException::class)->withMessageContaining('Unable to change primary keys');

        $schema->save();
    }

    #[Test]
    public function testMyIsamTableAcceptsAutoIncrementColumnNotFirstInPrimaryKey(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->setEngine('MyISAM');
        $schema->string('grp', 10)->nullable(false);
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->setPrimaryKeys(['grp', 'number']);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);
        Assert::same($this->schema('auto_increment')->getPrimaryKeys(), ['grp', 'number']);

        $table = $this->database->table('auto_increment');
        $table->insertMultiple(['grp'], [['a'], ['a'], ['b']]);
        Assert::same(
            $table->select('grp', 'number')->orderBy('grp')->orderBy('number')->fetchAll(),
            [['grp' => 'a', 'number' => 1], ['grp' => 'a', 'number' => 2], ['grp' => 'b', 'number' => 1]],
        );
    }

    #[Test]
    public function testAddAutoIncrementColumnNotFirstInIndexToMyIsamTable(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->setEngine('MyISAM');
        $schema->string('id', 36)->nullable(false);
        $schema->string('grp', 10)->nullable(false);
        $schema->setPrimaryKeys(['id']);
        $schema->save();

        $schema = $this->schema('auto_increment');
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->index(['grp', 'number']);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);
        Assert::true($this->schema('auto_increment')->hasIndex(['grp', 'number']));
    }

    #[Test]
    public function testAddAutoIncrementColumnWithCompositeIndexOverAnotherNewColumn(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->setPrimaryKeys(['id']);
        $schema->save();

        $schema = $this->schema('auto_increment');
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->integer('tenant')->nullable(false)->defaultValue(0);
        $schema->index(['number', 'tenant']);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);
        Assert::true($this->schema('auto_increment')->hasIndex(['number', 'tenant']));
    }

    /**
     * @param list<non-empty-string> $primaryKeys
     * @param list<non-empty-string>|null $index
     */
    #[Test]
    #[DataProvider('notLeadingKeyProvider')]
    public function testCreateTableWithAutoIncrementColumnNotLeadingAnyKeyThrowsException(
        array $primaryKeys,
        ?array $index,
    ): void {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->string('title')->nullable(false);
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->setPrimaryKeys($primaryKeys);
        $index === null or $schema->index($index);

        Expect::exception(SchemaException::class)->withMessageContaining('`number`');

        $schema->save();
    }

    #[Test]
    public function testAddAutoIncrementColumnNotLeadingIndexThrowsException(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->string('title')->nullable(false);
        $schema->setPrimaryKeys(['id']);
        $schema->save();

        $schema = $this->schema('auto_increment');
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->index(['title', 'number']);

        try {
            $schema->save();
            Assert::fail('SchemaException expected');
        } catch (SchemaException $e) {
            Assert::string($e->getMessage())->contains('`number`');
        }

        Assert::false($this->schema('auto_increment')->hasColumn('number'));
    }

    #[Test]
    public function testExistingTableIsReflectedWithItsPrimaryKey(): void
    {
        $this->database->execute(
            'CREATE TABLE `auto_increment` (
                `id` varchar(36) NOT NULL,
                `number` int NOT NULL AUTO_INCREMENT,
                PRIMARY KEY (`id`),
                UNIQUE KEY `auto_increment_number` (`number`)
            )',
        );

        $schema = $this->schema('auto_increment');
        Assert::same($schema->getPrimaryKeys(), ['id']);
        Assert::same($schema->column('number')->getAbstractType(), 'integer');

        $schema->string('id', 36)->nullable(false);
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->index(['number'])->unique()->setName('auto_increment_number');
        $schema->setPrimaryKeys(['id']);

        Assert::false($schema->getComparator()->hasChanges());
    }

    #[Test]
    public function testPrimaryKeyListedExplicitlyIsReflectedWithoutChanges(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->setPrimaryKeys(['number', 'id']);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);
        Assert::same($this->schema('auto_increment')->getPrimaryKeys(), ['number', 'id']);

        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->setPrimaryKeys(['number', 'id']);

        Assert::false($schema->getComparator()->hasChanges());
    }

    #[Test]
    #[DataProvider('primaryTypesProvider')]
    public function testPrimaryTypesStayInPrimaryKey(string $type, string $abstractType): void
    {
        $schema = $this->schema('auto_increment');
        $schema->$type('id');
        $schema->string('title');
        $schema->save();

        SchemaAssert::sameAsInDb($schema);

        $saved = $this->schema('auto_increment');
        Assert::same($saved->getPrimaryKeys(), ['id']);
        Assert::same($saved->column('id')->getAbstractType(), $abstractType);
    }

    #[Test]
    public function testReflectorAddsAutoIncrementColumnToExistingTable(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->string('title')->nullable(true);
        $schema->setPrimaryKeys(['id']);
        $schema->index(['title']);
        $schema->save();

        $schema = $this->schema('auto_increment');
        $schema->dropIndex(['title']);
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->index(['number'])->unique();
        $schema->string('note')->nullable(true);
        $schema->index(['note']);

        $reflector = new Reflector();
        $reflector->addTable($schema);
        $reflector->run();

        SchemaAssert::sameAsInDb($schema);
        $saved = $this->schema('auto_increment');
        Assert::false($saved->hasIndex(['title']));
        Assert::true($saved->hasIndex(['number']));
        Assert::true($saved->hasIndex(['note']));
    }

    #[Test]
    public function testReflectorFailsBeforeDroppingWhenAutoIncrementColumnHasNoKey(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->string('title')->nullable(true);
        $schema->setPrimaryKeys(['id']);
        $schema->index(['title']);
        $schema->save();

        $schema = $this->schema('auto_increment');
        $schema->dropIndex(['title']);
        $schema->integer('number', autoIncrement: true)->nullable(false);

        $reflector = new Reflector();
        $reflector->addTable($schema);

        try {
            $reflector->run();
            Assert::fail('SchemaException expected');
        } catch (SchemaException $e) {
            Assert::string($e->getMessage())->contains('`number`');
        }

        $saved = $this->schema('auto_increment');
        Assert::true($saved->hasIndex(['title']));
        Assert::false($saved->hasColumn('number'));
    }

    #[Test]
    public function testAutoIncrementKeyIsCreatedWithColumnWhenIndexesAreSavedSeparately(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->setPrimaryKeys(['id']);
        $schema->save();

        $schema = $this->schema('auto_increment');
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->index(['number']);
        $schema->string('note')->nullable(true);
        $schema->index(['note']);

        $schema->save(HandlerInterface::CREATE_COLUMNS, false);
        $saved = $this->schema('auto_increment');
        Assert::true($saved->hasColumn('number'));
        Assert::true($saved->hasIndex(['number']));
        Assert::false($saved->hasIndex(['note']));

        $schema->save(HandlerInterface::CREATE_INDEXES);
        SchemaAssert::sameAsInDb($schema);
        Assert::count($this->schema('auto_increment')->getIndexes(), 2);
    }

    #[Test]
    public function testAddAutoIncrementColumnWithDescendingKeyWhileRenamingTable(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->string('id', 36)->nullable(false);
        $schema->setPrimaryKeys(['id']);
        $schema->save();

        $schema = $this->schema('auto_increment');
        $schema->setName('auto_increment_renamed');
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->index(['number'])->unique()->sort(['number' => 'DESC']);
        $schema->save();

        Assert::false($this->database->hasTable('auto_increment'));

        // Columns of a renamed schema keep the initial table name, so it is not compared with SchemaAssert.
        $saved = $this->schema('auto_increment_renamed');
        Assert::same($saved->column('number')->getAbstractType(), 'integer');
        $indexes = \array_values($saved->getIndexes());
        Assert::count($indexes, 1);
        Assert::same($indexes[0]->getColumnsWithSort(), ['number DESC']);
        Assert::true($indexes[0]->isUnique());
    }

    #[Test]
    public function testMemoryTableRequiresAutoIncrementColumnToLeadKey(): void
    {
        $schema = $this->schema('auto_increment');
        $schema->setEngine('MEMORY');
        $schema->string('grp', 10)->nullable(false);
        $schema->integer('number', autoIncrement: true)->nullable(false);
        $schema->setPrimaryKeys(['grp', 'number']);

        Expect::exception(SchemaException::class)->withMessageContaining('must be the first column');

        $schema->save();
    }
}
