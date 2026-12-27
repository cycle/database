<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Firebird;

use Cycle\Database\Database;
use Cycle\Database\Exception\CompilerException;
use Cycle\Database\Injection\Expression;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Query\OnConflict;
use Cycle\Database\Tests\Unit\Stub\FakeFirebirdDriver;
use Cycle\Testing\Database\Assert\SqlAssert;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

#[Test]
final class FirebirdCompilerTest
{
    public function selectWithoutTableReadsFromRdbDatabase(): void
    {
        Assert::same(self::squash($this->db()->select(new Fragment('1'))->sqlStatement()), 'SELECT 1 FROM RDB$DATABASE');
    }

    public function selectFromATableKeepsIt(): void
    {
        Assert::same(self::squash($this->db()->select()->from('t')->sqlStatement()), 'SELECT * FROM "t"');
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

    public function forUpdateLocksTheRows(): void
    {
        Assert::same(
            self::squash($this->db()->select()->from('t')->forUpdate()->sqlStatement()),
            'SELECT * FROM "t" FOR UPDATE WITH LOCK',
        );
        Assert::same(self::squash($this->db()->select()->from('t')->sqlStatement()), 'SELECT * FROM "t"');
    }

    public function insertOfOneRowReturnsTheKey(): void
    {
        $insert = $this->db()->insert('t')->values(['a' => 1, 'b' => 'x'])->returning('id');

        Assert::same(self::squash($insert->sqlStatement()), 'INSERT INTO "t" ("a", "b") VALUES (?, ?) RETURNING "id"');
        SqlAssert::sameParameters($insert, [1, 'x']);
    }

    public function insertOfSeveralRowsIsAStatementPerRow(): void
    {
        $insert = $this->db()->insert('t')->columns('a', 'b')->values(1, 'x')->values(2, 'y');

        Assert::same(
            self::squash($insert->sqlStatement()),
            'INSERT INTO "t" ("a", "b") VALUES (?, ?); INSERT INTO "t" ("a", "b") VALUES (?, ?)',
        );
        SqlAssert::sameParameters($insert, [1, 'x', 2, 'y']);
    }

    public function insertOfDefaultValues(): void
    {
        Assert::same(self::squash($this->db()->insert('t')->values([])->sqlStatement()), 'INSERT INTO "t" DEFAULT VALUES');
        Assert::same(
            self::squash($this->db()->insert('t')->values([])->returning('id', new Fragment('1'))->sqlStatement()),
            'INSERT INTO "t" DEFAULT VALUES RETURNING "id",1',
        );
    }

    public function upsertUpdatesEveryColumnButTheTarget(): void
    {
        $upsert = $this->db()->insert('t')->values(['k' => 'a', 'v' => 1, 'w' => 2])->onConflict('k');

        Assert::same(
            self::squash($upsert->sqlStatement()),
            'MERGE INTO "t" "target" USING RDB$DATABASE ON ("target"."k" = ?) '
            . 'WHEN MATCHED THEN UPDATE SET "v" = ?, "w" = ? '
            . 'WHEN NOT MATCHED THEN INSERT ("k", "v", "w") VALUES (?, ?, ?)',
        );
        SqlAssert::sameParameters($upsert, ['a', 1, 2, 'a', 1, 2]);
    }

    public function upsertWithOnlyTargetColumnsUpdatesThem(): void
    {
        $upsert = $this->db()->insert('t')->values(['k' => 'a'])->onConflict('k');

        Assert::same(
            self::squash($upsert->sqlStatement()),
            'MERGE INTO "t" "target" USING RDB$DATABASE ON ("target"."k" = ?) '
            . 'WHEN MATCHED THEN UPDATE SET "k" = ? WHEN NOT MATCHED THEN INSERT ("k") VALUES (?)',
        );
    }

    public function upsertOverSeveralColumnsAndRows(): void
    {
        $upsert = $this->db()->insert('t')
            ->values([['k1' => 'a', 'k2' => 'b', 'v' => 1], ['k1' => 'c', 'k2' => 'd', 'v' => 2]])
            ->onConflict(OnConflict::target(['k1', 'k2'])->doUpdate(['v']));

        Assert::same(
            self::squash($upsert->sqlStatement()),
            'MERGE INTO "t" "target" USING RDB$DATABASE ON ("target"."k1" = ? AND "target"."k2" = ?) '
            . 'WHEN MATCHED THEN UPDATE SET "v" = ? WHEN NOT MATCHED THEN INSERT ("k1", "k2", "v") VALUES (?, ?, ?); '
            . 'MERGE INTO "t" "target" USING RDB$DATABASE ON ("target"."k1" = ? AND "target"."k2" = ?) '
            . 'WHEN MATCHED THEN UPDATE SET "v" = ? WHEN NOT MATCHED THEN INSERT ("k1", "k2", "v") VALUES (?, ?, ?)',
        );
        SqlAssert::sameParameters($upsert, ['a', 'b', 1, 'a', 'b', 1, 'c', 'd', 2, 'c', 'd', 2]);
    }

    public function upsertWithExpressions(): void
    {
        $upsert = $this->db()->insert('t')
            ->values(['k' => 'a', 'v' => 1])
            ->onConflict(OnConflict::target('k')->doUpdate(['v' => new Expression('target.v + ?', 5)]));

        Assert::same(
            self::squash($upsert->sqlStatement()),
            'MERGE INTO "t" "target" USING RDB$DATABASE ON ("target"."k" = ?) '
            . 'WHEN MATCHED THEN UPDATE SET "v" = "target"."v" + ? WHEN NOT MATCHED THEN INSERT ("k", "v") VALUES (?, ?)',
        );
        SqlAssert::sameParameters($upsert, ['a', 5, 'a', 1]);
    }

    public function upsertDoingNothing(): void
    {
        $upsert = $this->db()->insert('t')->values(['k' => 'a', 'v' => 1])->onConflict(OnConflict::target('k')->doNothing());

        Assert::same(
            self::squash($upsert->sqlStatement()),
            'MERGE INTO "t" "target" USING RDB$DATABASE ON ("target"."k" = ?) '
            . 'WHEN NOT MATCHED THEN INSERT ("k", "v") VALUES (?, ?)',
        );
        SqlAssert::sameParameters($upsert, ['a', 'a', 1]);
    }

    public function upsertNeedsColumns(): void
    {
        Expect::exception(CompilerException::class);

        $this->db()->insert('t')->values([])->onConflict('k')->sqlStatement();
    }

    public function upsertNeedsTheTargetAmongTheColumns(): void
    {
        Expect::exception(CompilerException::class);

        $this->db()->insert('t')->values(['v' => 1])->onConflict('k')->sqlStatement();
    }

    public function upsertNeedsTheUpdatedColumnsAmongTheColumns(): void
    {
        Expect::exception(CompilerException::class);

        $this->db()->insert('t')->values(['k' => 'a'])->onConflict(OnConflict::target('k')->doUpdate(['v']))->sqlStatement();
    }

    public function jsonPathIsRejected(): void
    {
        Expect::exception(CompilerException::class);

        $this->db()->select()->from('t')->orderBy('data->a')->sqlStatement();
    }

    public function upsertNeedsAColumnToUpdate(): void
    {
        Expect::exception(CompilerException::class);

        $this->db()->insert('t')->values(['k' => 'a', 'v' => 1])->onConflict(OnConflict::target('k')->doUpdate([]))->sqlStatement();
    }

    public function prefixGoesToTheTable(): void
    {
        $db = new Database('default', 'p_', FakeFirebirdDriver::make());

        Assert::same(self::squash($db->insert('t')->values(['a' => 1])->sqlStatement()), 'INSERT INTO "p_t" ("a") VALUES (?)');
        Assert::same(
            self::squash($db->insert('t')->values(['k' => 1, 'v' => 2])->onConflict('k')->sqlStatement()),
            'MERGE INTO "p_t" "target" USING RDB$DATABASE ON ("target"."k" = ?) '
            . 'WHEN MATCHED THEN UPDATE SET "v" = ? WHEN NOT MATCHED THEN INSERT ("k", "v") VALUES (?, ?)',
        );
    }

    private static function squash(string $sql): string
    {
        return \trim((string) \preg_replace('/\s+/', ' ', $sql));
    }

    private function db(): Database
    {
        return new Database('default', '', FakeFirebirdDriver::make());
    }
}
