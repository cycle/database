<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Query;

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
    public function selectWithoutTableReadsFromDual(): void
    {
        $select = $this->database->select(new \Cycle\Database\Injection\Fragment('1 AS "one"'));

        SqlAssert::same($select, 'SELECT 1 AS {one} FROM DUAL');
        Assert::same($select->fetchAll(), [['one' => '1']]);
    }

    #[Test]
    public function limitedSelectForUpdateLocksThroughRowIds(): void
    {
        $select = $this->database->select('id')->from('users')->where('name', 'Anton')->orderBy('id')->limit(1)->forUpdate();

        SqlAssert::same(
            $select,
            'SELECT {id} FROM {users} WHERE ROWID IN ('
            . 'SELECT ROWID FROM {users} WHERE {name} = ? ORDER BY {id} ASC FETCH NEXT ? ROWS ONLY'
            . ') ORDER BY {id} ASC FOR UPDATE',
        );
        SqlAssert::sameParameters($select, ['Anton', 1]);
    }

    #[Test]
    public function tableAliasHasNoAsKeyword(): void
    {
        $select = $this->database->select('u.id')->from('users AS u');

        Assert::same(\preg_replace('/\s+/', ' ', $select->sqlStatement()), 'SELECT "u"."id" FROM "users" "u"');
    }
}
