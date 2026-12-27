<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Firebird;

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

    public function longerNameIsNoTableWithoutAQuery(): void
    {
        $driver = FakeFirebirdDriver::routed();
        $driver->routedPdo()->on('COUNT(*)', [[1]]);

        Assert::false($driver->getSchemaHandler()->hasTable(\str_repeat('x', 64)));
        Assert::same($driver->routedPdo()->executed, []);
    }
}
