<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Oracle\Query;

use Cycle\Database\Database;
use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Driver\Oracle\Query\OracleInsertQuery;
use Cycle\Database\Exception\BuilderException;
use Cycle\Database\Exception\ReadonlyConnectionException;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Tests\Unit\Stub\FakeOracleDriver;
use Cycle\Database\Tests\Unit\Stub\ReturningPDO;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

#[Test]
final class OracleInsertQueryTest
{
    public function acceptsOnlyTheOracleDriver(): void
    {
        Expect::exception(BuilderException::class)->withMessage('Oracle InsertQuery can be used only with Oracle driver');

        (new OracleInsertQuery())->withDriver(\Mockery::mock(DriverInterface::class)->shouldIgnoreMissing());
    }

    public function returningNeedsAColumn(): void
    {
        Expect::exception(BuilderException::class)->withMessage('RETURNING clause should contain at least 1 column.');

        $this->db(new ReturningPDO([]))->insert('t')->returning();
    }

    public function returningIsNotForAnUpsert(): void
    {
        Expect::exception(BuilderException::class)->withMessage('Oracle does not support RETURNING in an upsert.');

        $this->db(new ReturningPDO([]))->insert('t')->values(['a' => 1])->onConflict('a')->returning('id');
    }

    public function returnsOneColumn(): void
    {
        $pdo = new ReturningPDO(['5']);

        $result = $this->db($pdo)->insert('t')->values(['a' => 1])->returning('a')->run();

        Assert::same($result, '5');
        Assert::same(\end($pdo->executed)['sql'], 'INSERT INTO "t" ("a") VALUES (?) RETURNING "a" INTO ?');
    }

    public function returnsSeveralColumnsByName(): void
    {
        $result = $this->db(new ReturningPDO(['5', 'x', '6']))->insert('t')->values(['a' => 1])
            ->returning('id', 'a', new Fragment('"id" + 1'))->run();

        Assert::same($result, ['id' => '5', 'a' => 'x', 2 => '6']);
    }

    public function returnsTheDetectedPrimaryKeyAsAnInteger(): void
    {
        $pdo = new ReturningPDO(['12'], [
            [['COUNT(*)' => '1']], // getPrimaryKey() checks the table
            [['COUNT(*)' => '1']], // so does the schema
            [], [], [], [],
            [['COLUMN_NAME' => 'id']],
        ]);
        $db = $this->db($pdo);

        Assert::same($db->insert('t')->values(['a' => 1])->run(), 12);
        Assert::same(\end($pdo->executed)['sql'], 'INSERT INTO "t" ("a") VALUES (?) RETURNING "id" INTO ?');

        // A key that is not a number comes back as it is.
        $pdo = new ReturningPDO(['k-1'], [[['COUNT(*)' => '1']], [['COUNT(*)' => '1']], [], [], [], [], [['COLUMN_NAME' => 'code']]]);
        Assert::same($this->db($pdo)->insert('t')->values(['a' => 1])->run(), 'k-1');

        // Several rows return no key.
        Assert::null($db->insert('t')->values([['a' => 1], ['a' => 2]])->run());
    }

    public function returningWithNamedArgumentsKeepsTheColumnNames(): void
    {
        $result = $this->db(new ReturningPDO(['5', 'x']))->insert('t')->values(['a' => 1])
            ->returning(...['first' => 'id', 'second' => 'a'])->run();

        Assert::same($result, ['id' => '5', 'a' => 'x']);
    }

    public function insertWithoutReturningRunsOnce(): void
    {
        $pdo = new ReturningPDO([]);

        $this->db($pdo)->insert('t')->values(['a' => 1])->run();

        Assert::count(\array_filter($pdo->executed, static fn(array $query): bool => \str_starts_with($query['sql'], 'INSERT')), 1);
    }

    public function insertWithoutAKeyReturnsNothing(): void
    {
        $pdo = new ReturningPDO([]);

        Assert::null($this->db($pdo)->insert('t')->values(['a' => 1])->run());
        Assert::same(\end($pdo->executed)['sql'], 'INSERT INTO "t" ("a") VALUES (?)');
    }

    public function upsertReturnsNothing(): void
    {
        $pdo = new ReturningPDO([]);

        Assert::null($this->db($pdo)->insert('t')->values(['a' => 1])->onConflict('a')->run());
        Assert::true(\str_starts_with(\end($pdo->executed)['sql'], 'MERGE INTO'));
    }

    public function returningOnAReadonlyConnectionIsRejected(): void
    {
        $driver = FakeOracleDriver::create(new \Cycle\Database\Config\OracleDriverConfig(
            connection: new \Cycle\Database\Config\Oracle\TcpConnectionConfig('FREEPDB1'),
            readonly: true,
        ));

        Expect::exception(ReadonlyConnectionException::class);

        (new Database('default', '', $driver))->insert('t')->values(['a' => 1])->returning('id')->run();
    }

    private function db(ReturningPDO $pdo): Database
    {
        return new Database('default', '', FakeOracleDriver::make()->withPdo($pdo));
    }
}
