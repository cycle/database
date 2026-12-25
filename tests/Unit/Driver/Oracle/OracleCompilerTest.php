<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Oracle;

use Cycle\Database\Database;
use Cycle\Database\Exception\CompilerException;
use Cycle\Database\Injection\Expression;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Query\OnConflict;
use Cycle\Database\Query\QueryParameters;
use Cycle\Database\Tests\Unit\Stub\FakeOracleDriver;
use Cycle\Testing\Database\Assert\SqlAssert;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

#[Test]
final class OracleCompilerTest
{
    private ?FakeOracleDriver $driver = null;

    public function selectWithoutTableReadsFromDual(): void
    {
        SqlAssert::same($this->db()->select(new Fragment('1')), 'SELECT 1 FROM DUAL', $this->driver());
    }

    public function tableAliasesHaveNoAsKeyword(): void
    {
        $select = $this->db('p_')->select('u.id', 'name AS n')
            ->from('users AS u')
            ->leftJoin('photos', 'ph')->on('ph.user_id', 'u.id')
            ->innerJoin($this->db('p_')->select('id')->from('users'), 'sub')->on('sub.id', 'u.id');

        Assert::same(
            self::squash($select->sqlStatement()),
            'SELECT "u"."id", "name" AS "n" FROM "p_users" "u" LEFT JOIN "p_photos" "ph" ON "ph"."user_id" = "u"."id" '
            . 'INNER JOIN (SELECT "id" FROM "p_users") "sub" ON "sub"."id" = "u"."id"',
        );
    }

    public function limitAndOffset(): void
    {
        $db = $this->db();

        Assert::same(self::squash($db->select()->from('t')->limit(5)->sqlStatement()), 'SELECT * FROM "t" FETCH NEXT ? ROWS ONLY');
        Assert::same(self::squash($db->select()->from('t')->offset(3)->sqlStatement()), 'SELECT * FROM "t" OFFSET ? ROWS');

        $select = $db->select()->from('t')->where('a', 1)->limit(5)->offset(3);
        Assert::same(self::squash($select->sqlStatement()), 'SELECT * FROM "t" WHERE "a" = ? OFFSET ? ROWS FETCH NEXT ? ROWS ONLY');
        SqlAssert::sameParameters($select, [1, 3, 5]);
    }

    public function cachedQueriesKeepTheParameterOrder(): void
    {
        $db = $this->db();

        foreach ([[5, 3], [7, 0], [2, 9]] as [$limit, $offset]) {
            $select = $db->select()->from('t')->where('a', 'x')->limit($limit)->offset($offset);
            SqlAssert::sameParameters($select, ['x', $offset, $limit]);
        }

        $select = $db->select()->from('t')->limit(4);
        Assert::same(self::squash($select->sqlStatement()), 'SELECT * FROM "t" FETCH NEXT ? ROWS ONLY');
        SqlAssert::sameParameters($select, [4]);

        $select = $db->select()->from('t')->offset(6);
        Assert::same(self::squash($select->sqlStatement()), 'SELECT * FROM "t" OFFSET ? ROWS');
        SqlAssert::sameParameters($select, [6]);
    }

    public function cacheTellsLimitAndOffsetApart(): void
    {
        $db = $this->db();

        Assert::same(self::squash($db->select()->from('t')->limit(5)->sqlStatement()), 'SELECT * FROM "t" FETCH NEXT ? ROWS ONLY');
        Assert::same(self::squash($db->select()->from('t')->sqlStatement()), 'SELECT * FROM "t"');
        Assert::same(self::squash($db->select()->from('t')->offset(5)->sqlStatement()), 'SELECT * FROM "t" OFFSET ? ROWS');
        Assert::same(self::squash($db->select()->from('t')->sqlStatement()), 'SELECT * FROM "t"');
        Assert::same(
            self::squash($db->select()->from('t')->limit(1)->offset(2)->sqlStatement()),
            'SELECT * FROM "t" OFFSET ? ROWS FETCH NEXT ? ROWS ONLY',
        );
    }

    public function uncachedQueriesKeepTheParameterOrder(): void
    {
        $db = new Database('default', '', FakeOracleDriver::make(queryCache: false));

        SqlAssert::sameParameters($db->select()->from('t')->where('a', 'x')->limit(5)->offset(3), ['x', 3, 5]);
        SqlAssert::sameParameters($db->select()->from('t')->limit(5), [5]);
        SqlAssert::sameParameters($db->select()->from('t')->offset(3), [3]);
    }

    public function insertAndMergePrefixTheTable(): void
    {
        $db = $this->db('p_');

        Assert::same(self::squash($db->insert('t')->values(['a' => 1])->sqlStatement()), 'INSERT INTO "p_t" ("a") VALUES (?)');
        Assert::same(
            self::squash($db->insert('t')->values(['a' => 1])->onConflict('a')->sqlStatement()),
            'MERGE INTO "p_t" "target" USING (SELECT ? "a" FROM DUAL) "source" ON ("target"."a" = "source"."a") '
            . 'WHEN MATCHED THEN UPDATE SET "target"."a" = "source"."a" WHEN NOT MATCHED THEN INSERT ("a") VALUES ("source"."a")',
        );
    }

    public function exceptIsMinus(): void
    {
        $db = $this->db();
        $select = $db->select('id')->from('a')
            ->except($db->select('id')->from('b'))
            ->exceptAll($db->select('id')->from('c'));

        Assert::same(
            self::squash($select->sqlStatement()),
            'SELECT "id" FROM "a" MINUS (SELECT "id" FROM "b") MINUS ALL (SELECT "id" FROM "c")',
        );
    }

    public function limitedSelectForUpdateLocksThroughRowIds(): void
    {
        $select = $this->db('p_')->select('u.id')->from('users AS u')
            ->where('u.name', 'Anton')->orderBy('u.id', 'DESC')->limit(1)->offset(2)->forUpdate();

        Assert::same(
            self::squash($select->sqlStatement()),
            'SELECT "u"."id" FROM "p_users" "u" WHERE ROWID IN ('
            . 'SELECT ROWID FROM "p_users" "u" WHERE "u"."name" = ? ORDER BY "u"."id" DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY'
            . ') ORDER BY "u"."id" DESC FOR UPDATE',
        );
        SqlAssert::sameParameters($select, ['Anton', 2, 1]);

        $select = $this->db()->select()->from('t')->offset(2)->forUpdate();
        Assert::same(
            self::squash($select->sqlStatement()),
            'SELECT * FROM "t" WHERE ROWID IN (SELECT ROWID FROM "t" OFFSET ? ROWS) FOR UPDATE',
        );
    }

    public function selectForUpdateWithoutLimitStaysPlain(): void
    {
        $select = $this->db()->select()->from('t')->where('a', 1)->forUpdate();

        Assert::same(self::squash($select->sqlStatement()), 'SELECT * FROM "t" WHERE "a" = ? FOR UPDATE');
    }

    public function complexSelectForUpdateKeepsTheLimit(): void
    {
        $db = $this->db();
        $cases = [
            'join' => $db->select()->from('t')->leftJoin('u')->on('u.id', 't.id'),
            'group' => $db->select()->from('t')->groupBy('a'),
            'having' => $db->select()->from('t')->groupBy('a')->having('a', '>', 1),
            'distinct' => $db->select()->from('t')->distinct(),
            'union' => $db->select()->from('t')->union($db->select()->from('u')),
            'intersect' => $db->select()->from('t')->intersect($db->select()->from('u')),
            'except' => $db->select()->from('t')->except($db->select()->from('u')),
            'two tables' => $db->select()->from(['t', 'u']),
            'subquery' => $db->select()->from($db->select()->from('t')),
        ];

        foreach ($cases as $case => $select) {
            $sql = self::squash($select->limit(1)->forUpdate()->sqlStatement());
            Assert::false(\str_contains($sql, 'ROWID'), $case);
            Assert::true(\str_ends_with($sql, 'FETCH NEXT ? ROWS ONLY FOR UPDATE'), $case);
        }
    }

    public function insertsOneRowWithReturning(): void
    {
        $insert = $this->db()->insert('t')->values(['a' => 1])->returning('id', new Fragment('"a" + 1'));

        Assert::same(self::squash($insert->sqlStatement()), 'INSERT INTO "t" ("a") VALUES (?) RETURNING "id", "a" + 1 INTO ?, ?');
    }

    public function insertsDefaultRow(): void
    {
        $db = $this->db();

        Assert::same(self::squash($db->insert('t')->values([])->sqlStatement()), 'INSERT INTO "t" VALUES (DEFAULT)');
        Assert::same(
            self::squash($db->insert('t')->values([])->returning('id')->sqlStatement()),
            'INSERT INTO "t" ("id") VALUES (DEFAULT) RETURNING "id" INTO ?',
        );
        Assert::same(
            self::squash($db->insert('t')->values([])->returning(new Fragment('"id"'))->sqlStatement()),
            'INSERT INTO "t" VALUES (DEFAULT) RETURNING "id" INTO ?',
        );
    }

    public function insertsSeveralRowsFromDual(): void
    {
        $insert = $this->db()->insert('t')->columns('a', 'b')
            ->values(1, new Expression('NOW()'))
            ->values(2, 3)
            ->returning('id');

        Assert::same(
            self::squash($insert->sqlStatement()),
            'INSERT INTO "t" ("a", "b") SELECT ?, NOW() FROM DUAL UNION ALL SELECT ?, ? FROM DUAL',
        );
        SqlAssert::sameParameters($insert, [1, 2, 3]);
    }

    public function upsertIsAMerge(): void
    {
        $upsert = $this->db()->insert('t')->values([['k' => 'a', 'n' => 1], ['k' => 'b', 'n' => 2]])->onConflict('k');

        Assert::same(
            self::squash($upsert->sqlStatement()),
            'MERGE INTO "t" "target" USING (SELECT ? "k", ? "n" FROM DUAL UNION ALL SELECT ? "k", ? "n" FROM DUAL) "source" '
            . 'ON ("target"."k" = "source"."k") WHEN MATCHED THEN UPDATE SET "target"."n" = "source"."n" '
            . 'WHEN NOT MATCHED THEN INSERT ("k", "n") VALUES ("source"."k", "source"."n")',
        );
        SqlAssert::sameParameters($upsert, ['a', 1, 'b', 2]);
    }

    public function upsertOnSeveralColumnsDoingNothing(): void
    {
        $upsert = $this->db()->insert('t')->values(['k' => 'a', 'l' => 'b', 'n' => 1])
            ->onConflict(OnConflict::target(['k', 'l'])->doNothing());

        Assert::same(
            self::squash($upsert->sqlStatement()),
            'MERGE INTO "t" "target" USING (SELECT ? "k", ? "l", ? "n" FROM DUAL) "source" '
            . 'ON ("target"."k" = "source"."k" AND "target"."l" = "source"."l") '
            . 'WHEN NOT MATCHED THEN INSERT ("k", "l", "n") VALUES ("source"."k", "source"."l", "source"."n")',
        );
    }

    public function upsertRequiresColumnsAndTarget(): void
    {
        $compiler = $this->driver()->getQueryCompiler();

        Expect::exception(CompilerException::class)->withMessage('Upsert query must define at least one column.');

        $compiler->compile(new QueryParameters(), '', $this->db()->insert('t')->onConflict('k'));
    }

    public function ordersByAJsonPath(): void
    {
        $select = $this->db()->select()->from('t')->orderBy('data->theme', 'DESC');

        Assert::same(self::squash($select->sqlStatement()), 'SELECT * FROM "t" ORDER BY JSON_VALUE("data", \'$."theme"\') DESC');
    }

    private static function squash(string $sql): string
    {
        return \trim((string) \preg_replace('/\s+/', ' ', $sql));
    }

    private function driver(): FakeOracleDriver
    {
        return $this->driver ??= FakeOracleDriver::make();
    }

    private function db(string $prefix = ''): Database
    {
        return new Database('default', $prefix, $this->driver());
    }
}
