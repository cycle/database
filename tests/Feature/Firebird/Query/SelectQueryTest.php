<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Firebird\Query;

use Cycle\Database\Injection\Fragment;
use Cycle\Database\Tests\Feature\Common\Query\SelectQueryTest as CommonClass;
use Cycle\Testing\Database\Assert\SqlAssert;
use Testo\Assert;
use Testo\Test;

final class SelectQueryTest extends CommonClass
{
    #[Test]
    public function testLimitNoOffset(): void
    {
        $select = $this->database->select()->from(['users'])->limit(10);

        SqlAssert::same($select, 'SELECT * FROM {users} FETCH NEXT ? ROWS ONLY');
        SqlAssert::sameParameters($select, [10]);
    }

    #[Test]
    public function testLimitAndOffset(): void
    {
        $select = $this->database->select()->from(['users'])->limit(10)->offset(20);

        SqlAssert::same($select, 'SELECT * FROM {users} OFFSET ? ROWS FETCH NEXT ? ROWS ONLY');
        SqlAssert::sameParameters($select, [20, 10]);
    }

    #[Test]
    public function testOffsetNoLimit(): void
    {
        $select = $this->database->select()->from(['users'])->offset(20);

        SqlAssert::same($select, 'SELECT * FROM {users} OFFSET ? ROWS');
        SqlAssert::sameParameters($select, [20]);
    }

    #[Test]
    public function testLimitAndOffsetAndOrderBy(): void
    {
        $select = $this->database->select()
            ->from(['users'])
            ->limit(10)
            ->orderBy('name')
            ->offset(20);

        SqlAssert::same($select, 'SELECT * FROM {users} ORDER BY {name} ASC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY');
        SqlAssert::sameParameters($select, [20, 10]);
    }

    #[Test]
    public function testSelectForUpdate(): void
    {
        $select = $this->database->select()
            ->from(['users'])
            ->where('name', 'Antony')
            ->forUpdate();

        SqlAssert::same($select, 'SELECT * FROM {users} WHERE {name} = ? FOR UPDATE WITH LOCK');
    }

    #[Test]
    public function selectWithoutTableReadsFromRdbDatabase(): void
    {
        $select = $this->database->select(new Fragment('1 AS "one"'));

        SqlAssert::same($select, 'SELECT 1 AS {one} FROM RDB$DATABASE');
        Assert::same($select->fetchAll(), [['one' => 1]]);
    }

    #[Test]
    public function limitAndOffsetSelectRows(): void
    {
        $schema = $this->schema('users');
        $schema->primary('id');
        $schema->string('name');
        $schema->save();

        foreach (['a', 'b', 'c', 'd'] as $name) {
            $this->database->table('users')->insertOne(['name' => $name]);
        }

        $names = $this->database->select('name')->from('users')->orderBy('id')->limit(2)->offset(1)->fetchAll();

        Assert::same(\array_column($names, 'name'), ['b', 'c']);
    }
}
