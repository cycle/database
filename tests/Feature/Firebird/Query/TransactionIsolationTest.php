<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Firebird\Query;

use Cycle\Database\Database;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;

/**
 * Firebird has READ COMMITTED, SNAPSHOT (repeatable read) and SNAPSHOT TABLE STABILITY (serializable); read
 * uncommitted is raised to read committed. The level is a connection attribute set before BEGIN.
 */
#[Test]
final class TransactionIsolationTest extends DatabaseTestCase
{
    /**
     * A row another connection commits in the middle of the transaction is seen under READ COMMITTED
     * and hidden under the snapshot levels.
     */
    #[DataSet([Database::ISOLATION_READ_UNCOMMITTED, 1])]
    #[DataSet([Database::ISOLATION_READ_COMMITTED, 1])]
    #[DataSet([Database::ISOLATION_REPEATABLE_READ, 0])]
    public function setsTheLevelBeforeTheTransactionBegins(string $level, int $seen): void
    {
        $this->makeTable('table', ['id' => 'primary', 'name' => 'string']);
        $other = $this->db(driverConfig: ['queryCache' => false]);

        // A read committed transaction leaves its level on the connection: the snapshot levels below have to
        // be set, not inherited from the default.
        $this->database->begin(Database::ISOLATION_READ_COMMITTED);
        $this->database->rollback();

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

    /**
     * SNAPSHOT TABLE STABILITY locks the tables it reads: another connection waits to write them, so the
     * test reads only. It sees the same snapshot as the repeatable read level.
     */
    public function serializableReadsOneSnapshot(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'name' => 'string']);
        $this->database->table('table')->insertOne(['name' => 'before']);

        $this->database->begin(Database::ISOLATION_SERIALIZABLE);
        try {
            Assert::same($this->database->table('table')->count(), 1);
        } finally {
            $this->database->rollback();
        }
    }

    public function transactionWithoutLevelGetsTheDefaultBack(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'name' => 'string']);
        $other = $this->db(driverConfig: ['queryCache' => false]);

        $this->database->begin(Database::ISOLATION_READ_COMMITTED);
        $this->database->rollback();

        // The default of pdo_firebird is a snapshot: the row committed elsewhere stays hidden.
        $this->database->begin();
        try {
            Assert::same($this->database->table('table')->count(), 0);
            $other->table('table')->insertOne(['name' => 'committed elsewhere']);

            Assert::same($this->database->table('table')->count(), 0);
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
