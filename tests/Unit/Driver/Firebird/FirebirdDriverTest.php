<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Firebird;

use Cycle\Database\Database;
use Cycle\Database\Exception\DriverException;
use Cycle\Database\Exception\ReadonlyConnectionException;
use Cycle\Database\Exception\StatementException;
use Cycle\Database\Exception\StatementException\ConnectionException;
use Cycle\Database\Exception\StatementException\ConstrainException;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\StatementInterface;
use Cycle\Database\Tests\Fixtures\FooBarEnum;
use Cycle\Database\Tests\Unit\Stub\FakeFirebirdDriver;
use Cycle\Database\Tests\Unit\Stub\TransactionLogPDO;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
final class FirebirdDriverTest
{
    public function typeIsFirebird(): void
    {
        Assert::same(FakeFirebirdDriver::make()->getType(), 'Firebird');
    }

    public function bindsResolvedValues(): void
    {
        $driver = FakeFirebirdDriver::make(timezone: 'Europe/Moscow');
        $stringable = new class implements \Stringable {
            public function __toString(): string
            {
                return 'stringable';
            }
        };
        $stream = \fopen('php://memory', 'r+');
        \fwrite($stream, "\0bytes");
        \rewind($stream);

        $driver->query('SELECT ?, ?, ?, ?, ?, ?, ?, ?, ? FROM RDB$DATABASE', [
            true,
            'text',
            42,
            null,
            FooBarEnum::FOO,
            new \DateTimeImmutable('2024-01-02 03:04:05', new \DateTimeZone('UTC')),
            new Parameter("\0blob", \PDO::PARAM_LOB),
            $stream,
            $stringable,
        ]);

        Assert::same($driver->fakePdo()->executed[0]['params'], [
            1 => true,
            2 => 'text',
            3 => 42,
            4 => null,
            5 => 'foo',
            6 => '2024-01-02 06:04:05',
            7 => "\0blob",
            8 => "\0bytes",
            9 => $stringable,
        ]);
    }

    public function bindsNamedParameters(): void
    {
        $driver = FakeFirebirdDriver::make();

        $driver->query('SELECT :a FROM RDB$DATABASE', [':a' => 1]);

        Assert::same($driver->fakePdo()->executed[0]['params'], [':a' => 1]);
    }

    #[DataSet([[1, 2]], 'array')]
    #[DataSet([new \stdClass()], 'object')]
    public function valueThatCannotBeBoundFailsBeforeThePrepare(mixed $value): void
    {
        $driver = FakeFirebirdDriver::make();

        try {
            $driver->query('SELECT ? FROM RDB$DATABASE', [$value]);
            Assert::fail('The value has to be refused.');
        } catch (StatementException $e) {
            Assert::instanceOf($e->getPrevious(), DriverException::class);
        }

        Assert::same($driver->queries(), []);
        Assert::same($driver->cachedStatements(), 0);
    }

    #[DataSet([335544721, ConnectionException::class], 'network error')]
    #[DataSet([335544741, ConnectionException::class], 'connection lost')]
    #[DataSet([335544856, ConnectionException::class], 'connection shutdown')]
    #[DataSet([335544665, ConstrainException::class], 'unique key')]
    #[DataSet([335544466, ConstrainException::class], 'foreign key')]
    #[DataSet([335544347, ConstrainException::class], 'validation')]
    #[DataSet([335544349, ConstrainException::class], 'duplicate value')]
    #[DataSet([335544558, ConstrainException::class], 'check')]
    #[DataSet([335544569, StatementException::class], 'syntax error')]
    public function mapsTheErrorCode(int $code, string $class): void
    {
        $exception = new \PDOException('error');
        $exception->errorInfo = ['HY000', $code, 'error'];

        $this->assertMapped($exception, $class);
    }

    #[DataSet(['SQLSTATE[08006] [335544721] Unable to complete network request', ConnectionException::class])]
    #[DataSet(['SQLSTATE[HY000]: General error: [335544741] connection lost to database', ConnectionException::class])]
    #[DataSet(['SQLSTATE[08003]: Connection does not exist: -901', ConnectionException::class])]
    #[DataSet(['SQLSTATE[23000]: Integrity constraint violation: -803', ConstrainException::class])]
    #[DataSet(['SQLSTATE[HY000]: General error: [335544665] violation of PRIMARY or UNIQUE KEY', ConstrainException::class])]
    #[DataSet(['SQLSTATE[42000]: Syntax error: -104 Token unknown', StatementException::class])]
    #[DataSet(['no code at all', StatementException::class])]
    public function mapsTheMessage(string $message, string $class): void
    {
        $this->assertMapped(new \Exception($message), $class);
    }

    public function negativeErrorCodeIsNotAnIscCode(): void
    {
        $exception = new \PDOException('SQLSTATE[HY000]: -902 [335544741] connection lost');
        $exception->errorInfo = ['HY000', -902, 'error'];

        $this->assertMapped($exception, ConnectionException::class);
    }

    public function lastInsertIdReadsAGeneratorOnly(): void
    {
        $driver = FakeFirebirdDriver::make();
        $driver->fakePdo()->willReturn([[7]]);

        Assert::null($driver->lastInsertID());
        Assert::same($driver->lastInsertID('seq'), 7);
        Assert::same($driver->queries(), ['SELECT GEN_ID("seq", 0) FROM RDB$DATABASE']);
    }

    public function unknownIsolationLevelIsRefused(): void
    {
        $driver = FakeFirebirdDriver::make();

        Expect::exception(StatementException::class);
        $driver->beginTransaction('CHAOS');
    }

    public function releasingTablesCommitsTheAutocommitTransaction(): void
    {
        $driver = FakeFirebirdDriver::make();
        $driver->query('SELECT 1 FROM RDB$DATABASE');
        $driver->fakePdo()->setAttribute(\PDO::ATTR_AUTOCOMMIT, true);

        $driver->releaseTables();

        Assert::same($driver->cachedStatements(), 0);
        Assert::true($driver->fakePdo()->getAttribute(\PDO::ATTR_AUTOCOMMIT));
    }

    public function releasingTablesKeepsAnOpenTransaction(): void
    {
        $driver = FakeFirebirdDriver::make();
        $driver->beginTransaction();
        $driver->fakePdo()->setAttribute(\PDO::ATTR_AUTOCOMMIT, 'untouched');

        $driver->releaseTables();

        Assert::same($driver->fakePdo()->getAttribute(\PDO::ATTR_AUTOCOMMIT), 'untouched');
    }

    public function releasingTablesOfADisconnectedDriverConnectsNothing(): void
    {
        $driver = FakeFirebirdDriver::make();

        $driver->releaseTables();

        Assert::false($driver->isConnected());
    }

    #[DataSet(['CREATE TABLE "t" ("id" INTEGER)'])]
    #[DataSet(["  alter table \"t\" add \"x\" integer"])]
    #[DataSet(['DROP VIEW "v"'])]
    #[DataSet(['RECREATE PROCEDURE "p" AS BEGIN END'])]
    #[DataSet(['COMMENT ON TABLE "t" IS NULL'])]
    #[DataSet(['GRANT SELECT ON "t" TO PUBLIC'])]
    #[DataSet(['REVOKE SELECT ON "t" FROM PUBLIC'])]
    #[DataSet(['SET GENERATOR "g" TO 5'])]
    #[DataSet(['SET STATISTICS INDEX "i"'])]
    #[DataSet(["/* why */ DROP TABLE \"t\""])]
    #[DataSet(["-- why\n  /* and */\nDROP TABLE \"t\""])]
    public function ddlOutsideATransactionRunsInOneOfItsOwn(string $ddl): void
    {
        [$driver, $pdo] = self::logged();

        $driver->execute($ddl);

        Assert::same($pdo->log, ['BEGIN', $ddl, 'COMMIT']);
        Assert::same($driver->getTransactionLevel(), 0);
    }

    #[DataSet(['INSERT INTO "t" VALUES (1)'])]
    #[DataSet(['UPDATE "created" SET "a" = 1'])]
    #[DataSet(['DELETE FROM "t"'])]
    #[DataSet(['SET TIME ZONE \'UTC\''])]
    #[DataSet(['ALTER SESSION RESET'])]
    #[DataSet(['/* DROP TABLE t */ SELECT 1 FROM RDB$DATABASE'])]
    public function otherStatementsRunInAutocommit(string $sql): void
    {
        [$driver, $pdo] = self::logged();

        $driver->execute($sql);

        Assert::same($pdo->log, [$sql]);
    }

    public function indentedStatementsAreClassifiedWithoutBacktracking(): void
    {
        [$driver, $pdo] = self::logged();
        $indent = \str_repeat(" \n", 5000);

        $driver->execute($indent . 'DROP TABLE "t"');
        $driver->execute($indent . 'UPDATE "t" SET "a" = 1');

        Assert::same($pdo->log, [
            'BEGIN',
            $indent . 'DROP TABLE "t"',
            'COMMIT',
            $indent . 'UPDATE "t" SET "a" = 1',
        ]);
        // The last match is the one that fails, not the DDL one that succeeds early.
        Assert::same(\preg_last_error(), \PREG_NO_ERROR);
    }

    public function ddlInsideATransactionJoinsIt(): void
    {
        [$driver, $pdo] = self::logged();

        $driver->beginTransaction();
        $driver->execute('DROP TABLE "t"');

        Assert::same($pdo->log, ['BEGIN', 'DROP TABLE "t"']);
        Assert::same($driver->getTransactionLevel(), 1);
    }

    public function ddlOnAReadonlyConnectionIsRefusedBeforeTheTransaction(): void
    {
        $driver = FakeFirebirdDriver::create(new \Cycle\Database\Config\FirebirdDriverConfig(
            connection: new \Cycle\Database\Config\Firebird\TcpConnectionConfig('x'),
            readonly: true,
        ));
        $pdo = new TransactionLogPDO();
        $driver->fake = $pdo;

        try {
            $driver->execute('DROP TABLE "t"');
            Assert::fail('A readonly connection runs no DDL.');
        } catch (ReadonlyConnectionException) {
        }

        Assert::same($pdo->log, []);
    }

    public function failedRollbackKeepsTheErrorOfTheStatement(): void
    {
        [$driver, $pdo] = self::logged();
        $pdo->fake->willThrow(new \PDOException('SQLSTATE[42000]: the statement failed'));
        $pdo->failRollBack = new \PDOException('SQLSTATE[08003]: the rollback failed');

        try {
            $driver->execute('DROP TABLE "t"');
            Assert::fail('The DDL has to fail.');
        } catch (StatementException $e) {
            Assert::string($e->getMessage())->contains('the statement failed');
        }
    }

    public function failedRollbackKeepsTheErrorOfTheCommit(): void
    {
        [$driver, $pdo] = self::logged();
        $pdo->failCommit = new \PDOException('SQLSTATE[42000]: the commit failed');
        $pdo->failRollBack = new \PDOException('SQLSTATE[08003]: the rollback failed');

        try {
            $driver->execute('DROP TABLE "t"');
            Assert::fail('The commit has to fail.');
        } catch (StatementException $e) {
            Assert::string($e->getMessage())->contains('the commit failed');
        }
    }

    public function failedDdlIsRolledBack(): void
    {
        [$driver, $pdo] = self::logged();
        $pdo->fake->willThrow(new \PDOException('SQLSTATE[42000]: -607 unsuccessful metadata update'));

        try {
            $driver->execute('DROP TABLE "t"');
            Assert::fail('The DDL has to fail.');
        } catch (StatementException) {
        }

        Assert::same($pdo->log, ['BEGIN', 'DROP TABLE "t"', 'ROLLBACK']);
        Assert::same($driver->getTransactionLevel(), 0);
        Assert::false($pdo->inTransaction());
    }

    public function failedCommitIsRolledBack(): void
    {
        [$driver, $pdo] = self::logged();
        $pdo->failCommit = new \PDOException('SQLSTATE[42000]: -607 cannot delete Function f there are 1 dependencies');

        try {
            $driver->execute('DROP FUNCTION "f"');
            Assert::fail('The commit has to fail.');
        } catch (StatementException) {
        }

        Assert::same($pdo->log, ['BEGIN', 'DROP FUNCTION "f"', 'COMMIT', 'ROLLBACK']);
        Assert::same($driver->getTransactionLevel(), 0);
        Assert::false($pdo->inTransaction());

        // The connection takes the next transaction.
        $driver->execute('DROP FUNCTION "g"');
        Assert::same(\array_slice($pdo->log, -3), ['BEGIN', 'DROP FUNCTION "g"', 'COMMIT']);
    }

    public function failedCommitOfASavepointKeepsTheTransaction(): void
    {
        [$driver, $pdo] = self::logged();
        $driver->beginTransaction();
        $driver->beginTransaction();
        $pdo->fake->willThrow(new \PDOException('SQLSTATE[HY000]: release failed'));

        try {
            $driver->commitTransaction();
            Assert::fail('Releasing the savepoint has to fail.');
        } catch (StatementException) {
        }

        Assert::true($pdo->inTransaction());
        Assert::false(\in_array('ROLLBACK', $pdo->log, true));
    }

    public function primaryKeyOfAMissingTableIsAnError(): void
    {
        $driver = FakeFirebirdDriver::make();
        $driver->fakePdo()->willReturn([[0]]);

        Expect::exception(DriverException::class);
        $driver->getPrimaryKey('', 'missing');
    }

    public function insertIsRefusedOnAReadonlyConnection(): void
    {
        $driver = FakeFirebirdDriver::create(new \Cycle\Database\Config\FirebirdDriverConfig(
            connection: new \Cycle\Database\Config\Firebird\TcpConnectionConfig('x'),
            readonly: true,
        ));

        Expect::exception(ReadonlyConnectionException::class);
        (new Database('default', '', $driver))->insert('t')->values(['a' => 1])->run();
    }

    public function transactionBoundariesCloseTheCachedCursors(): void
    {
        $driver = FakeFirebirdDriver::make();

        $driver->fakePdo()->willReturn([['n' => 1], ['n' => 2]]);
        $outside = $driver->query('SELECT "n" FROM "t"');
        $driver->beginTransaction();
        Assert::false($outside->fetch());

        $driver->fakePdo()->willReturn([['n' => 1], ['n' => 2]]);
        $inside = $driver->query('SELECT "n" FROM "t"');
        $driver->beginTransaction();
        $driver->commitTransaction();
        Assert::same($inside->fetch(), ['n' => 1], 'A savepoint keeps the cursors.');
        $driver->commitTransaction();
        Assert::false($inside->fetch());

        $driver->beginTransaction();
        $driver->fakePdo()->willReturn([['n' => 1]]);
        $rolledBack = $driver->query('SELECT "n" FROM "t"');
        $driver->rollbackTransaction();
        Assert::false($rolledBack->fetch());
    }

    public function streamBoundTwiceGivesItsContentsTwice(): void
    {
        $driver = FakeFirebirdDriver::make();
        $stream = \fopen('php://memory', 'r+');
        \fwrite($stream, 'bytes');
        \rewind($stream);

        $driver->query('SELECT ?, ? FROM RDB$DATABASE', [$stream, $stream]);

        Assert::same($driver->fakePdo()->executed[0]['params'], [1 => 'bytes', 2 => 'bytes']);
    }

    public function failedSavepointOfAMultiRowInsertKeepsTheOuterTransaction(): void
    {
        $driver = FakeFirebirdDriver::make();
        $db = new Database('default', '', $driver);
        $driver->beginTransaction();
        $driver->failSavepointRelease = true;

        try {
            $db->insert('t')->values([['a' => 1], ['a' => 2]])->run();
            Assert::fail('The savepoint release fails.');
        } catch (\RuntimeException $e) {
            Assert::same($e->getMessage(), 'release failed');
        }

        Assert::same($driver->getTransactionLevel(), 1);
        Assert::true($driver->fakePdo()->inTransaction());
    }

    public function failedRowRollsBackTheSavepointOfAMultiRowInsert(): void
    {
        $driver = FakeFirebirdDriver::make();
        $db = new Database('default', '', $driver);
        $driver->beginTransaction();
        // SAVEPOINT, the first row, then the second one fails.
        $driver->fakePdo()->willReturn([])->willReturn([['a' => 1]])->willThrow(new \PDOException('SQLSTATE[42000]: boom'));

        try {
            $db->insert('t')->values([['a' => 1], ['a' => 2]])->returning('a')->run();
            Assert::fail('The second row fails.');
        } catch (StatementException) {
        }

        Assert::same($driver->getTransactionLevel(), 1);
        Assert::same(\array_slice($driver->queries(), -1), ['ROLLBACK TO SAVEPOINT "SVP2"']);
    }

    public function primaryKeyIsReadOnceFromTheSchema(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->routedPdo()
            ->on('COUNT(*) FROM "RDB$RELATIONS"', [[1]])
            ->on('"RDB$CONSTRAINT_TYPE" = \'PRIMARY KEY\'', [['column' => 'id']]);

        Assert::same($driver->getPrimaryKey('p_', 'users'), 'id');
        Assert::same($driver->routedPdo()->executed[0]['params'], [1 => ['p_users', \PDO::PARAM_STR]]);

        $count = \count($driver->routedPdo()->executed);
        Assert::same($driver->getPrimaryKey('p_', 'users'), 'id');
        Assert::same(\count($driver->routedPdo()->executed), $count, 'The key is cached.');

        $driver->resetPrimaryKeys();
        $driver->getPrimaryKey('p_', 'users');
        Assert::true(\count($driver->routedPdo()->executed) > $count);
    }

    public function compositePrimaryKeyIsNoSingleKey(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->routedPdo()
            ->on('COUNT(*) FROM "RDB$RELATIONS"', [[1]])
            ->on('"RDB$CONSTRAINT_TYPE" = \'PRIMARY KEY\'', [['column' => 'a'], ['column' => 'b']]);

        Assert::null($driver->getPrimaryKey('', 'pairs'));
    }

    public function primaryKeyOfAnUnknownTableIsAnError(): void
    {
        $driver = FakeFirebirdDriver::routed();

        try {
            $driver->getPrimaryKey('p_', 'users');
            Assert::fail('The table does not exist.');
        } catch (DriverException $e) {
            Assert::same($e->getMessage(), "Unable to fetch table primary key, no such table 'p_users' exists");
        }
    }

    public function disconnectEndsTheTransactionLevel(): void
    {
        $driver = FakeFirebirdDriver::make();
        $driver->beginTransaction();

        $driver->disconnect();

        Assert::same($driver->getTransactionLevel(), 0);
        Assert::false($driver->isConnected());
    }

    public function releasingTablesSwitchesAutocommitOffAndOn(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->connect();

        $driver->releaseTables();

        Assert::same($driver->routedPdo()->attributesSet, [[\PDO::ATTR_AUTOCOMMIT, false], [\PDO::ATTR_AUTOCOMMIT, true]]);
    }

    public function releasingTablesInATransactionSwitchesNothing(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->beginTransaction();

        $driver->releaseTables();

        Assert::same($driver->routedPdo()->attributesSet, []);
    }

    public function rolledBackSavepointKeepsTheCursors(): void
    {
        $driver = FakeFirebirdDriver::make();
        $driver->beginTransaction();
        $driver->fakePdo()->willReturn([['n' => 1], ['n' => 2]]);
        $inside = $driver->query('SELECT "n" FROM "t"');

        $driver->beginTransaction();
        $driver->rollbackTransaction();

        Assert::same($inside->fetch(), ['n' => 1]);
    }

    public function valuesAreBoundWithTheirTypes(): void
    {
        $driver = FakeFirebirdDriver::routed();

        $driver->query('SELECT ?, ?, ?, ?, ?, ? FROM RDB$DATABASE', [
            true,
            null,
            42,
            'text',
            new Parameter('bytes', \PDO::PARAM_LOB),
            new Parameter(null, \PDO::PARAM_LOB),
        ]);

        Assert::same($driver->routedPdo()->executed[0]['params'], [
            1 => [true, \PDO::PARAM_BOOL],
            2 => [null, \PDO::PARAM_NULL],
            3 => [42, \PDO::PARAM_STR],
            4 => ['text', \PDO::PARAM_STR],
            5 => ['bytes', \PDO::PARAM_STR],
            6 => [null, \PDO::PARAM_NULL],
        ]);
    }

    public function zeroErrorCodeIsNoIscCode(): void
    {
        $exception = new \PDOException('SQLSTATE[HY000] [335544721] Unable to complete network request');
        $exception->errorInfo = ['HY000', 0, 'error'];

        $this->assertMapped($exception, ConnectionException::class);
    }

    public function unknownIsolationLevelIsNamed(): void
    {
        $driver = FakeFirebirdDriver::make();

        try {
            $driver->beginTransaction('chaos');
            Assert::fail('Firebird has no such level.');
        } catch (StatementException $e) {
            Assert::instanceOf($e->getPrevious(), DriverException::class);
            Assert::same($e->getPrevious()->getMessage(), "Firebird does not support the isolation level 'chaos'.");
        }
    }

    public function datetimeWithMicrosecondsKeepsFourDigits(): void
    {
        $driver = FakeFirebirdDriver::make(options: ['withDatetimeMicroseconds' => true]);

        $driver->query('SELECT ? FROM RDB$DATABASE', [
            new \DateTimeImmutable('2024-01-02 03:04:05.123456', new \DateTimeZone('UTC')),
        ]);

        Assert::same($driver->fakePdo()->executed[0]['params'], [1 => '2024-01-02 03:04:05.1234']);
    }

    public function cursorRequiresATransaction(): void
    {
        $driver = FakeFirebirdDriver::routed();

        Expect::exception(DriverException::class)->withMessage(
            'Firebird cursor requires an active transaction. '
            . 'Wrap the cursor iteration in Database::transaction() or call beginTransaction() before cursor().',
        );

        \iterator_to_array($driver->cursor('SELECT "n" FROM "t"'));
    }

    public function cursorReadsAStatementOfItsOwnAndClosesIt(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->routedPdo()->on('FROM "t"', [['n' => 1], ['n' => 2]]);
        $driver->beginTransaction();

        $rows = \iterator_to_array($driver->cursor('SELECT "n" FROM "t" WHERE "n" > ?', [0]), false);

        Assert::same($rows, [['n' => 1], ['n' => 2]]);
        Assert::same($driver->routedPdo()->executed[0]['params'][1][0], 0);
        Assert::same($driver->cachedStatements(), 0);
        Assert::same($driver->routedPdo()->prepared[0]->closed, 1);

        $driver->query('SELECT "n" FROM "t" WHERE "n" > ?', [0]);
        Assert::same($driver->cachedStatements(), 1, 'Only the cursor bypasses the cache.');
    }

    public function cursorLeftEarlyIsClosed(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->routedPdo()->on('FROM "t"', [['n' => 1], ['n' => 2]]);
        $driver->beginTransaction();

        foreach ($driver->cursor('SELECT "n" FROM "t"', mode: StatementInterface::FETCH_NUM) as $row) {
            Assert::same($row, [1]);
            break;
        }

        Assert::same($driver->routedPdo()->prepared[0]->closed, 1);
    }

    public function cursorThatFailsToPrepareKeepsTheCache(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->beginTransaction();

        try {
            \iterator_to_array($driver->cursor('SELECT "n" FROM "t" WHERE "n" = ?', [new \stdClass()]));
            Assert::fail('An object cannot be bound.');
        } catch (StatementException) {
        }

        $driver->query('SELECT "n" FROM "t"');
        Assert::same($driver->cachedStatements(), 1);
    }

    public function cursorRefusesAStatementThePdoCannotPrepare(): void
    {
        $pdo = \Mockery::mock(\Cycle\Database\Driver\PDOInterface::class);
        $pdo->shouldReceive('beginTransaction')->andReturn(true);
        $pdo->shouldReceive('prepare')->once()->andReturn(false);
        $driver = FakeFirebirdDriver::make();
        $driver->fake = $pdo;
        $driver->beginTransaction();

        try {
            \iterator_to_array($driver->cursor('SELECT 1 FROM RDB$DATABASE'));
            Assert::fail('A failed prepare must be thrown.');
        } catch (StatementException $e) {
            Assert::instanceOf($e->getPrevious(), DriverException::class);
            Assert::same($e->getMessage(), 'Unable to prepare the statement.');
        }
    }

    public function fetchErrorOfACursorIsMappedAfterTheRowsBeforeIt(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $error = new \PDOException('SQLSTATE[23000]: violation');
        $driver->routedPdo()->on('FROM "t"', [['n' => 1], $error]);
        $driver->beginTransaction();

        $rows = [];
        try {
            foreach ($driver->cursor('SELECT "n" FROM "t" WHERE "n" > ?', [0]) as $row) {
                $rows[] = $row;
            }
            Assert::fail('The second fetch fails.');
        } catch (ConstrainException $e) {
            Assert::same($e->getPrevious(), $error);
            Assert::same($e->getQuery(), 'SELECT "n" FROM "t" WHERE "n" > 0');
        }

        Assert::same($rows, [['n' => 1]]);
        Assert::same($driver->routedPdo()->prepared[0]->closed, 1);
    }

    /**
     * @return array{FakeFirebirdDriver, TransactionLogPDO}
     */
    private static function logged(): array
    {
        $driver = FakeFirebirdDriver::make();
        $pdo = new TransactionLogPDO();
        $driver->fake = $pdo;

        return [$driver, $pdo];
    }

    private function assertMapped(\Throwable $exception, string $class): void
    {
        $driver = FakeFirebirdDriver::make();
        // Inside a transaction a connection error is not retried.
        $driver->beginTransaction();
        $driver->fakePdo()->willThrow($exception);

        try {
            $driver->query('SELECT 1 FROM RDB$DATABASE');
            Assert::fail('The statement has to fail.');
        } catch (StatementException $e) {
            Assert::same($e::class, $class);
        }
    }
}
