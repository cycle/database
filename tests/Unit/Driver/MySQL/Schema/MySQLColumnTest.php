<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\MySQL\Schema;

use Cycle\Database\Config\MySQL\TcpConnectionConfig;
use Cycle\Database\Config\MySQLDriverConfig;
use Cycle\Database\Driver\MySQL\MySQLDriver;
use Cycle\Database\Driver\MySQL\Schema\MySQLColumn;
use Cycle\Database\Injection\Fragment;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
final class MySQLColumnTest
{
    public static function currentTimestampDefaultProvider(): iterable
    {
        yield 'MySQL' => ['datetime', 'CURRENT_TIMESTAMP'];
        yield 'MySQL with fsp' => ['datetime(6)', 'CURRENT_TIMESTAMP(6)'];
        yield 'MySQL timestamp with fsp' => ['timestamp(3)', 'CURRENT_TIMESTAMP(3)'];
        yield 'MariaDB' => ['datetime', 'current_timestamp()'];
        yield 'MariaDB with fsp' => ['datetime(6)', 'current_timestamp(6)'];
    }

    public static function renderedCurrentTimestampProvider(): iterable
    {
        yield 'datetime(6)' => ['datetime', 6, MySQLColumn::DATETIME_NOW, '`target` datetime (6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)'];
        yield 'timestamp(3)' => ['timestamp', 3, MySQLColumn::DATETIME_NOW, '`target` timestamp (3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)'];
        yield 'datetime' => ['datetime', 0, MySQLColumn::DATETIME_NOW, '`target` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP'];
        yield 'fragment with fsp' => ['datetime', 6, new Fragment('CURRENT_TIMESTAMP(6)'), '`target` datetime (6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)'];
        yield 'lowercase fragment' => ['datetime', 6, new Fragment('current_timestamp'), '`target` datetime (6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)'];
        yield 'now() fragment' => ['timestamp', 2, new Fragment('NOW()'), '`target` timestamp (2) NOT NULL DEFAULT CURRENT_TIMESTAMP(2)'];
        yield 'string with fsp' => ['datetime', 6, 'CURRENT_TIMESTAMP(6)', '`target` datetime (6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)'];
    }

    public static function declaredCurrentTimestampProvider(): iterable
    {
        yield 'constant' => [MySQLColumn::DATETIME_NOW];
        yield 'fragment with fsp' => [new Fragment('CURRENT_TIMESTAMP(6)')];
        yield 'lowercase fragment' => [new Fragment('current_timestamp(6)')];
        yield 'now() fragment' => [new Fragment('now(6)')];
    }

    #[DataProvider('currentTimestampDefaultProvider')]
    public function testReflectedCurrentTimestampDefault(string $type, string $default): void
    {
        $column = MySQLColumn::createInstance('table', [
            'Field' => 'target',
            'Type' => $type,
            'Comment' => '',
            'Null' => 'NO',
            'Default' => $default,
            'Extra' => 'DEFAULT_GENERATED',
        ]);

        Assert::equals($column->getDefaultValue(), new Fragment(MySQLColumn::DATETIME_NOW));
    }

    #[DataProvider('renderedCurrentTimestampProvider')]
    public function testCurrentTimestampIsRenderedWithColumnPrecision(
        string $type,
        int $size,
        string|Fragment $default,
        string $expected,
    ): void {
        $column = new MySQLColumn('table', 'target');
        $column->$type(size: $size)->nullable(false)->defaultValue($default);

        Assert::same($column->sqlStatement(self::driver()), $expected);
    }

    public function testTimeDefaultIsRenderedWithoutPrecision(): void
    {
        $column = new MySQLColumn('table', 'target');
        $column->time(size: 3)->nullable(false)->defaultValue(MySQLColumn::DATETIME_NOW);

        Assert::same($column->sqlStatement(self::driver()), '`target` time (3) NOT NULL DEFAULT CURRENT_TIMESTAMP');
    }

    public function testFragmentWithParametersIsKeptAsIs(): void
    {
        $default = new Fragment('CURRENT_TIMESTAMP(?)', 6);
        $column = new MySQLColumn('table', 'target');
        $column->datetime(size: 6)->defaultValue($default);

        Assert::same($column->getDefaultValue(), $default);
    }

    #[DataProvider('declaredCurrentTimestampProvider')]
    public function testDeclaredCurrentTimestampEqualsReflected(string|Fragment $default): void
    {
        $reflected = MySQLColumn::createInstance('table', [
            'Field' => 'target',
            'Type' => 'datetime(6)',
            'Comment' => '',
            'Null' => 'NO',
            'Default' => 'CURRENT_TIMESTAMP(6)',
            'Extra' => 'DEFAULT_GENERATED',
        ]);

        $declared = new MySQLColumn('table', 'target');
        $declared->datetime(size: 6)->nullable(false)->defaultValue($default);

        Assert::true($declared->compare($reflected));
    }

    private static function driver(): MySQLDriver
    {
        return MySQLDriver::create(new MySQLDriverConfig(new TcpConnectionConfig('database', 'localhost')));
    }
}
