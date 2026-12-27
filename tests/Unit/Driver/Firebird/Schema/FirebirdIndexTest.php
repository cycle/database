<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Firebird\Schema;

use Cycle\Database\Driver\Firebird\Schema\FirebirdForeignKey;
use Cycle\Database\Driver\Firebird\Schema\FirebirdIndex;
use Cycle\Database\Exception\SchemaException;
use Cycle\Database\Tests\Unit\Stub\FakeFirebirdDriver;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
final class FirebirdIndexTest
{
    public function readsAnIndex(): void
    {
        $index = FirebirdIndex::createInstance('t', [
            ['name' => 'idx', 'unique' => null, 'descending' => null, 'column' => 'a'],
            ['name' => 'idx', 'unique' => null, 'descending' => null, 'column' => 'b'],
        ]);

        Assert::same($index->getName(), 'idx');
        Assert::false($index->isUnique());
        Assert::same($index->getColumns(), ['a', 'b']);
        Assert::same($index->getSort(), []);
    }

    public function readsAUniqueDescendingIndex(): void
    {
        $index = FirebirdIndex::createInstance('t', [
            ['name' => 'idx', 'unique' => '1', 'descending' => '1', 'column' => 'a'],
            ['name' => 'idx', 'unique' => '1', 'descending' => '1', 'column' => 'b'],
        ]);

        Assert::true($index->isUnique());
        Assert::same($index->getSort(), ['a' => 'DESC', 'b' => 'DESC']);
        Assert::true($index->isDescending());
    }

    #[DataSet([false, [], 'INDEX "idx" ON "t" ("a", "b")'])]
    #[DataSet([true, [], 'UNIQUE INDEX "idx" ON "t" ("a", "b")'])]
    #[DataSet([false, ['a' => 'ASC', 'b' => 'asc'], 'INDEX "idx" ON "t" ("a", "b")'])]
    #[DataSet([true, ['a' => 'DESC', 'b' => 'desc'], 'UNIQUE DESCENDING INDEX "idx" ON "t" ("a", "b")'])]
    public function declaresTheIndex(bool $unique, array $sort, string $expected): void
    {
        $index = (new FirebirdIndex('t', 'idx'))->columns(['a', 'b'])->unique($unique)->sort($sort);

        Assert::same($index->sqlStatement(FakeFirebirdDriver::make()), $expected);
        Assert::same($index->sqlStatement(FakeFirebirdDriver::make(), false), \str_replace(' ON "t"', '', $expected));
    }

    public function directionsCannotBeMixed(): void
    {
        $index = (new FirebirdIndex('t', 'idx'))->columns(['a', 'b'])->sort(['b' => 'DESC']);

        Expect::exception(SchemaException::class);
        $index->sqlStatement(FakeFirebirdDriver::make());
    }

    #[DataSet(['RESTRICT', 'NO ACTION'])]
    #[DataSet(['restrict', 'NO ACTION'])]
    #[DataSet(['CASCADE', 'CASCADE'])]
    #[DataSet(['SET NULL', 'SET NULL'])]
    #[DataSet(['SET DEFAULT', 'SET DEFAULT'])]
    public function foreignKeyReadsItsRules(string $rule, string $expected): void
    {
        $key = FirebirdForeignKey::createInstance('t', 'p_', [
            'name' => 'fk',
            'updateRule' => $rule,
            'deleteRule' => $rule,
            'columns' => ['a', 'b'],
            'foreignTable' => 'p_parent',
            'foreignColumns' => ['x', 'y'],
        ]);

        Assert::same($key->getName(), 'fk');
        Assert::same($key->getColumns(), ['a', 'b']);
        Assert::same($key->getForeignTable(), 'p_parent');
        Assert::same($key->getForeignKeys(), ['x', 'y']);
        Assert::same($key->getDeleteRule(), $expected);
        Assert::same($key->getUpdateRule(), $expected);
    }

    public function readsASingleColumnIndex(): void
    {
        $index = FirebirdIndex::createInstance('t', [
            ['name' => 'idx', 'unique' => 1, 'descending' => 1, 'column' => 'a'],
        ]);

        Assert::same($index->getName(), 'idx');
        Assert::true($index->isUnique());
        Assert::same($index->getSort(), ['a' => 'DESC']);
    }
}
