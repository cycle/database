<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Firebird\Query;

use Cycle\Database\Database;
use Cycle\Database\Driver\Firebird\Query\FirebirdInsertQuery;
use Cycle\Database\Exception\BuilderException;
use Cycle\Database\Exception\ReadonlyConnectionException;
use Cycle\Database\Tests\Unit\Stub\FakeFirebirdDriver;
use Cycle\Testing\Database\Mock\StubDriver;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

#[Test]
final class FirebirdInsertQueryTest
{
    public function worksWithTheFirebirdDriverOnly(): void
    {
        Expect::exception(BuilderException::class);

        (new FirebirdInsertQuery('t'))->withDriver(StubDriver::make());
    }

    public function returningNeedsAColumn(): void
    {
        Expect::exception(BuilderException::class);

        $this->db()->insert('t')->values(['a' => 1])->returning();
    }

    public function upsertTakesNoReturning(): void
    {
        Expect::exception(BuilderException::class);

        $this->db()->insert('t')->values(['a' => 1])->onConflict('a')->returning('a');
    }

    public function oneRowReturnsThePrimaryKeyWithoutATransaction(): void
    {
        $driver = $this->driver(['p_t' => 'id']);
        $driver->routedPdo()->on('INSERT', [['id' => 7]]);

        $id = (new Database('default', 'p_', $driver))->insert('t')->values(['a' => 1])->run();

        Assert::same($id, 7);
        Assert::same($driver->primaryKeyLookups[0], ['p_', 't']);
        Assert::same($driver->routedPdo()->queries(), ['INSERT INTO "p_t" ("a") VALUES (?) RETURNING "id"']);
        Assert::same($driver->routedPdo()->log, []);
        Assert::same($driver->cached()[0]->closed, 1, 'The result is closed.');
    }

    public function stringKeyIsReturnedAsItIs(): void
    {
        $driver = $this->driver(['t' => 'code']);
        $driver->routedPdo()->on('INSERT', [['code' => '00123']]);

        Assert::same($this->db($driver)->insert('t')->values(['code' => '00123'])->run(), '00123');
    }

    public function tableWithoutPrimaryKeyReturnsNothing(): void
    {
        $driver = $this->driver([]);

        $result = $this->db($driver)->insert('t')->values(['a' => 1])->run();

        Assert::null($result);
        Assert::same($driver->routedPdo()->queries(), ['INSERT INTO "t" ("a") VALUES (?)']);
        Assert::same($driver->routedPdo()->executed[0]['params'], [1 => [1, \PDO::PARAM_INT]]);
    }

    public function oneReturnedColumnIsAValue(): void
    {
        $driver = $this->driver(['t' => 'id']);
        $driver->routedPdo()->on('INSERT', [['name' => 'Anton', 'id' => 3]]);

        Assert::same($this->db($driver)->insert('t')->values(['name' => 'Anton'])->returning('name')->run(), 'Anton');
        Assert::same($driver->routedPdo()->queries(), ['INSERT INTO "t" ("name") VALUES (?) RETURNING "name"']);
    }

    public function severalReturnedColumnsAreARow(): void
    {
        $driver = $this->driver(['t' => 'id']);
        $driver->routedPdo()->on('INSERT', [['id' => 3, 'name' => 'Anton']]);

        $row = $this->db($driver)->insert('t')->values(['name' => 'Anton'])->returning('id', 'name')->run();

        Assert::same($row, ['id' => 3, 'name' => 'Anton']);
    }

    public function severalRowsRunOneByOneAndReturnTheFirstKey(): void
    {
        $driver = $this->driver(['t' => 'id']);
        $driver->routedPdo()->on('VALUES (?) RETURNING', [['id' => 1]]);
        $insert = $this->db($driver)->insert('t')->values([['a' => 10], ['a' => 20], ['a' => 30]]);

        $id = $insert->run();

        Assert::same($id, 1);
        Assert::same($driver->routedPdo()->log, ['BEGIN', 'COMMIT']);
        Assert::same(\array_column($driver->routedPdo()->executed, 'params'), [
            [1 => [10, \PDO::PARAM_INT]],
            [1 => [20, \PDO::PARAM_INT]],
            [1 => [30, \PDO::PARAM_INT]],
        ]);
        Assert::same(\count($insert->getTokens()['values']), 3, 'The query keeps its rows.');
    }

    public function firstRowKeyIsTheResult(): void
    {
        $driver = $this->driver(['t' => 'id']);
        // The key of a row is its value plus 100.
        $driver->routedPdo()->on('INSERT', static fn(array $bound): array => [['id' => $bound[1][0] + 100]]);
        $insert = $this->db($driver)->insert('t')->values([['a' => 1], ['a' => 2], ['a' => 3]]);

        $first = $insert->run();

        Assert::same($first, 101);
    }

    public function upsertReturnsNothing(): void
    {
        $driver = $this->driver(['t' => 'id']);

        $result = $this->db($driver)->insert('t')->values(['a' => 1])->onConflict('a')->run();

        Assert::null($result);
        Assert::false(\str_contains($driver->routedPdo()->queries()[0], 'RETURNING'));
        Assert::same($driver->primaryKeyLookups, []);
    }

    public function readonlyConnectionRefusesBeforeRunning(): void
    {
        $driver = FakeFirebirdDriver::routed(readonly: true);
        $driver->primaryKeyMap = ['t' => 'id'];

        try {
            $this->db($driver)->insert('t')->values(['a' => 1])->run();
            Assert::fail('A read-only connection writes nothing.');
        } catch (ReadonlyConnectionException) {
        }

        Assert::same($driver->routedPdo()->queries(), []);
    }

    public function queryWithoutADriverHasNoPrimaryKeyToReturn(): void
    {
        Assert::same((new FirebirdInsertQuery('t'))->getTokens()['return'], []);
    }

    private function driver(array $primaryKeys): FakeFirebirdDriver
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->primaryKeyMap = $primaryKeys;

        return $driver;
    }

    private function db(?FakeFirebirdDriver $driver = null): Database
    {
        return new Database('default', '', $driver ?? $this->driver([]));
    }
}
