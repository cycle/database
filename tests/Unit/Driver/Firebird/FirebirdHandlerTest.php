<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Firebird;

use Cycle\Database\Driver\Firebird\Schema\FirebirdColumn;
use Cycle\Database\Driver\Firebird\Schema\FirebirdTable;
use Cycle\Database\Exception\SchemaException;
use Cycle\Database\Tests\Unit\Stub\FakeFirebirdDriver;
use Testo\Assert;
use Testo\Test;

#[Test]
final class FirebirdHandlerTest
{
    public function hasTableLooksForAUserTable(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->routedPdo()->on('COUNT(*) FROM "RDB$RELATIONS"', [[1]]);

        Assert::true($driver->getSchemaHandler()->hasTable('users'));
        Assert::same($driver->routedPdo()->executed, [[
            'sql' => 'SELECT COUNT(*) FROM "RDB$RELATIONS" WHERE "RDB$RELATION_NAME" = ? '
                . 'AND COALESCE("RDB$SYSTEM_FLAG", 0) = 0 AND "RDB$VIEW_BLR" IS NULL',
            'params' => [1 => ['users', \PDO::PARAM_STR]],
        ]]);
    }

    public function missingTableIsNoTable(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->routedPdo()->on('COUNT(*)', [[0]]);

        Assert::false($driver->getSchemaHandler()->hasTable('users'));
    }

    public function nameOfTheLongestLengthIsLookedUp(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->routedPdo()->on('COUNT(*)', [[1]]);

        // 63 characters, more bytes than that.
        Assert::true($driver->getSchemaHandler()->hasTable(\str_repeat('ü', 63)));
        Assert::same(\count($driver->routedPdo()->executed), 1);
    }

    public function rebuildOutsideATransactionCopiesTheData(): void
    {
        $driver = FakeFirebirdDriver::routed();

        $this->changeFloatToInteger($driver);

        $queries = $driver->routedPdo()->queries();
        Assert::same(\array_values(\preg_grep('/^EXECUTE BLOCK/', $queries)), []);
        Assert::true(\in_array('UPDATE "t" SET "tmp_value" = "value"', $queries, true));
    }

    public function rebuildOfAnEmptyTableInATransactionCopiesNothing(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->routedPdo()->on('EXECUTE BLOCK', [[false]]);

        $driver->beginTransaction();
        $this->changeFloatToInteger($driver);

        $queries = $driver->routedPdo()->queries();
        Assert::same(\array_values(\preg_grep('/^EXECUTE BLOCK/', $queries)), [
            'EXECUTE BLOCK RETURNS ("rows" BOOLEAN) AS BEGIN "rows" = EXISTS(SELECT 1 FROM "t"); '
            . 'IF (NOT "rows") THEN IN AUTONOMOUS TRANSACTION DO "rows" = EXISTS(SELECT 1 FROM "t"); SUSPEND; END',
        ]);
        Assert::same(\array_values(\preg_grep('/^UPDATE/', $queries)), []);
        Assert::same(\array_values(\preg_grep('/^ALTER TABLE/', $queries)), [
            'ALTER TABLE "t" ADD "tmp_value" INTEGER',
            'ALTER TABLE "t" DROP "value"',
            'ALTER TABLE "t" ALTER COLUMN "tmp_value" TO "value"',
        ]);
    }

    public function rebuildOfATableWithRowsInATransactionIsRefused(): void
    {
        $driver = FakeFirebirdDriver::routed();
        // A stringified fetch reads the same.
        $driver->routedPdo()->on('EXECUTE BLOCK', [['1']]);

        $driver->beginTransaction();
        try {
            // The rename would go first: the refusal comes before any change.
            $this->changeFloatToInteger($driver, 'renamed');
            Assert::fail('The type change has to be refused.');
        } catch (SchemaException $e) {
            Assert::same(
                $e->getMessage(),
                "Firebird cannot change the type of column 'value' inside a transaction while table 't' has rows.",
            );
        }

        Assert::same(\array_values(\preg_grep('/^(ALTER|DROP)/', $driver->routedPdo()->queries())), []);
    }

    public function rebuildInASerializableTransactionIsRefusedWithoutReadingTheTable(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->routedPdo()->on('RDB$GET_CONTEXT', [['CONSISTENCY']]);

        $driver->beginTransaction();
        try {
            $this->changeFloatToInteger($driver);
            Assert::fail('The type change has to be refused.');
        } catch (SchemaException $e) {
            Assert::same(
                $e->getMessage(),
                "Firebird cannot change the type of column 'value' inside a SERIALIZABLE transaction.",
            );
        }

        $queries = $driver->routedPdo()->queries();
        Assert::true(\in_array(
            "SELECT RDB\$GET_CONTEXT('SYSTEM', 'ISOLATION_LEVEL') FROM RDB\$DATABASE",
            $queries,
            true,
        ));
        Assert::same(\array_values(\preg_grep('/^(EXECUTE|ALTER|DROP)/', $queries)), []);
    }

    public function inPlaceChangeInATransactionLooksForNoRows(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->routedPdo()->on('EXECUTE BLOCK', [[true]]);

        $driver->beginTransaction();
        $driver->getSchemaHandler()->alterColumn(
            new FirebirdTable($driver, 't', ''),
            (new FirebirdColumn('t', 'value'))->float(),
            (new FirebirdColumn('t', 'value'))->double(),
        );

        $queries = $driver->routedPdo()->queries();
        Assert::same(\array_values(\preg_grep('/^EXECUTE BLOCK/', $queries)), []);
        Assert::true(\in_array('ALTER TABLE "t" ALTER COLUMN "value" TYPE DOUBLE PRECISION', $queries, true));
    }

    public function longerNameIsNoTableWithoutAQuery(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->routedPdo()->on('COUNT(*)', [[1]]);

        Assert::false($driver->getSchemaHandler()->hasTable(\str_repeat('x', 64)));
        Assert::same($driver->routedPdo()->executed, []);
    }

    private function changeFloatToInteger(FakeFirebirdDriver $driver, string $name = 'value'): void
    {
        $table = new FirebirdTable($driver, 't', '');
        $initial = (new FirebirdColumn('t', 'value'))->float();
        $column = (new FirebirdColumn('t', $name))->integer();

        $driver->getSchemaHandler()->alterColumn($table, $initial, $column);
    }
}
