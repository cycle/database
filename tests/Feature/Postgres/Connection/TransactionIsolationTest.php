<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Postgres\Connection;

use Cycle\Database\Database;
use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Exception\StatementException\ConnectionException;
use Cycle\Testing\Database\Attribute\WrapDriver;
use Cycle\Testing\Database\DatabaseTestCase;
use Cycle\Testing\Database\Mock\WrapDriverInterface;
use Testo\Assert;
use Testo\Test;

#[Test]
#[WrapDriver]
final class TransactionIsolationTest extends DatabaseTestCase
{
    public function aReconnectKeepsTheLevel(): void
    {
        $driver = $this->database->getDriver();
        $pid = $this->pid($driver);
        $this->terminate($pid);

        $driver->beginTransaction(Database::ISOLATION_SERIALIZABLE);

        Assert::same($driver->query('SHOW transaction_isolation')->fetchColumn(), 'serializable');
        Assert::notSame($this->pid($driver), $pid);
        $driver->rollbackTransaction();
    }

    public function aReadonlyConnectionTakesTheLevel(): void
    {
        $driver = $this->db(driverConfig: ['readonly' => true])->getDriver();

        $driver->beginTransaction(Database::ISOLATION_SERIALIZABLE);

        Assert::same($driver->query('SHOW transaction_isolation')->fetchColumn(), 'serializable');
        $driver->rollbackTransaction();
    }

    public function aConnectionLostBeforeTheLevelIsSetIsNotUsedAgain(): void
    {
        $driver = $this->db(driverConfig: ['reconnect' => false])->getDriver();
        \assert($driver instanceof WrapDriverInterface);
        $pid = $this->pid($driver);
        $driver->setQueryCallback(function (\PDOStatement $statement, ?array $params) use ($pid): bool {
            \str_starts_with($statement->queryString, 'SET TRANSACTION') and $this->terminate($pid);

            return $statement->execute($params);
        });

        try {
            $driver->beginTransaction(Database::ISOLATION_SERIALIZABLE);
            Assert::fail('The failure has to reach the caller.');
        } catch (ConnectionException) {
        }

        Assert::true($driver->beginTransaction());
        Assert::notSame($this->pid($driver), $pid);
        $driver->rollbackTransaction();
    }

    public function aConnectionLostAtBeginIsNotUsedAgain(): void
    {
        $driver = $this->db(driverConfig: ['reconnect' => false])->getDriver();
        $pid = $this->pid($driver);
        $this->terminate($pid);

        try {
            $driver->beginTransaction();
            Assert::fail('The failure has to reach the caller.');
        } catch (ConnectionException) {
        }

        Assert::true($driver->beginTransaction());
        Assert::notSame($this->pid($driver), $pid);
        $driver->rollbackTransaction();
    }

    private function pid(DriverInterface $driver): int
    {
        return (int) $driver->query('SELECT pg_backend_pid()')->fetchColumn();
    }

    /**
     * Drop a connection on the server side and wait until it is gone.
     */
    private function terminate(int $pid): void
    {
        $other = $this->db(driverConfig: ['queryCache' => false])->getDriver();
        Assert::true($other->query("SELECT pg_terminate_backend({$pid}, 5000)")->fetchColumn());
    }
}
