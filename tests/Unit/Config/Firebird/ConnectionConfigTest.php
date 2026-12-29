<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Config\Firebird;

use Cycle\Database\Config\Firebird\DsnConnectionConfig;
use Cycle\Database\Config\Firebird\TcpConnectionConfig;
use Cycle\Database\Config\FirebirdDriverConfig;
use Cycle\Database\Driver\Firebird\FirebirdDriver;
use Testo\Assert;
use Testo\Test;

#[Test]
final class ConnectionConfigTest
{
    public function tcpConfigSurvivesExport(): void
    {
        $config = new TcpConnectionConfig(
            database: '/var/lib/firebird/data/app.fdb',
            host: 'db.local',
            port: '3051',
            charset: 'WIN1251',
            role: 'READER',
            user: 'user',
            password: 'password',
            options: ['option-1' => 'option-2'],
        );

        /** @var TcpConnectionConfig $recovered */
        eval('$recovered = ' . \var_export($config, true) . ';');

        Assert::same(
            $recovered->getDsn(),
            'firebird:dbname=db.local/3051:/var/lib/firebird/data/app.fdb;charset=WIN1251;role=READER',
        );
        Assert::same($recovered->getSourceString(), '/var/lib/firebird/data/app.fdb');
        Assert::same($recovered->getUsername(), 'user');
        Assert::same($recovered->getPassword(), 'password');
        Assert::same($recovered->getOptions()['option-1'], 'option-2');
    }

    public function tcpConfigDefaults(): void
    {
        $config = new TcpConnectionConfig(database: 'employee');

        Assert::same($config->getDsn(), 'firebird:dbname=localhost/3050:employee;charset=UTF8');
        Assert::same($config->getName(), 'firebird');
        Assert::same($config->port, 3050);
        Assert::same($config->getOptions()[\PDO::ATTR_ERRMODE], \PDO::ERRMODE_EXCEPTION);
    }

    public function dsnConfigReadsTheDatabase(): void
    {
        $config = new DsnConnectionConfig('dbname=localhost:/data/app.fdb;charset=UTF8', 'user', 'password');

        Assert::same($config->getDsn(), 'firebird:dbname=localhost:/data/app.fdb;charset=UTF8');
        Assert::same($config->getSourceString(), 'localhost:/data/app.fdb');
        Assert::same($config->getUsername(), 'user');
    }

    public function dsnConfigWithoutDatabase(): void
    {
        Assert::same((new DsnConnectionConfig('firebird:charset=UTF8'))->getSourceString(), '*');
    }

    public function driverConfigDefaults(): void
    {
        $config = new FirebirdDriverConfig(new TcpConnectionConfig('employee'));

        Assert::same($config->driver, FirebirdDriver::class);
        Assert::same($config->timezone, 'UTC');
        Assert::true($config->reconnect);
        Assert::true($config->queryCache);
        Assert::false($config->readonly);
        Assert::false($config->readonlySchema);
    }

    public function driverConfigTakesEveryOption(): void
    {
        $config = new FirebirdDriverConfig(
            connection: new TcpConnectionConfig('employee'),
            driver: 'Custom',
            reconnect: false,
            timezone: 'Europe/Moscow',
            queryCache: false,
            readonlySchema: true,
            readonly: true,
            options: ['withDatetimeMicroseconds' => true],
        );

        Assert::same($config->driver, 'Custom');
        Assert::false($config->reconnect);
        Assert::same($config->timezone, 'Europe/Moscow');
        Assert::false($config->queryCache);
        Assert::true($config->readonlySchema);
        Assert::true($config->readonly);
        Assert::true($config->options['withDatetimeMicroseconds']);
    }
}
