<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Query;

use Cycle\Database\Config\MySQL\TcpConnectionConfig as MySQLConnection;
use Cycle\Database\Config\MySQLDriverConfig;
use Cycle\Database\Config\Postgres\TcpConnectionConfig as PostgresConnection;
use Cycle\Database\Config\PostgresDriverConfig;
use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\Config\SQLServer\TcpConnectionConfig as SQLServerConnection;
use Cycle\Database\Config\SQLServerDriverConfig;
use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Driver\MySQL\MySQLDriver;
use Cycle\Database\Driver\Postgres\PostgresDriver;
use Cycle\Database\Driver\SQLite\SQLiteDriver;
use Cycle\Database\Driver\SQLServer\SQLServerDriver;
use Cycle\Database\Exception\BuilderException;
use Testo\Assert;
use Testo\Data\DataCross;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * The operator of whereJsonLength() is written into the SQL text.
 */
#[Test]
final class WhereJsonLengthTest
{
    public static function drivers(): iterable
    {
        yield 'SQLite' => [SQLiteDriver::create(new SQLiteDriverConfig())];
        yield 'MySQL' => [MySQLDriver::create(new MySQLDriverConfig(new MySQLConnection(database: 'app')))];
        yield 'Postgres' => [PostgresDriver::create(new PostgresDriverConfig(new PostgresConnection(database: 'app')))];
        yield 'SQLServer' => [
            SQLServerDriver::create(new SQLServerDriverConfig(new SQLServerConnection(database: 'app'))),
        ];
    }

    public static function unsupportedOperators(): iterable
    {
        yield ['>= 0 OR 1=1 OR 0 >='];
        yield ['= 0) UNION SELECT 1 --'];
        yield ['= 1 --'];
        yield ['LIKE'];
        yield ['=='];
        yield ['<=>'];
        yield [' ='];
        yield ["=\n"];
        yield [''];
    }

    public static function comparisonOperators(): iterable
    {
        yield ['<'];
        yield ['<='];
        yield ['='];
        yield ['!='];
        yield ['<>'];
        yield ['>'];
        yield ['>='];
    }

    #[DataCross(
        new DataProvider('drivers'),
        new DataProvider('unsupportedOperators'),
    )]
    public function rejectsAnUnsupportedOperator(DriverInterface $driver, string $operator): void
    {
        $builder = $driver->getQueryBuilder();
        $builds = [
            static fn() => $builder->selectQuery('', ['t'])->whereJsonLength('data->tags', 1, $operator),
            static fn() => $builder->selectQuery('', ['t'])->where('id', 1)->orWhereJsonLength('data->tags', 1, $operator),
            static fn() => $builder->updateQuery('', 't', ['a' => 1])->whereJsonLength('data->tags', 1, $operator),
            static fn() => $builder->deleteQuery('', 't')->orWhereJsonLength('data->tags', 1, $operator),
        ];

        $rejected = 0;
        foreach ($builds as $build) {
            try {
                $build();
            } catch (BuilderException $e) {
                Assert::same(
                    $e->getMessage(),
                    "Unsupported operator `$operator` for a JSON length condition, expected one of <, <=, =, !=, <>, >, >=",
                );
                ++$rejected;
            }
        }

        Assert::same($rejected, \count($builds));
    }

    #[DataCross(
        new DataProvider('drivers'),
        new DataProvider('comparisonOperators'),
    )]
    public function acceptsAComparisonOperator(DriverInterface $driver, string $operator): void
    {
        $query = $driver->getQueryBuilder()->selectQuery('', ['t'])->whereJsonLength('data->tags', 2, $operator);

        Assert::string($query->sqlStatement())->contains(") $operator ?");
    }
}
