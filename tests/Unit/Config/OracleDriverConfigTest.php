<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Config;

use Cycle\Database\Config\Oracle\TcpConnectionConfig;
use Cycle\Database\Config\OracleDriverConfig;
use Cycle\Database\Driver\Oracle\OracleDriver;
use Testo\Assert;
use Testo\Test;

#[Test]
final class OracleDriverConfigTest
{
    public function testSetState(): void
    {
        $config = new OracleDriverConfig(
            connection: new TcpConnectionConfig('FREEPDB1'),
            driver: $driver = OracleDriver::class,
            reconnect: $reconnect = false,
            timezone: $timezone = 'Europe/Moscow',
            queryCache: $queryCache = false,
            readonlySchema: $readonlySchema = true,
            readonly: $readonly = true,
        );

        $exported = \var_export($config, true);

        /** @var OracleDriverConfig $recoveredConfig */
        eval('$recoveredConfig = ' . $exported . ';');

        Assert::instanceOf($recoveredConfig->connection, TcpConnectionConfig::class);
        Assert::same($recoveredConfig->connection->getDsn(), 'oci:dbname=//localhost:1521/FREEPDB1;charset=AL32UTF8');
        Assert::same($recoveredConfig->driver, $driver);
        Assert::same($recoveredConfig->reconnect, $reconnect);
        Assert::same($recoveredConfig->timezone, $timezone);
        Assert::same($recoveredConfig->queryCache, $queryCache);
        Assert::same($recoveredConfig->readonlySchema, $readonlySchema);
        Assert::same($recoveredConfig->readonly, $readonly);
    }
}
