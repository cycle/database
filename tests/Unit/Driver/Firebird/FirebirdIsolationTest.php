<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Firebird;

use Cycle\Database\Database;
use Cycle\Database\Tests\Unit\Stub\FakeFirebirdDriver;
use Psr\Log\AbstractLogger;
use Testo\Assert;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataSet;
use Testo\Test;

/**
 * The isolation level is a `Pdo\Firebird` attribute, which PHP has from 8.4 on.
 */
#[Test]
final class FirebirdIsolationTest
{
    #[DataSet([Database::ISOLATION_READ_UNCOMMITTED, 'READ_COMMITTED'])]
    #[DataSet([Database::ISOLATION_READ_COMMITTED, 'READ_COMMITTED'])]
    #[DataSet([Database::ISOLATION_REPEATABLE_READ, 'REPEATABLE_READ'])]
    #[DataSet(['serializable', 'SERIALIZABLE'])]
    public function isolationLevelIsAnAttributeSetBeforeBegin(string $level, string $attribute): void
    {
        self::requirePdoFirebird();
        $driver = FakeFirebirdDriver::make();
        $driver->fakePdo()->setAttribute(\Pdo\Firebird::TRANSACTION_ISOLATION_LEVEL, \Pdo\Firebird::REPEATABLE_READ);

        $driver->beginTransaction($level);
        Assert::same(
            $driver->fakePdo()->getAttribute(\Pdo\Firebird::TRANSACTION_ISOLATION_LEVEL),
            \constant(\Pdo\Firebird::class . '::' . $attribute),
        );
        Assert::true($driver->fakePdo()->inTransaction());
        $driver->commitTransaction();

        // The next transaction without a level gets the default back.
        $driver->beginTransaction();
        Assert::same(
            $driver->fakePdo()->getAttribute(\Pdo\Firebird::TRANSACTION_ISOLATION_LEVEL),
            \Pdo\Firebird::REPEATABLE_READ,
        );
        $driver->rollbackTransaction();
    }

    public function nestedTransactionKeepsTheLevel(): void
    {
        self::requirePdoFirebird();
        $driver = FakeFirebirdDriver::make();
        $driver->fakePdo()->setAttribute(\Pdo\Firebird::TRANSACTION_ISOLATION_LEVEL, \Pdo\Firebird::REPEATABLE_READ);

        $driver->beginTransaction(Database::ISOLATION_SERIALIZABLE);
        $driver->beginTransaction();

        Assert::same(
            $driver->fakePdo()->getAttribute(\Pdo\Firebird::TRANSACTION_ISOLATION_LEVEL),
            \Pdo\Firebird::SERIALIZABLE,
        );
        Assert::same($driver->queries(), ['SAVEPOINT "SVP2"']);
    }

    public function newConnectionStartsWithTheDefaultLevel(): void
    {
        self::requirePdoFirebird();
        $driver = FakeFirebirdDriver::make();
        $driver->beginTransaction(Database::ISOLATION_SERIALIZABLE);
        $driver->rollbackTransaction();
        $driver->disconnect();

        $driver->fakePdo()->setAttribute(\Pdo\Firebird::TRANSACTION_ISOLATION_LEVEL, \Pdo\Firebird::READ_COMMITTED);
        $driver->beginTransaction();

        Assert::same(
            $driver->fakePdo()->getAttribute(\Pdo\Firebird::TRANSACTION_ISOLATION_LEVEL),
            \Pdo\Firebird::READ_COMMITTED,
        );
    }

    public function defaultLevelIsTheOneBeforeTheFirstChange(): void
    {
        self::requirePdoFirebird();
        $driver = FakeFirebirdDriver::make();
        $driver->fakePdo()->setAttribute(\Pdo\Firebird::TRANSACTION_ISOLATION_LEVEL, \Pdo\Firebird::REPEATABLE_READ);

        $driver->beginTransaction(Database::ISOLATION_SERIALIZABLE);
        $driver->commitTransaction();
        $driver->beginTransaction(Database::ISOLATION_READ_COMMITTED);
        $driver->commitTransaction();
        $driver->beginTransaction();

        Assert::same(
            $driver->fakePdo()->getAttribute(\Pdo\Firebird::TRANSACTION_ISOLATION_LEVEL),
            \Pdo\Firebird::REPEATABLE_READ,
        );
    }

    public function levelIsLogged(): void
    {
        self::requirePdoFirebird();
        $driver = FakeFirebirdDriver::make();
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $driver->setLogger($logger);

        $driver->beginTransaction(Database::ISOLATION_SERIALIZABLE);

        Assert::true(\in_array("Transaction isolation level 'SERIALIZABLE'", $logger->messages, true));
    }

    private static function requirePdoFirebird(): void
    {
        \class_exists(\Pdo\Firebird::class) or throw new SkipTest('Pdo\Firebird needs PHP 8.4+.');
    }
}
