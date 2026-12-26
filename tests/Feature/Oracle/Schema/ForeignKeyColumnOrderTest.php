<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Schema;

use Cycle\Database\Schema\AbstractTable;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;

/**
 * Oracle stores the columns of a foreign key in the order of the referenced key, so a key declared
 * over the parent columns in another order reads back with its column pairs reordered.
 */
#[Test]
final class ForeignKeyColumnOrderTest extends DatabaseTestCase
{
    public function keepsAForeignKeyInAnotherOrderThanTheReferencedKeySynced(): void
    {
        $this->createParent();
        $child = $this->declareChild();
        $child->save();

        $child = $this->declareChild();

        Assert::false($child->getComparator()->hasChanges());
    }

    public function resavesAForeignKeyInAnotherOrderThanTheReferencedKey(): void
    {
        $this->createParent();
        $this->declareChild()->save();

        $child = $this->declareChild();
        $child->save();

        Assert::count($this->schema('child')->getForeignKeys(), 1);
        $foreignKey = $this->schema('child')->foreignKey(['a', 'b']);
        Assert::same($foreignKey->getForeignKeys(), ['y', 'x']);
    }

    public function changesTheRuleOfAForeignKeyInAnotherOrderThanTheReferencedKey(): void
    {
        $this->createParent();
        $this->declareChild()->save();

        $child = $this->schema('child');
        $child->foreignKey(['a', 'b'])->references('parent', ['y', 'x'])->onDelete('CASCADE');
        $child->save();

        Assert::same($this->schema('child')->foreignKey(['a', 'b'])->getDeleteRule(), 'CASCADE');
        Assert::count($this->schema('child')->getForeignKeys(), 1);
    }

    public function dropsAForeignKeyInAnotherOrderThanTheReferencedKey(): void
    {
        $this->createParent();
        $this->declareChild()->save();

        $child = $this->schema('child');
        Assert::true($child->hasForeignKey(['a', 'b']));
        $child->dropForeignKey(['a', 'b']);
        $child->save();

        Assert::same($this->schema('child')->getForeignKeys(), []);
    }

    public function readsAForeignKeyWithAGeneratedNameInTheDeclaredOrder(): void
    {
        $this->createParent();
        $this->declareChild()->save();

        $keys = \array_values($this->schema('child')->getForeignKeys());

        Assert::same($keys[0]->getColumns(), ['a', 'b']);
        Assert::same($keys[0]->getForeignKeys(), ['y', 'x']);
        Assert::false($this->schema('child')->hasForeignKey(['b', 'a']));
    }

    public function keepsAForeignKeyWithAnotherNameSynced(): void
    {
        $this->createParent();
        $child = $this->schema('child');
        $child->primary('id');
        $child->integer('a');
        $child->integer('b');
        $child->save();
        $this->database->execute(
            'ALTER TABLE "child" ADD CONSTRAINT "fk_custom" FOREIGN KEY ("a", "b") REFERENCES "parent" ("y", "x")',
        );

        Assert::same($this->schema('child')->foreignKey(['b', 'a'])->getForeignKeys(), ['x', 'y']);

        $child = $this->declareChild();
        Assert::same($child->foreignKey(['a', 'b'])->getName(), 'fk_custom');
        Assert::false($child->getComparator()->hasChanges());

        $child->foreignKey(['a', 'b'])->onDelete('CASCADE');
        $child->save();

        $child = $this->schema('child');
        Assert::count($child->getForeignKeys(), 1);
        Assert::same($child->foreignKey(['a', 'b'])->getDeleteRule(), 'CASCADE');
    }

    #[DataSet([false, false], 'parent key first')]
    #[DataSet([true, false], 'other key first')]
    #[DataSet([false, true], 'parent key first, keys reset')]
    #[DataSet([true, true], 'other key first, keys reset')]
    public function resyncsTwoKeysOverTheSameColumnsInAnotherOrder(bool $otherFirst, bool $reset): void
    {
        $this->createParent();
        $other = $this->schema('other');
        $other->integer('u')->nullable(false);
        $other->integer('v')->nullable(false);
        $other->setPrimaryKeys(['u', 'v']);
        $other->save();
        $this->declareTwoKeys($this->schema('child'), $otherFirst, $reset)->save();

        Assert::false($this->declareTwoKeys($this->schema('child'), $otherFirst, $reset)->getComparator()->hasChanges());

        $this->declareTwoKeys($this->schema('child'), $otherFirst, $reset, 'CASCADE')->save();

        $child = $this->schema('child');
        Assert::count($child->getForeignKeys(), 2);
        Assert::same($child->foreignKey(['a', 'b'])->getForeignTable(), 'parent');
        Assert::same($child->foreignKey(['a', 'b'])->getDeleteRule(), 'NO ACTION');
        Assert::same($child->foreignKey(['b', 'a'])->getForeignTable(), 'other');
        Assert::same($child->foreignKey(['b', 'a'])->getDeleteRule(), 'CASCADE');
    }

    public function resyncsAKeyInAnotherOrderAfterTheKeysAreReset(): void
    {
        $this->createParent();
        $this->declareChild()->save();

        $child = $this->schema('child');
        $state = $child->getState();
        foreach ($state->getForeignKeys() as $foreignKey) {
            $state->forgetForeignKey($foreignKey);
        }
        $child->setState($state);
        $child->foreignKey(['a', 'b'], false)->references('parent', ['y', 'x']);
        $child->integer('c')->nullable(true);
        $child->save();

        $child = $this->schema('child');
        Assert::count($child->getForeignKeys(), 1);
        Assert::true($child->hasColumn('c'));
        Assert::same($child->foreignKey(['a', 'b'])->getForeignKeys(), ['y', 'x']);
    }

    private function declareTwoKeys(
        AbstractTable $child,
        bool $otherFirst,
        bool $reset,
        string $otherRule = 'NO ACTION',
    ): AbstractTable {
        if ($reset) {
            $state = $child->getState();
            foreach ($state->getForeignKeys() as $foreignKey) {
                $state->forgetForeignKey($foreignKey);
            }
            $child->setState($state);
        }

        $child->primary('id');
        $child->integer('a');
        $child->integer('b');
        $declare = [
            static fn() => $child->foreignKey(['a', 'b'], false)->references('parent', ['y', 'x']),
            static fn() => $child->foreignKey(['b', 'a'], false)->references('other', ['u', 'v'])->onDelete($otherRule),
        ];
        foreach ($otherFirst ? \array_reverse($declare) : $declare as $fn) {
            $fn();
        }

        return $child;
    }

    private function createParent(): void
    {
        $parent = $this->schema('parent');
        $parent->integer('x')->nullable(false);
        $parent->integer('y')->nullable(false);
        $parent->setPrimaryKeys(['x', 'y']);
        $parent->save();
    }

    private function declareChild(): AbstractTable
    {
        $child = $this->schema('child');
        $child->primary('id');
        $child->integer('a');
        $child->integer('b');
        $child->foreignKey(['a', 'b'], false)->references('parent', ['y', 'x']);

        return $child;
    }
}
