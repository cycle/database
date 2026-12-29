<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Common\Connection;

use Cycle\Database\Database;
use Cycle\Database\Exception\StatementException\ConnectionException;
use Cycle\Testing\Database\Attribute\ExceptDriver;
use Cycle\Testing\Database\Driver;
use Cycle\Testing\Database\Mock\WrapDriverInterface;
use Testo\Assert;
use Testo\Test;

#[ExceptDriver(Driver::SQLite)]
class TransactionDisconnectingTest extends BaseConnectionTest
{
    #[Test]
    public function testReconnectionOnBeginTransaction(): void
    {
        $driver = $this->wrapDriver();

        // Without transaction commit try to begin inner transaction and imitate reconnect
        $driver->exceptionOnTransactionBegin = 1;
        $driver->beginTransaction();
        // Driver has reconnected
        Assert::same($driver->disconnectCalls, 1);
        // Transaction level is 1
        Assert::same($driver->getTransactionLevel(), 1);
        // There should be 0 saved records because previous transaction has been broken
        Assert::same($this->database->table->count(), 0);
        $this->database->table->insertOne(['name' => 'Anton2', 'value' => 234]);
        Assert::same($driver->getTransactionLevel(), 1);

        $this->database->commit();
        Assert::same($driver->getTransactionLevel(), 0);
    }

    #[Test]
    public function testFailedReconnectionOnBeginTransactionLeavesNoTransaction(): void
    {
        $driver = $this->wrapDriver();
        $driver->exceptionOnTransactionBegin = 2;

        try {
            $driver->beginTransaction();
            Assert::fail('The second failure has to reach the caller.');
        } catch (ConnectionException) {
        }

        // Both lost connections are dropped, so none is used again.
        Assert::same($driver->disconnectCalls, 2);
        Assert::same($driver->getTransactionLevel(), 0);
    }

    #[Test]
    public function testBeginTransactionWithoutReconnectFailsAtOnce(): void
    {
        $driver = $this->db(driverConfig: ['reconnect' => false])->getDriver();
        \assert($driver instanceof WrapDriverInterface);
        $driver->exceptionOnTransactionBegin = 1;

        try {
            $driver->beginTransaction();
            Assert::fail('The failure has to reach the caller.');
        } catch (ConnectionException) {
        }

        // No retry, but the lost connection is not used again.
        Assert::same($driver->disconnectCalls, 1);
        Assert::same($driver->getTransactionLevel(), 0);
    }

    /**
     * SQLite runs no statement to set the isolation level, and Firebird sets it as a connection attribute.
     */
    #[Test]
    #[ExceptDriver(Driver::SQLite, Driver::Firebird)]
    public function testReconnectionOnBeginTransactionKeepsTheIsolationLevel(): void
    {
        $driver = $this->wrapDriver();
        $reconnected = false;
        $driver->setQueryCallback(
            static function (\PDOStatement $statement, ?array $params) use ($driver, &$reconnected): bool {
                if ($statement->queryString === 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE') {
                    $reconnected = $driver->disconnectCalls === 1;
                }

                return $statement->execute($params);
            },
        );
        $driver->exceptionOnTransactionBegin = 1;

        $driver->beginTransaction(Database::ISOLATION_SERIALIZABLE);

        Assert::true($reconnected, 'The level has to be set on the new connection.');
        Assert::same($driver->getTransactionLevel(), 1);
        $driver->rollbackTransaction();
    }

    #[Test]
    #[ExceptDriver(Driver::SQLite, Driver::Firebird)]
    public function testReconnectionOnSettingTheIsolationLevel(): void
    {
        $driver = $this->wrapDriver();
        $attempts = 0;
        $driver->setQueryCallback(
            static function (\PDOStatement $statement, ?array $params) use (&$attempts): bool {
                if ($statement->queryString === 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' && ++$attempts === 1) {
                    throw new ConnectionException(new \Exception(), $statement->queryString);
                }

                return $statement->execute($params);
            },
        );

        $driver->beginTransaction(Database::ISOLATION_SERIALIZABLE);

        Assert::same($driver->disconnectCalls, 1);
        Assert::same($attempts, 2);
        Assert::same($driver->getTransactionLevel(), 1);
        $driver->rollbackTransaction();
    }

    #[Test]
    #[ExceptDriver(Driver::SQLite, Driver::Firebird)]
    public function testFailedReconnectionOnSettingTheIsolationLevelLeavesNoTransaction(): void
    {
        $driver = $this->wrapDriver();
        $driver->setQueryCallback(
            static function (\PDOStatement $statement, ?array $params): bool {
                if (\str_starts_with($statement->queryString, 'SET TRANSACTION')) {
                    throw new ConnectionException(new \Exception(), $statement->queryString);
                }

                return $statement->execute($params);
            },
        );

        try {
            $driver->beginTransaction(Database::ISOLATION_SERIALIZABLE);
            Assert::fail('The second failure has to reach the caller.');
        } catch (ConnectionException) {
        }

        // Both lost connections are dropped.
        Assert::same($driver->disconnectCalls, 2);
        // The next transaction is a real one.
        $driver->beginTransaction();
        $this->database->table->insertOne(['name' => 'Anton', 'value' => 123]);
        $driver->rollbackTransaction();
        Assert::same($this->database->table->count(), 0);
        Assert::same($driver->getTransactionLevel(), 0);
    }
}
