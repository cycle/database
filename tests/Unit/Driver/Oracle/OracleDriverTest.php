<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Oracle;

use Cycle\Database\Database;
use Cycle\Database\Driver\Oracle\OracleStatement;
use Cycle\Database\Exception\DriverException;
use Cycle\Database\Exception\ReadonlyConnectionException;
use Cycle\Database\Exception\StatementException;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\StatementInterface;
use Cycle\Database\Tests\Fixtures\FooBarEnum;
use Cycle\Database\Tests\Unit\Stub\FakeOracleDriver;
use Cycle\Database\Tests\Unit\Stub\ReturningPDO;
use Cycle\Testing\Database\Mock\FakePDO;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

#[Test]
final class OracleDriverTest
{
    public function connectingConfiguresTheSession(): void
    {
        $driver = FakeOracleDriver::make(timezone: "Europe/Mos'cow");

        $driver->connect();

        Assert::same($driver->queries(), [
            "ALTER SESSION SET NLS_DATE_FORMAT = 'YYYY-MM-DD HH24:MI:SS'"
            . " NLS_TIMESTAMP_FORMAT = 'YYYY-MM-DD HH24:MI:SS.FF'"
            . " NLS_TIMESTAMP_TZ_FORMAT = 'YYYY-MM-DD HH24:MI:SS.FF TZH:TZM'"
            . " NLS_NUMERIC_CHARACTERS = '.,'"
            . " TIME_ZONE = 'Europe/Mos''cow'",
        ]);
        Assert::same($driver->getType(), 'Oracle');
    }

    public function bindsValuesByType(): void
    {
        $driver = FakeOracleDriver::make();
        $driver->query('SELECT ?, ?, ?, ?, ?, ?, ? FROM DUAL', [
            true,
            false,
            'text',
            42,
            null,
            FooBarEnum::FOO,
            new \DateTimeImmutable('2024-01-02 03:04:05', new \DateTimeZone('Europe/Moscow')),
        ]);

        Assert::same($driver->fakePdo()->executed[1]['params'], [
            1 => 1,
            2 => 0,
            3 => 'text',
            4 => 42,
            5 => null,
            6 => 'foo',
            7 => '2024-01-02 00:04:05',
        ]);
    }

    public function bindsNamedParameters(): void
    {
        $driver = FakeOracleDriver::make();
        $driver->query('SELECT :a FROM DUAL', [':a' => 'x']);

        Assert::same($driver->fakePdo()->executed[1]['params'], [':a' => 'x']);
    }

    public function bindsBinaryAsHex(): void
    {
        $stream = \fopen('php://memory', 'r+');
        \fwrite($stream, "\x01\xFF");
        \rewind($stream);
        $driver = FakeOracleDriver::make();

        $driver->query('SELECT ?, ?, ? FROM DUAL', [
            new Parameter("\x00\xAB", \PDO::PARAM_LOB),
            new Parameter($stream, \PDO::PARAM_LOB),
            new Parameter(null, \PDO::PARAM_LOB),
        ]);

        Assert::same($driver->fakePdo()->executed[1]['params'], [1 => '00ab', 2 => '01ff', 3 => null]);
    }

    public function bindsBinaryUpToTheLimit(): void
    {
        $driver = FakeOracleDriver::make();

        $driver->query('SELECT ? FROM DUAL', [new Parameter(\str_repeat('a', 16383), \PDO::PARAM_LOB)]);

        Assert::same(\strlen($driver->fakePdo()->executed[1]['params'][1]), 32766);
    }

    public function rejectsBinaryOverTheLimit(): void
    {
        $driver = FakeOracleDriver::make();

        Expect::exception(StatementException::class)
            ->withMessageContaining('Oracle driver binds at most 16383 bytes of binary data, 16384 given.');

        $driver->query('SELECT ? FROM DUAL', [new Parameter(\str_repeat('a', 16384), \PDO::PARAM_LOB)]);
    }

    public function keepsAtMostFiftyStatements(): void
    {
        $driver = FakeOracleDriver::make();

        for ($i = 0; $i < 60; ++$i) {
            $driver->query("SELECT {$i} FROM DUAL");
        }
        $statement = $driver->query('SELECT 59 FROM DUAL')->getPDOStatement();

        Assert::same($driver->cachedStatements(), 50);
        Assert::instanceOf($statement, OracleStatement::class);
        Assert::same($statement, $driver->query('SELECT 59 FROM DUAL')->getPDOStatement());
    }

    public function withoutCacheWrapsEveryStatement(): void
    {
        $driver = FakeOracleDriver::make(queryCache: false);

        $first = $driver->query('SELECT 1 FROM DUAL')->getPDOStatement();

        Assert::instanceOf($first, OracleStatement::class);
        Assert::notSame($first, $driver->query('SELECT 1 FROM DUAL')->getPDOStatement());
        Assert::same($driver->cachedStatements(), 0);
    }

    public function executeReturningReadsTheOutputs(): void
    {
        $pdo = new ReturningPDO(['7', 'x']);
        $driver = FakeOracleDriver::make()->withPdo($pdo);

        $values = $driver->executeReturning('INSERT INTO "t" ("a") VALUES (?) RETURNING "id", "a" INTO ?, ?', ['x'], 2);

        Assert::same($values, ['7', 'x']);
        Assert::same($pdo->executed[0]['params'], [1 => 'x']);
    }

    public function executeReturningIsAWrite(): void
    {
        $driver = FakeOracleDriver::create(new \Cycle\Database\Config\OracleDriverConfig(
            connection: new \Cycle\Database\Config\Oracle\TcpConnectionConfig('FREEPDB1'),
            readonly: true,
        ));

        Expect::exception(ReadonlyConnectionException::class);

        $driver->executeReturning('INSERT INTO "t" VALUES (1) RETURNING "id" INTO ?', [], 1);
    }

    public function executeReturningMapsErrors(): void
    {
        $pdo = new FakePDO();
        $driver = FakeOracleDriver::make()->withPdo($pdo);
        $driver->connect();
        $pdo->willThrow(new \PDOException('SQLSTATE[HY000]: General error: 1 OCIStmtExecute: ORA-00001: unique constraint violated'));

        Expect::exception(StatementException\ConstrainException::class);

        $driver->executeReturning('INSERT INTO "t" VALUES (?) RETURNING "id" INTO ?', [1], 1);
    }

    public function logsReturningStatementsAndSavepoints(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = $level . ' ' . $message;
            }
        };
        $driver = FakeOracleDriver::make(['logInterpolatedQueries' => true])->withPdo(new ReturningPDO(['1']));
        $driver->setLogger($logger);

        $driver->executeReturning('INSERT INTO "t" ("a") VALUES (?) RETURNING "id" INTO ?', ['x'], 1);
        $transactional = FakeOracleDriver::make();
        $transactional->setLogger($logger);
        $transactional->beginTransaction();
        $transactional->beginTransaction();
        $transactional->commitTransaction();

        Assert::contains($logger->messages, "info INSERT INTO \"t\" (\"a\") VALUES ('x') RETURNING \"id\" INTO ?");
        Assert::contains($logger->messages, "info Transaction: release savepoint 'SVP2'");

        $plain = FakeOracleDriver::make()->withPdo(new ReturningPDO(['1']));
        $plain->setLogger($logger);
        $plain->executeReturning('INSERT INTO "t" ("a") VALUES (?) RETURNING "id" INTO ?', ['y'], 1);
        Assert::same(\end($logger->messages), 'info INSERT INTO "t" ("a") VALUES (?) RETURNING "id" INTO ?');
    }

    public function logsAFailedReturningStatement(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = $level . ' ' . $message;
            }
        };
        $pdo = new FakePDO();
        $driver = FakeOracleDriver::make()->withPdo($pdo);
        $driver->connect();
        $driver->setLogger($logger);
        $pdo->willThrow(new \PDOException('ORA-00942: table or view does not exist'));

        try {
            $driver->executeReturning('INSERT INTO "t" VALUES (1) RETURNING "id" INTO ?', [], 1);
        } catch (StatementException) {
        }

        Assert::same($logger->messages, ['info INSERT INTO "t" VALUES (1) RETURNING "id" INTO ?']);
    }

    public function isolationLevelIsMatchedInAnyCase(): void
    {
        $driver = FakeOracleDriver::make();

        $driver->beginTransaction('repeatable read');
        $driver->commitTransaction();
        $driver->beginTransaction('read uncommitted');

        Assert::same(\array_slice($driver->queries(), 1), [
            'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE',
            'SET TRANSACTION ISOLATION LEVEL READ COMMITTED',
        ]);
    }

    public function bindsStringsWithTheirLength(): void
    {
        $statement = \Mockery::mock(\Cycle\Database\Driver\PDOStatementInterface::class);
        $statement->shouldReceive('bindParam')->with(1, 'жж', \PDO::PARAM_STR, 4)->once()->andReturn(true);
        $statement->shouldReceive('bindValue')->with(2, 5, \PDO::PARAM_STR)->once()->andReturn(true);
        $statement->shouldReceive('execute')->once()->andReturn(true);
        $statement->shouldReceive('setFetchMode')->andReturn(true);
        $pdo = \Mockery::mock(\Cycle\Database\Driver\PDOInterface::class);
        $pdo->shouldReceive('exec')->andReturn(0);
        $pdo->shouldReceive('prepare')->andReturn($statement);

        FakeOracleDriver::make()->withPdo($pdo)->query('SELECT ?, ? FROM DUAL', ['жж', 5]);
    }

    public function bindsAScalarBinaryValueAsItsText(): void
    {
        $driver = FakeOracleDriver::make();

        $driver->query('SELECT ? FROM DUAL', [new Parameter(255, \PDO::PARAM_LOB)]);

        Assert::same($driver->fakePdo()->executed[1]['params'], [1 => '323535']);
    }

    public function lastInsertIdReadsTheSequence(): void
    {
        $driver = FakeOracleDriver::make();
        $driver->fakePdo()->willReturn([])->willReturn([['CURRVAL' => '5']]);

        Assert::null($driver->lastInsertID());
        Assert::same($driver->lastInsertID('seq'), '5');
        Assert::same($driver->queries()[1], 'SELECT "seq".CURRVAL FROM DUAL');
    }

    public function isolationLevelFollowsTheTransactionStart(): void
    {
        $driver = FakeOracleDriver::make();
        $database = new Database('default', '', $driver);

        $database->begin(Database::ISOLATION_READ_UNCOMMITTED);
        $database->begin(Database::ISOLATION_SERIALIZABLE);
        $database->commit();
        $database->rollback();
        $database->begin(Database::ISOLATION_REPEATABLE_READ);
        $database->commit();
        $database->begin('read committed');
        $database->commit();

        Assert::same(\array_slice($driver->queries(), 1), [
            'SET TRANSACTION ISOLATION LEVEL READ COMMITTED',
            'SAVEPOINT "SVP2"',
            'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE',
            'SET TRANSACTION ISOLATION LEVEL read committed',
        ]);
    }

    public function rejectedIsolationLevelLeavesNoTransaction(): void
    {
        $driver = FakeOracleDriver::make();
        $driver->connect();
        $driver->fakePdo()->willThrow(new \PDOException('ORA-02179: valid options: ISOLATION LEVEL { SERIALIZABLE | READ COMMITTED }'));

        try {
            $driver->beginTransaction('NO SUCH LEVEL');
            Assert::fail('The failure has to reach the caller.');
        } catch (StatementException $e) {
            Assert::same($e->getQuery(), 'SET TRANSACTION ISOLATION LEVEL NO SUCH LEVEL');
        }

        Assert::same($driver->getTransactionLevel(), 0);
        Assert::false($driver->fakePdo()->inTransaction());
    }

    public function aFailedRollbackDoesNotHideWhyTheTransactionFailed(): void
    {
        $driver = $this->driverWithAFailingRollback();
        $driver->query('SELECT 1 FROM DUAL');

        $this->assertBeginFailsWith($driver, 'ORA-02179: valid options');

        // The connection is dropped, together with the statements prepared on it.
        Assert::same($driver->cachedStatements(), 0);
    }

    public function aFailedRollbackIsLogged(): void
    {
        $driver = $this->driverWithAFailingRollback();
        $driver->setLogger($logger = \Mockery::spy(\Psr\Log\LoggerInterface::class));

        $this->assertBeginFailsWith($driver, 'ORA-02179: valid options');

        $logger->shouldHaveReceived('error')->with('ORA-03114: not connected to ORACLE')->once();
    }

    public function isolationLevelIsSetAgainAfterAReconnect(): void
    {
        $driver = FakeOracleDriver::make();
        $driver->connect();
        $driver->fakePdo()->willThrow(new \PDOException('ORA-03113: end-of-file on communication channel'));

        $driver->beginTransaction(Database::ISOLATION_SERIALIZABLE);

        Assert::same(\array_slice($driver->queries(), 1), [
            'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE',
            'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE',
        ]);
        Assert::same($driver->getTransactionLevel(), 1);
    }

    public function rollbackToASavepoint(): void
    {
        $driver = FakeOracleDriver::make();

        $driver->beginTransaction();
        $driver->beginTransaction();
        $driver->rollbackTransaction();
        $driver->commitTransaction();

        Assert::same(\array_slice($driver->queries(), 1), ['SAVEPOINT "SVP2"', 'ROLLBACK TO SAVEPOINT "SVP2"']);
    }

    public function primaryKeyIsCachedUntilReset(): void
    {
        $driver = FakeOracleDriver::make();
        $pdo = $driver->fakePdo();
        $pdo->willReturn([]) // session
            ->willReturn([['COUNT(*)' => '1']])
            ->willReturn([['COUNT(*)' => '1']])
            ->willReturn([]) // check constraints
            ->willReturn([]) // columns
            ->willReturn([]) // indexes
            ->willReturn([]) // references
            ->willReturn([['COLUMN_NAME' => 'id']]);

        Assert::same($driver->getPrimaryKey('p_', 'users'), 'id');
        $count = \count($driver->queries());
        Assert::same($driver->getPrimaryKey('p_', 'users'), 'id');
        Assert::same(\count($driver->queries()), $count);

        $driver->resetPrimaryKeys();
        $pdo->willReturn([['COUNT(*)' => '0']]);
        Expect::exception(DriverException::class)->withMessage("Unable to fetch table primary key, no such table 'p_users' exists");

        $driver->getPrimaryKey('p_', 'users');
    }

    public function compositePrimaryKeyIsNone(): void
    {
        $driver = FakeOracleDriver::make();
        $driver->fakePdo()->willReturn([])
            ->willReturn([['COUNT(*)' => '1']])
            ->willReturn([['COUNT(*)' => '1']])
            ->willReturn([])
            ->willReturn([])
            ->willReturn([])
            ->willReturn([])
            ->willReturn([['COLUMN_NAME' => 'a'], ['COLUMN_NAME' => 'b']]);

        Assert::null($driver->getPrimaryKey('', 'pairs'));
    }

    public function cursorRequiresATransaction(): void
    {
        $driver = FakeOracleDriver::make();

        Expect::exception(DriverException::class)->withMessage(
            'Oracle cursor requires an active transaction. '
            . 'Wrap the cursor iteration in Database::transaction() or call beginTransaction() before cursor().',
        );

        \iterator_to_array($driver->cursor('SELECT "id" FROM "users"'));
    }

    public function cursorStreamsRowsOfAnUncachedStatement(): void
    {
        $driver = FakeOracleDriver::make();
        $driver->beginTransaction();
        $driver->fakePdo()->willReturn([['id' => '1'], ['id' => '2']]);

        $rows = \iterator_to_array(
            $driver->cursor('SELECT "id" FROM "users" WHERE "id" > ?', [0], mode: StatementInterface::FETCH_NUM),
        );

        Assert::same($rows, [['1'], ['2']]);
        Assert::same(\array_slice($driver->queries(), 1), ['SELECT "id" FROM "users" WHERE "id" > ?']);
        Assert::same($driver->fakePdo()->executed[1]['params'], [1 => 0]);
        Assert::same($driver->cachedStatements(), 0);
    }

    public function cursorDoesNotShareAnOpenResultOfTheSameQuery(): void
    {
        $driver = FakeOracleDriver::make();
        $driver->connect();
        $driver->fakePdo()->willReturn([['id' => '1'], ['id' => '2']])->willReturn([['id' => '9']]);
        $open = $driver->query('SELECT "id" FROM "users"');
        $driver->beginTransaction();

        $rows = \iterator_to_array($driver->cursor('SELECT "id" FROM "users"'));

        Assert::same($rows, [['id' => '9']]);
        Assert::same($open->fetch(), ['id' => '1']);
    }

    public function cursorMapsAFetchError(): void
    {
        $pdo = new ReturningPDO([], [[['id' => '1'], new \PDOException('ORA-01555: snapshot too old')]]);
        $driver = FakeOracleDriver::make()->withPdo($pdo);
        $driver->beginTransaction();
        $rows = [];

        try {
            foreach ($driver->cursor('SELECT "id" FROM "users" WHERE "id" > ?', [0]) as $row) {
                $rows[] = $row;
            }
            Assert::fail('The fetch error is not thrown.');
        } catch (StatementException $e) {
            Assert::same($rows, [['id' => '1']]);
            Assert::same($e->getQuery(), 'SELECT "id" FROM "users" WHERE "id" > 0');
            Assert::instanceOf($e->getPrevious(), \PDOException::class);
        }
    }

    public function cursorLeavesTheStatementCacheAlone(): void
    {
        $driver = FakeOracleDriver::make();
        $cached = $driver->query('SELECT 1 FROM DUAL')->getPDOStatement();
        $driver->beginTransaction();

        \iterator_to_array($driver->cursor('SELECT 2 FROM DUAL'));

        Assert::same($driver->cachedStatements(), 1);
        Assert::same($driver->query('SELECT 1 FROM DUAL')->getPDOStatement(), $cached);
    }

    public function cursorRefusesAStatementThePdoCannotPrepare(): void
    {
        $pdo = \Mockery::mock(\Cycle\Database\Driver\PDOInterface::class);
        $pdo->shouldReceive('exec')->andReturn(0);
        $pdo->shouldReceive('beginTransaction')->andReturn(true);
        $pdo->shouldReceive('prepare')->once()->andReturn(false);
        $driver = FakeOracleDriver::make()->withPdo($pdo);
        $driver->beginTransaction();

        try {
            \iterator_to_array($driver->cursor('SELECT 1 FROM DUAL'));
            Assert::fail('A failed prepare must be thrown.');
        } catch (StatementException $e) {
            Assert::instanceOf($e->getPrevious(), DriverException::class);
            Assert::same($e->getMessage(), 'Unable to prepare the statement.');
        }
        Assert::same($driver->cachedStatements(), 0);
    }

    /**
     * The isolation level is rejected, and the rollback after it finds the connection lost.
     */
    private function driverWithAFailingRollback(): FakeOracleDriver
    {
        $pdo = \Mockery::mock(\Cycle\Database\Driver\PDOInterface::class);
        $pdo->shouldReceive('exec')->andReturn(0);
        $pdo->shouldReceive('beginTransaction')->once()->andReturn(true);
        $pdo->shouldReceive('prepare')->with('SELECT 1 FROM DUAL')
            ->andReturn(\Mockery::mock(\Cycle\Database\Driver\PDOStatementInterface::class)->shouldIgnoreMissing(true));
        $pdo->shouldReceive('prepare')->andThrow(new \PDOException('ORA-02179: valid options'));
        $pdo->shouldReceive('rollBack')->once()->andThrow(new \PDOException('ORA-03114: not connected to ORACLE'));

        return FakeOracleDriver::make()->withPdo($pdo);
    }

    private function assertBeginFailsWith(FakeOracleDriver $driver, string $message): void
    {
        try {
            $driver->beginTransaction('NO SUCH LEVEL');
            Assert::fail('The failure has to reach the caller.');
        } catch (StatementException $e) {
            Assert::same($e->getMessage(), $message);
        }
    }
}
