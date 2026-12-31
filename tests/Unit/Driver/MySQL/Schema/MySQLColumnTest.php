<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\MySQL\Schema;

use Cycle\Database\Config\MySQL\TcpConnectionConfig;
use Cycle\Database\Config\MySQLDriverConfig;
use Cycle\Database\Driver\MySQL\MySQLDriver;
use Cycle\Database\Driver\MySQL\Schema\MySQLColumn;
use Cycle\Database\Injection\Expression;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\FragmentInterface;
use Cycle\Database\Query\SelectQuery;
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
        yield 'MySQL expression' => ['datetime(6)', 'now(6)'];
        yield 'MariaDB' => ['datetime', 'current_timestamp()'];
        yield 'MariaDB with fsp' => ['datetime(6)', 'current_timestamp(6)'];
        yield 'MariaDB time with fsp' => ['time(6)', 'current_timestamp(6)'];
        yield 'MySQL time expression' => ['time', 'now()'];
        yield 'MySQL date expression' => ['date', 'now()'];
    }

    public static function reflectedExpressionProvider(): iterable
    {
        yield 'MySQL timestamp' => ['timestamp', "addtime(`created_at`,_utf8mb4\\'02:00:00\\')", 'DEFAULT_GENERATED', "(addtime(`created_at`,_utf8mb4'02:00:00'))"];
        yield 'MySQL date' => ['date', 'curdate()', 'DEFAULT_GENERATED', '(curdate())'];
        yield 'MariaDB datetime' => ['datetime', 'utc_timestamp()', '', '(utc_timestamp())'];
        yield 'MariaDB time' => ['time', 'curtime()', '', '(curtime())'];
    }

    public static function renderedCurrentTimestampProvider(): iterable
    {
        yield 'datetime(6)' => ['datetime', 6, MySQLColumn::DATETIME_NOW, '`target` datetime (6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)'];
        yield 'timestamp(3)' => ['timestamp', 3, MySQLColumn::DATETIME_NOW, '`target` timestamp (3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)'];
        yield 'time(3)' => ['time', 3, MySQLColumn::DATETIME_NOW, '`target` time (3) NOT NULL DEFAULT (CURRENT_TIMESTAMP(3))'];
        yield 'time' => ['time', 0, MySQLColumn::DATETIME_NOW, '`target` time NOT NULL DEFAULT (CURRENT_TIMESTAMP)'];
        yield 'time fragment in parentheses' => ['time', 0, new Fragment('(now())'), '`target` time NOT NULL DEFAULT (CURRENT_TIMESTAMP)'];
        yield 'datetime' => ['datetime', 0, MySQLColumn::DATETIME_NOW, '`target` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP'];
        yield 'fragment with fsp' => ['datetime', 6, new Fragment('CURRENT_TIMESTAMP(6)'), '`target` datetime (6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)'];
        yield 'fragment with fsp on datetime' => ['datetime', 0, new Fragment('CURRENT_TIMESTAMP(6)'), '`target` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP'];
        yield 'fragment with other fsp' => ['datetime', 6, new Fragment('CURRENT_TIMESTAMP(3)'), '`target` datetime (6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)'];
        yield 'lowercase fragment' => ['datetime', 6, new Fragment('current_timestamp'), '`target` datetime (6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)'];
        yield 'now() fragment' => ['timestamp', 2, new Fragment('NOW()'), '`target` timestamp (2) NOT NULL DEFAULT CURRENT_TIMESTAMP(2)'];
        yield 'localtimestamp fragment' => ['datetime', 6, new Fragment('LOCALTIMESTAMP'), '`target` datetime (6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)'];
        yield 'fragment with spaces' => ['datetime', 6, new Fragment(' current_timestamp ( 6 ) '), '`target` datetime (6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)'];
        yield 'fragment in parentheses' => ['datetime', 6, new Fragment('( now( 6 ) )'), '`target` datetime (6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)'];
        yield 'expression' => ['datetime', 6, new Expression('NOW()'), '`target` datetime (6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)'];
        yield 'string with fsp' => ['datetime', 6, 'CURRENT_TIMESTAMP(6)', '`target` datetime (6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)'];
    }

    public static function declaredCurrentTimestampProvider(): iterable
    {
        yield 'constant' => [MySQLColumn::DATETIME_NOW];
        yield 'fragment with fsp' => [new Fragment('CURRENT_TIMESTAMP(6)')];
        yield 'lowercase fragment' => [new Fragment('current_timestamp(6)')];
        yield 'now() fragment' => [new Fragment('now(6)')];
        yield 'fragment in parentheses' => [new Fragment('(now(6))')];
        yield 'expression' => [new Expression('NOW()')];
    }

    public static function otherFragmentProvider(): iterable
    {
        yield 'with parameters' => [new Fragment('CURRENT_TIMESTAMP(?)', 6)];
        yield 'UTC_TIMESTAMP' => [new Fragment('UTC_TIMESTAMP')];
        yield 'NOW() plus interval' => [new Fragment('NOW() + INTERVAL 1 DAY')];
        yield 'with ON UPDATE' => [new Fragment('CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP')];
        yield 'unbalanced parenthesis' => [new Fragment('(now()')];
        yield 'now without parentheses' => [new Fragment('now')];
        yield 'trailing text' => [new Fragment("CURRENT_TIMESTAMP(6)\n-- note")];
        yield 'expression with parameters' => [new Expression('NOW() + ?', 1)];
        yield 'subquery' => [new SelectQuery(['now'], ['created_at'])];
    }

    public static function dateDefaultProvider(): iterable
    {
        yield 'constant' => [MySQLColumn::DATETIME_NOW];
        yield 'fragment in parentheses' => [new Fragment('(now())')];
        yield 'fragment' => [new Fragment('CURRENT_TIMESTAMP')];
    }

    public static function otherDateAndTimeFragmentProvider(): iterable
    {
        yield 'date' => ['date', new Fragment('(CURDATE())'), '`target` date NOT NULL DEFAULT (CURDATE())'];
        yield 'time' => ['time', new Fragment('(UTC_TIME())'), '`target` time NOT NULL DEFAULT (UTC_TIME())'];
    }

    public static function zeroTimestampDefaultProvider(): iterable
    {
        yield 'timestamp' => ['timestamp', '0000-00-00 00:00:00'];
        yield 'timestamp(1)' => ['timestamp(1)', '0000-00-00 00:00:00.0'];
        yield 'timestamp(6)' => ['timestamp(6)', '0000-00-00 00:00:00.000000'];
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

    #[DataProvider('reflectedExpressionProvider')]
    public function testReflectedDatetimeExpression(string $type, string $default, string $extra, string $expected): void
    {
        $column = self::reflect($type, $default, $extra);

        Assert::equals($column->getDefaultValue(), new Fragment($expected));
    }

    public function testParenthesesInStringDefaultAreKeptAsText(): void
    {
        Assert::same(self::reflect('varchar(32)', 'today (local)')->getDefaultValue(), 'today (local)');
    }

    #[DataProvider('renderedCurrentTimestampProvider')]
    public function testCurrentTimestampIsRenderedWithColumnPrecision(
        string $type,
        int $size,
        string|FragmentInterface $default,
        string $expected,
    ): void {
        $column = new MySQLColumn('table', 'target');
        $column->$type(size: $size)->nullable(false)->defaultValue($default);

        Assert::same($column->sqlStatement(self::driver()), $expected);
    }

    #[DataProvider('dateDefaultProvider')]
    public function testDateCurrentTimestampIsRenderedAsExpression(string|FragmentInterface $default): void
    {
        $column = new MySQLColumn('table', 'target');
        $column->date()->nullable(false)->defaultValue($default);

        Assert::same($column->sqlStatement(self::driver()), '`target` date NOT NULL DEFAULT (CURRENT_TIMESTAMP)');
    }

    #[DataProvider('otherFragmentProvider')]
    public function testOtherFragmentIsKeptAsIs(FragmentInterface $default): void
    {
        $column = new MySQLColumn('table', 'target');
        $column->datetime(size: 6)->defaultValue($default);

        Assert::same($column->getDefaultValue(), $default);
    }

    #[DataProvider('otherDateAndTimeFragmentProvider')]
    public function testOtherFragmentOnDateAndTimeIsRenderedAsIs(string $type, Fragment $default, string $expected): void
    {
        $column = new MySQLColumn('table', 'target');
        $column->$type()->nullable(false)->defaultValue($default);

        Assert::same($column->getDefaultValue(), $default);
        Assert::same($column->sqlStatement(self::driver()), $expected);
    }

    public function testFragmentOnOtherTypeIsKeptAsIs(): void
    {
        $default = new Fragment('CURRENT_TIMESTAMP(6)');
        $column = new MySQLColumn('table', 'target');
        $column->string()->defaultValue($default);

        Assert::same($column->getDefaultValue(), $default);
    }

    #[DataProvider('declaredCurrentTimestampProvider')]
    public function testDeclaredCurrentTimestampEqualsReflected(string|FragmentInterface $default): void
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

    #[DataProvider('zeroTimestampDefaultProvider')]
    public function testReflectedZeroTimestampDefaultIsEpoch(string $type, string $default): void
    {
        Assert::same(self::reflect($type, $default)->getDefaultValue()->getTimestamp(), 0);
    }

    public function testReflectedZeroDatetimeDefaultIsKept(): void
    {
        Assert::notSame(self::reflect('datetime', '0000-00-00 00:00:00')->getDefaultValue()->getTimestamp(), 0);
    }

    private static function reflect(string $type, string $default, string $extra = ''): MySQLColumn
    {
        return MySQLColumn::createInstance('table', [
            'Field' => 'target',
            'Type' => $type,
            'Comment' => '',
            'Null' => 'NO',
            'Default' => $default,
            'Extra' => $extra,
        ]);
    }

    private static function driver(): MySQLDriver
    {
        return MySQLDriver::create(new MySQLDriverConfig(new TcpConnectionConfig('database', 'localhost')));
    }
}
