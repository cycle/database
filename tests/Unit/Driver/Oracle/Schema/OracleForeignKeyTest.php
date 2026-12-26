<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Oracle\Schema;

use Cycle\Database\Driver\Oracle\Schema\OracleForeignKey;
use Cycle\Database\ForeignKeyInterface;
use Cycle\Database\Tests\Unit\Stub\FakeOracleDriver;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;

#[Test]
final class OracleForeignKeyTest
{
    #[DataSet(['CASCADE', 'CASCADE'])]
    #[DataSet(['cascade', 'CASCADE'])]
    #[DataSet(['SET NULL', 'SET NULL'])]
    #[DataSet(['set null', 'SET NULL'])]
    #[DataSet(['NO ACTION', 'NO ACTION'])]
    #[DataSet(['RESTRICT', 'NO ACTION'])]
    #[DataSet(['SET DEFAULT', 'NO ACTION'])]
    public function keepsOnlyTheDeleteRulesOracleHas(string $rule, string $expected): void
    {
        $key = new OracleForeignKey('t', '', 'fk');

        Assert::same($key->onDelete($rule)->getDeleteRule(), $expected);
    }

    public function ignoresTheUpdateRule(): void
    {
        $key = new OracleForeignKey('t', '', 'fk');

        Assert::same($key->onUpdate(ForeignKeyInterface::CASCADE), $key);
        Assert::same($key->getUpdateRule(), ForeignKeyInterface::NO_ACTION);
    }

    public function writesOnDeleteOnlyForARule(): void
    {
        $driver = FakeOracleDriver::make();
        $key = (new OracleForeignKey('t', '', 'fk'))->columns(['a', 'b'])->references('p', ['x', 'y']);

        Assert::same(
            $key->sqlStatement($driver),
            'CONSTRAINT "fk" FOREIGN KEY ("a", "b") REFERENCES "p" ("x", "y")',
        );
        Assert::same(
            $key->onDelete('set null')->sqlStatement($driver),
            'CONSTRAINT "fk" FOREIGN KEY ("a", "b") REFERENCES "p" ("x", "y") ON DELETE SET NULL',
        );
    }

    public function readsTheDictionaryRow(): void
    {
        $key = OracleForeignKey::createInstance('t', 'p_', [
            'CONSTRAINT_NAME' => 'fk',
            'DELETE_RULE' => 'CASCADE',
            'COLUMNS' => ['a'],
            'R_TABLE_NAME' => 'p_users',
            'R_COLUMNS' => ['id'],
        ]);

        Assert::same($key->getName(), 'fk');
        Assert::same($key->getColumns(), ['a']);
        Assert::same($key->getForeignTable(), 'p_users');
        Assert::same($key->getForeignKeys(), ['id']);
        Assert::same($key->getDeleteRule(), 'CASCADE');
        Assert::same($key->getUpdateRule(), 'NO ACTION');
        Assert::true($key->compare((new OracleForeignKey('t', 'p_', 'fk'))->columns(['a'])->references('users', ['id'])->onDelete('cascade')));
    }

    public function readsAnUnknownRuleAsNoAction(): void
    {
        $key = OracleForeignKey::createInstance('t', '', [
            'CONSTRAINT_NAME' => 'fk', 'DELETE_RULE' => 'RESTRICT', 'COLUMNS' => ['a'], 'R_TABLE_NAME' => 'p', 'R_COLUMNS' => ['id'],
        ]);

        Assert::same($key->getDeleteRule(), 'NO ACTION');
    }

    #[DataSet(['p_child_foreign_a_b_6b2fe425c80c8', ['b', 'a'], ['a', 'b'], ['y', 'x'], false])]
    #[DataSet(['p_child_foreign_b_a_6b2fe425c80c8', ['b', 'a'], ['b', 'a'], ['x', 'y'], false])]
    #[DataSet(['p_child_foreign_user_id_a_6b2fe425c80c8', ['a', 'user_id'], ['user_id', 'a'], ['y', 'x'], false], 'underscores')]
    #[DataSet(['p_child_foreign_a_user_id_6b2fe425c80c8', ['user_id', 'a'], ['a', 'user_id'], ['y', 'x'], false], 'underscores in the last column')]
    #[DataSet(['p_child_foreign_user_id_user_6b2fe425c80c8', ['user', 'user_id'], ['user_id', 'user'], ['y', 'x'], false], 'a column name prefixing another')]
    #[DataSet(['p_child_foreign_c_a_b_6b2fe425c80c8', ['a', 'b', 'c'], ['c', 'a', 'b'], ['z', 'x', 'y'], false], 'three columns')]
    #[DataSet(['p_child_foreign_a_b_c_6b2fe425c80c8', ['b', 'a'], ['b', 'a'], ['x', 'y'], true], 'an extra column')]
    #[DataSet(["p_child_foreign_a_b_6b2fe425c80c8\n", ['b', 'a'], ['b', 'a'], ['x', 'y'], true], 'a line break after the suffix')]
    #[DataSet(['p_child_foreign_a_a_a_6b2fe425c80c8', ['a_a', 'a'], ['a_a', 'a'], ['x', 'y'], true], 'a name read in either order')]
    #[DataSet(['p_child_foreign_a_a_a_6b2fe425c80c8', ['a', 'a_a'], ['a', 'a_a'], ['x', 'y'], true], 'a name read in either order, stored the other way')]
    #[DataSet(['p_child_foreign_c_a_6b2fe425c80c8', ['b', 'a'], ['b', 'a'], ['x', 'y'], true], 'another column')]
    #[DataSet(['p_child_foreign_a_b_6b2fe425c80c', ['b', 'a'], ['b', 'a'], ['x', 'y'], true], 'a short suffix')]
    #[DataSet(['p_child_foreign_a_b_6b2fe425c80cg', ['b', 'a'], ['b', 'a'], ['x', 'y'], true], 'not a hex suffix')]
    #[DataSet(['p_child_foreign_a_b_6b2fe425c80c8x', ['b', 'a'], ['b', 'a'], ['x', 'y'], true], 'a long suffix')]
    #[DataSet(['p_child_foreign_a_6b2fe425c80c8', ['b', 'a'], ['b', 'a'], ['x', 'y'], true], 'a missing column')]
    #[DataSet(['p_child_index_a_b_6b2fe425c80c8', ['b', 'a'], ['b', 'a'], ['x', 'y'], true], 'another type')]
    #[DataSet(['p_other_foreign_a_b_6b2fe425c80c8', ['b', 'a'], ['b', 'a'], ['x', 'y'], true], 'another table')]
    #[DataSet(['xp_child_foreign_a_b_6b2fe425c80c8', ['b', 'a'], ['b', 'a'], ['x', 'y'], true], 'the prefix inside the name')]
    #[DataSet(['0cc175b9c0f1b6a831c399e269772661', ['b', 'a'], ['b', 'a'], ['x', 'y'], true], 'a hashed name')]
    public function readsTheDeclaredOrderFromAGeneratedName(
        string $name,
        array $stored,
        array $columns,
        array $foreignKeys,
        bool $storedOrder,
    ): void {
        $key = OracleForeignKey::createInstance('p_child', 'p_', [
            'CONSTRAINT_NAME' => $name,
            'DELETE_RULE' => 'NO ACTION',
            'COLUMNS' => $stored,
            'R_TABLE_NAME' => 'p_parent',
            'R_COLUMNS' => \array_slice(['x', 'y', 'z'], 0, \count($stored)),
        ]);

        Assert::same($key->getColumns(), $columns);
        Assert::same($key->getForeignKeys(), $foreignKeys);
        Assert::same($key->hasStoredOrder(), $storedOrder);
    }

    public function readsTheDeclaredOrderOfColumnsInAnotherCase(): void
    {
        $key = OracleForeignKey::createInstance('child', '', [
            'CONSTRAINT_NAME' => 'child_foreign_a_userid_6b2fe425c80c8',
            'DELETE_RULE' => 'NO ACTION',
            'COLUMNS' => ['UserId', 'a'],
            'R_TABLE_NAME' => 'parent',
            'R_COLUMNS' => ['x', 'y'],
        ]);

        Assert::same($key->getColumns(), ['a', 'UserId']);
        Assert::same($key->getForeignKeys(), ['y', 'x']);
    }

    public function alignsTheColumnsKeepingTheirReferencedColumns(): void
    {
        $key = new OracleForeignKey('t', '', 'fk');
        $key->columns(['b', 'a', 'c'])->references('p', ['x', 'y', 'z']);

        $key->alignColumns(['a', 'c', 'b']);

        Assert::same($key->getColumns(), ['a', 'c', 'b']);
        Assert::same($key->getForeignKeys(), ['y', 'z', 'x']);
    }
}
