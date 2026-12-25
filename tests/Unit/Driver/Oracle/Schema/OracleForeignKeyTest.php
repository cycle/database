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
}
