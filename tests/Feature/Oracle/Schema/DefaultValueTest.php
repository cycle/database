<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Schema;

use Cycle\Database\Injection\Fragment;
use Cycle\Database\Schema\AbstractColumn;
use Cycle\Testing\Database\Assert\SchemaAssert;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Test;

/**
 * DATA_DEFAULT holds the default expression as written; these defaults must read back as values.
 */
#[Test]
final class DefaultValueTest extends DatabaseTestCase
{
    public function readsTypedDefaults(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->string('name')->defaultValue("it's");
        $schema->integer('count')->defaultValue(5);
        $schema->decimal('price', 8, 2)->defaultValue(1.5);
        $schema->boolean('flag')->defaultValue(true);
        $schema->date('day')->defaultValue('2024-02-03');
        $schema->datetime('moment')->defaultValue('2024-02-03 04:05:06');
        $schema->timestamp('created')->defaultValue(AbstractColumn::DATETIME_NOW);
        $schema->save();

        SchemaAssert::sameAsInDb($schema);

        $table = $this->schema('table');
        Assert::same($table->column('name')->getDefaultValue(), "it's");
        Assert::same($table->column('count')->getDefaultValue(), 5);
        Assert::same($table->column('price')->getDefaultValue(), 1.5);
        Assert::same($table->column('flag')->getDefaultValue(), true);
        Assert::same($table->column('day')->getDefaultValue(), '2024-02-03');
        Assert::instanceOf($table->column('created')->getDefaultValue(), Fragment::class);
        Assert::same((string) $table->column('created')->getDefaultValue(), AbstractColumn::DATETIME_NOW);
    }

    public function insertUsesTheDefaults(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->string('name')->defaultValue('anonymous');
        $schema->boolean('flag')->defaultValue(true);
        $schema->string('note')->nullable();
        $schema->save();

        $this->database->table('table')->insertOne(['note' => 'x']);

        Assert::same(
            $this->database->select('name', 'flag')->from('table')->fetchAll(),
            [['name' => 'anonymous', 'flag' => '1']],
        );
    }

    public function droppingTheDefaultLeavesNone(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->integer('count')->defaultValue(5);
        $schema->save();

        $schema = $this->schema('table');
        $schema->column('count')->defaultValue(null);
        $schema->save();

        Assert::false($this->schema('table')->column('count')->hasDefaultValue());
    }
}
