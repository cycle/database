<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Query;

use Cycle\Database\Database;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;

/**
 * Oracle has READ COMMITTED and SERIALIZABLE only; the other levels are raised to the next one.
 */
#[Test]
final class TransactionIsolationTest extends DatabaseTestCase
{
    /**
     * A row another connection commits in the middle of the transaction is seen under READ COMMITTED
     * and hidden under SERIALIZABLE.
     */
    #[DataSet([Database::ISOLATION_READ_UNCOMMITTED, 1])]
    #[DataSet([Database::ISOLATION_READ_COMMITTED, 1])]
    #[DataSet([Database::ISOLATION_REPEATABLE_READ, 0])]
    #[DataSet([Database::ISOLATION_SERIALIZABLE, 0])]
    public function setsTheLevelAfterTheTransactionBegins(string $level, int $seen): void
    {
        $this->makeTable('table', ['id' => 'primary', 'name' => 'string']);
        $other = $this->db(driverConfig: ['queryCache' => false]);

        $this->database->begin($level);
        try {
            Assert::same($this->database->table('table')->count(), 0);
            $other->table('table')->insertOne(['name' => 'committed elsewhere']);

            Assert::same($this->database->table('table')->count(), $seen);
        } finally {
            $this->database->rollback();
            $other->getDriver()->disconnect();
        }
    }

    public function nestedTransactionsUseSavepoints(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'name' => 'string']);
        $table = $this->database->table('table');

        $this->database->transaction(function () use ($table): void {
            $table->insertOne(['name' => 'outer']);

            $this->database->begin();
            $table->insertOne(['name' => 'inner']);
            $this->database->rollback();

            $this->database->begin();
            $table->insertOne(['name' => 'kept']);
            $this->database->commit();
        });

        Assert::same(\array_column($table->select('name')->orderBy('id')->fetchAll(), 'name'), ['outer', 'kept']);
    }
}
