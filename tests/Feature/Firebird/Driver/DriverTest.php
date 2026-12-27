<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Firebird\Driver;

use Cycle\Database\Driver\Firebird\FirebirdDriver;
use Cycle\Database\Exception\StatementException;
use Cycle\Database\Exception\StatementException\ConstrainException;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

#[Test]
final class DriverTest extends DatabaseTestCase
{
    public function typeIsFirebird(): void
    {
        Assert::same($this->database->getDriver()->getType(), 'Firebird');
    }

    public function sessionUsesTheConfiguredTimezone(): void
    {
        $zone = $this->database->query("SELECT RDB\$GET_CONTEXT('SYSTEM', 'SESSION_TIMEZONE') FROM RDB\$DATABASE")->fetchColumn();

        Assert::same($zone, 'UTC');
    }

    public function uniqueViolationIsAConstraintError(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'code' => 'string(8)']);
        $this->makeIndex('table', ['code'], true);
        $this->database->table('table')->insertOne(['code' => 'a']);

        Expect::exception(ConstrainException::class);
        $this->database->table('table')->insertOne(['code' => 'a']);
    }

    public function notNullViolationIsAConstraintError(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'code' => 'string(8)']);
        $schema = $this->schema('table');
        $schema->string('code', 8)->nullable(false);
        $schema->save();

        Expect::exception(ConstrainException::class);
        $this->database->table('table')->insertOne(['code' => null]);
    }

    public function foreignKeyViolationIsAConstraintError(): void
    {
        $this->makeTable('parent', ['id' => 'primary']);
        $this->makeTable('child', ['id' => 'primary', 'parent_id' => 'integer']);
        $this->makeFK('child', 'parent_id', 'parent', 'id');

        Expect::exception(ConstrainException::class);
        $this->database->table('child')->insertOne(['parent_id' => 42]);
    }

    public function valueOfAnUnknownTypeIsAStatementError(): void
    {
        $this->makeTable('table', ['id' => 'primary']);

        Expect::exception(StatementException::class);
        $this->database->select()->from('table')->where('id', new \stdClass())->fetchAll();
    }

    /**
     * pdo_firebird keeps a transaction open in autocommit mode, and the tables it read stay in use: DDL of
     * another connection would wait for them with no timeout.
     */
    public function releasedConnectionLetsAnotherOneDropTheTable(): void
    {
        $this->makeTable('table', ['id' => 'primary']);
        $other = $this->db(driverConfig: ['queryCache' => false]);
        $other->table('table')->count();

        $driver = $other->getDriver();
        \assert($driver instanceof FirebirdDriver);
        $driver->releaseTables();

        $this->database->getDriver()->getSchemaHandler()->dropTable($this->schema('table'));

        Assert::false($this->schema('table')->exists());
        $driver->disconnect();
    }

    public function lastInsertIdReadsAGenerator(): void
    {
        $this->database->execute('CREATE SEQUENCE "seq"');
        $this->database->query('SELECT NEXT VALUE FOR "seq" FROM RDB$DATABASE')->fetchColumn();

        Assert::same((int) $this->database->getDriver()->lastInsertID('seq'), 1);
        Assert::null($this->database->getDriver()->lastInsertID());

        $this->database->execute('DROP SEQUENCE "seq"');
    }

    /**
     * Firebird checks the dependency of a DROP at commit. In autocommit mode the failed commit would leave the
     * connection unusable, and keep the function from another connection.
     */
    public function ddlFailingAtCommitLeavesTheConnectionUsable(): void
    {
        $this->database->execute('CREATE FUNCTION "twice" ("x" INTEGER) RETURNS INTEGER AS BEGIN RETURN "x" * 2; END');
        $this->database->execute('CREATE TABLE "item" ("x" INTEGER, "y" COMPUTED BY ("twice"("x")))');

        try {
            $this->database->execute('DROP FUNCTION "twice"');
            Assert::fail('A computed column still calls the function.');
        } catch (StatementException) {
        }

        Assert::same($this->database->getDriver()->getTransactionLevel(), 0);
        Assert::same((int) $this->database->query('SELECT 1 FROM RDB$DATABASE')->fetchColumn(), 1);

        $other = $this->db(driverConfig: ['queryCache' => false]);
        $other->execute('DROP TABLE "item"');
        $other->execute('DROP FUNCTION "twice"');
        $other->getDriver()->disconnect();
    }

    /**
     * The end of a transaction closes the cursors of the cached statements on the server.
     */
    public function cachedSelectRunsAcrossTransactions(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'n' => 'integer']);
        $this->database->table('table')->insertMultiple(['n'], [[1], [2]]);
        $select = fn(): mixed => $this->database->select('n')->from('table')->orderBy('id')->run()->fetchColumn();

        Assert::same($select(), 1);
        $this->database->begin();
        Assert::same($select(), 1);
        $this->database->rollback();
        Assert::same($select(), 1);
        $this->database->transaction(static fn(): mixed => $select());
        Assert::same($select(), 1);
    }
}
