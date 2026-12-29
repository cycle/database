<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Firebird\Schema;

use Cycle\Database\Tests\Feature\Common\Schema\ForeignKeysTest as CommonClass;
use Testo\Assert;
use Testo\Test;

final class ForeignKeysTest extends CommonClass
{
    #[Test]
    public function generatedNameFitsSixtyThreeCharacters(): void
    {
        $parent = $this->schema('pivot_parent');
        $parent->bigInteger('field_1');
        $parent->bigInteger('field_2');
        $parent->setPrimaryKeys(['field_1', 'field_2']);
        $parent->save();

        // `pivot_entity_foreign_parent_field_1_parent_field_2_` and a 13 character uniqid make 64.
        $schema = $this->schema('pivot_entity');
        $schema->primary('id');
        $schema->bigInteger('parent_field_1');
        $schema->bigInteger('parent_field_2');
        $schema->foreignKey(['parent_field_1', 'parent_field_2'])->references('pivot_parent', ['field_1', 'field_2']);
        $schema->save();

        $foreignKeys = $this->schema('pivot_entity')->getForeignKeys();
        Assert::count($foreignKeys, 1);
        Assert::int(\strlen(\array_values($foreignKeys)[0]->getName()))->lessThan(64);
    }
}
