<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Config\Oracle;

use Cycle\Database\Config\Oracle\TcpConnectionConfig;
use Testo\Assert;
use Testo\Test;

#[Test]
final class TcpConnectionConfigTest
{
    public function testSetState(): void
    {
        $config = new TcpConnectionConfig(
            service: 'FREEPDB1',
            host: 'db.local',
            port: '1522',
            charset: 'UTF8',
            user: 'user',
            password: 'password',
            options: ['option-1' => 'option-2'],
        );

        $exported = \var_export($config, true);

        /** @var TcpConnectionConfig $recoveredConfig */
        eval('$recoveredConfig = ' . $exported . ';');

        Assert::same($recoveredConfig->getDsn(), 'oci:dbname=//db.local:1522/FREEPDB1;charset=UTF8');
        Assert::same($recoveredConfig->getSourceString(), 'FREEPDB1');
        Assert::same($recoveredConfig->getUsername(), 'user');
        Assert::same($recoveredConfig->getPassword(), 'password');
        Assert::same($recoveredConfig->getOptions()['option-1'], 'option-2');
    }

    public function testDefaults(): void
    {
        $config = new TcpConnectionConfig(service: 'XEPDB1');

        Assert::same($config->getDsn(), 'oci:dbname=//localhost:1521/XEPDB1;charset=AL32UTF8');
        Assert::same($config->getName(), 'oci');
        Assert::same($config->getOptions()[\PDO::ATTR_ERRMODE], \PDO::ERRMODE_EXCEPTION);
    }

    public function testStringifiesFetchesUnlessTurnedOff(): void
    {
        Assert::true((new TcpConnectionConfig(service: 'XEPDB1'))->getOptions()[\PDO::ATTR_STRINGIFY_FETCHES]);
        Assert::false((new TcpConnectionConfig(
            service: 'XEPDB1',
            options: [\PDO::ATTR_STRINGIFY_FETCHES => false],
        ))->getOptions()[\PDO::ATTR_STRINGIFY_FETCHES]);
    }
}
