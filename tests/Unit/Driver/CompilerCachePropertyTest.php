<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver;

use Cycle\Database\Config\Postgres\TcpConnectionConfig;
use Cycle\Database\Config\PostgresDriverConfig;
use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\Database;
use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Driver\Postgres\PostgresDriver;
use Cycle\Database\Driver\SQLite\SQLiteDriver;
use Cycle\Database\Injection\Expression;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\FragmentInterface;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Injection\SubQuery;
use Cycle\Database\Query\QueryInterface;
use Cycle\Database\Query\QueryParameters;
use Cycle\Database\Query\SelectQuery;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Test;

/**
 * Random sequences of queries compiled through one cached driver must compile exactly like the same queries
 * without the cache. A query is generated as plain data, so a failing sequence shrinks to the smallest one.
 */
#[Test]
final class CompilerCachePropertyTest
{
    private const NAMES = ['a', 'b', 'id', 't.a', 'a?', 'a,b'];
    private const TABLES = ['t', 'u', 'xd_t', 't,a=?'];
    private const PREFIXES = ['', 'a_', 'd_x', 'up_x'];
    private const SCALARS = [0, 1, 2, 'x', true];
    private const FRAGMENTS = ['?', 'x + 1', '? + ?', 'exp:b'];

    /**
     * @return array<string, ArbitraryInterface>
     */
    public static function compilesLikeTheUncachedCompilerGenerators(): array
    {
        return [
            'driver' => Gen::elements(['sqlite', 'postgres']),
            'queries' => Gen::arrayOf(self::query(), 1, 6),
        ];
    }

    #[Property(runs: 300)]
    public function compilesLikeTheUncachedCompiler(string $driver, array $queries): void
    {
        $cached = self::driver($driver, true);
        $plain = self::driver($driver, false);

        $mismatch = null;
        foreach ($queries as $i => $spec) {
            $withCache = self::compile(self::build(self::databases($cached), $spec));
            $withoutCache = self::compile(self::build(self::databases($plain), $spec));
            if ($withCache !== $withoutCache) {
                // The report cuts strings at 64 characters: the SQL goes line by line.
                Gen::note('query', $i);
                Gen::note('cached', [\explode("\n", (string) $withCache[0]), $withCache[1] ?? null]);
                Gen::note('uncached', [\explode("\n", (string) $withoutCache[0]), $withoutCache[1] ?? null]);
                $mismatch = $i;
                break;
            }
        }

        Assert::null($mismatch, 'A cached query compiled differently from the uncached one, see the notes.');
    }

    private static function query(): ArbitraryInterface
    {
        $prefix = Gen::elements(self::PREFIXES);
        $table = Gen::elements(self::TABLES);

        return Gen::anyOf(
            Gen::map(
                Gen::tuple($prefix, $table, self::setValues(), self::conditions(1)),
                static fn(array $t): array => ['update', ...$t],
            ),
            Gen::map(
                Gen::tuple($prefix, $table, self::conditions(1)),
                static fn(array $t): array => ['delete', ...$t],
            ),
            Gen::map(
                Gen::tuple($prefix, self::select(1)),
                static fn(array $t): array => ['top-select', ...$t],
            ),
        );
    }

    /**
     * A select as data: prefix, from, columns, conditions, order, limit and an optional union.
     */
    private static function select(int $depth): ArbitraryInterface
    {
        $from = $depth > 0
            ? Gen::anyOf(
                Gen::map(Gen::elements(self::TABLES), static fn(string $t): array => ['table', $t]),
                Gen::map(
                    Gen::pair(Gen::elements(['s', 'z']), self::select($depth - 1)),
                    static fn(array $t): array => ['sub', ...$t],
                ),
            )
            : Gen::map(Gen::elements(self::TABLES), static fn(string $t): array => ['table', $t]);

        return Gen::record([
            'prefix' => Gen::elements(self::PREFIXES),
            'from' => $from,
            'columns' => Gen::arrayOf(Gen::elements(self::NAMES), 0, 2),
            'where' => self::conditions($depth - 1),
            'order' => Gen::nullable(Gen::elements(self::NAMES)),
            'limit' => Gen::nullable(Gen::intBetween(1, 3)),
            'union' => $depth > 0 ? Gen::nullable(self::select($depth - 1)) : Gen::constant(null),
        ]);
    }

    private static function conditions(int $depth): ArbitraryInterface
    {
        $name = Gen::elements(self::NAMES);
        $scalar = Gen::elements(self::SCALARS);
        $kinds = [
            Gen::map(
                Gen::tuple($name, Gen::elements(['=', '>', '!=']), self::operand()),
                static fn(array $t): array => ['cmp', ...$t],
            ),
            Gen::map(
                Gen::pair($name, Gen::arrayOf(Gen::anyOf(self::scalarOperand(), self::fragmentOperand()), 1, 3)),
                static fn(array $t): array => ['in', ...$t],
            ),
            Gen::map(
                Gen::triple($name, $scalar, Gen::nullable($scalar)),
                static fn(array $t): array => ['between', ...$t],
            ),
            Gen::map(self::fragmentOperand(), static fn(array $f): array => ['raw', $f]),
            Gen::map(
                Gen::pair(Gen::anyOf(self::scalarOperand(), Gen::constant(['null'])), $scalar),
                static fn(array $t): array => ['left-param', ...$t],
            ),
            Gen::map(
                Gen::triple(Gen::elements(['d->a', 'd->b']), Gen::elements(['json', 'length', 'key']), Gen::intBetween(0, 2)),
                static fn(array $t): array => ['json', ...$t],
            ),
        ];
        if ($depth >= 0) {
            $kinds[] = Gen::map(
                Gen::pair($name, self::select($depth)),
                static fn(array $t): array => ['in-select', ...$t],
            );
            $kinds[] = Gen::map(
                Gen::pair($name, Gen::pair(Gen::elements(['s', 'z']), self::select($depth))),
                static fn(array $t): array => ['in-subquery', ...$t],
            );
        }

        $condition = Gen::pair(Gen::elements(['and', 'or']), Gen::anyOf(...$kinds));

        return Gen::arrayOf(
            Gen::anyOf($condition, Gen::map(Gen::arrayOf($condition, 1, 2), static fn(array $g): array => ['group', $g])),
            0,
            3,
        );
    }

    private static function setValues(): ArbitraryInterface
    {
        return Gen::dictOf(
            Gen::elements(self::NAMES),
            Gen::anyOf(
                self::operand(),
                Gen::map(Gen::arrayOf(self::scalarOperand(), 1, 3), static fn(array $a): array => ['array', $a]),
                Gen::map(self::select(0), static fn(array $s): array => ['select', $s]),
            ),
            1,
            3,
        );
    }

    private static function operand(): ArbitraryInterface
    {
        return Gen::anyOf(
            self::scalarOperand(),
            Gen::constant(['null']),
            self::fragmentOperand(),
            Gen::map(Gen::elements(self::FRAGMENTS), static fn(string $e): array => ['expr', $e]),
        );
    }

    private static function scalarOperand(): ArbitraryInterface
    {
        return Gen::map(Gen::elements(self::SCALARS), static fn(mixed $v): array => ['p', $v]);
    }

    private static function fragmentOperand(): ArbitraryInterface
    {
        return Gen::map(
            Gen::pair(Gen::elements(self::FRAGMENTS), Gen::arrayOf(Gen::elements(self::SCALARS), 0, 2)),
            static fn(array $t): array => ['frag', ...$t],
        );
    }

    /**
     * @return \Closure(string): Database
     */
    private static function databases(DriverInterface $driver): \Closure
    {
        return static fn(string $prefix): Database => new Database('default', $prefix, $driver);
    }

    private static function build(\Closure $db, array $spec): QueryInterface
    {
        return match ($spec[0]) {
            'update' => self::where($db, $db($spec[1])->update($spec[2], \array_map(
                static fn(array $value): mixed => match ($value[0]) {
                    'array' => \array_map(static fn(array $v): mixed => self::value($db, $v), $value[1]),
                    'select' => self::buildSelect($db, $value[1]),
                    default => self::value($db, $value),
                },
                $spec[3],
            )), $spec[4]),
            'delete' => self::where($db, $db($spec[1])->delete($spec[2]), $spec[3]),
            'top-select' => self::buildSelect($db, ['prefix' => $spec[1]] + $spec[2]),
        };
    }

    private static function buildSelect(\Closure $db, array $spec): SelectQuery
    {
        $query = $db($spec['prefix'])->select(...$spec['columns']);
        $query->from($spec['from'][0] === 'table' ? $spec['from'][1] : new SubQuery(self::buildSelect($db, $spec['from'][2]), $spec['from'][1]));
        self::where($db, $query, $spec['where']);
        $spec['order'] === null or $query->orderBy($spec['order']);
        $spec['limit'] === null or $query->limit($spec['limit']);
        $spec['union'] === null or $query->union(self::buildSelect($db, $spec['union']));

        return $query;
    }

    private static function where(\Closure $db, QueryInterface $query, array $conditions): QueryInterface
    {
        foreach ($conditions as $condition) {
            if ($condition[0] === 'group') {
                $query->where(static function (QueryInterface $q) use ($db, $condition): void {
                    self::where($db, $q, $condition[1]);
                });
                continue;
            }

            [$boolean, $c] = $condition;
            $method = $boolean === 'and' ? 'where' : 'orWhere';
            match ($c[0]) {
                'cmp' => $query->{$method}($c[1], $c[2], self::value($db, $c[3])),
                'in' => $query->{$method}($c[1], 'IN', new Parameter(\array_map(static fn(array $v): mixed => self::value($db, $v), $c[2]))),
                'between' => $query->{$method}($c[1], 'BETWEEN', $c[2], $c[3]),
                'raw' => $query->{$method}(self::value($db, $c[1])),
                'left-param' => $query->{$method}(new Parameter(self::value($db, $c[1])), '=', $c[2]),
                'json' => match ($c[2]) {
                    'json' => $query->whereJson($c[1], $c[3]),
                    'length' => $query->whereJsonLength($c[1], $c[3], '>'),
                    'key' => $query->whereJsonContainsKey($c[1]),
                },
                'in-select' => $query->{$method}($c[1], 'IN', self::buildSelect($db, $c[2])),
                'in-subquery' => $query->{$method}($c[1], 'IN', new SubQuery(self::buildSelect($db, $c[2][1]), $c[2][0])),
            };
        }

        return $query;
    }

    private static function value(\Closure $db, array $value): mixed
    {
        return match ($value[0]) {
            'p' => $value[1],
            'null' => null,
            'frag' => new Fragment($value[1], ...$value[2]),
            'expr' => new Expression($value[1]),
        };
    }

    private static function driver(string $name, bool $cache): DriverInterface
    {
        return $name === 'sqlite'
            ? SQLiteDriver::create(new SQLiteDriverConfig(queryCache: $cache))
            : PostgresDriver::create(new PostgresDriverConfig(new TcpConnectionConfig('db'), queryCache: $cache));
    }

    /**
     * The SQL and the bound values, or the exception a query throws: both sides must throw alike too.
     *
     * @return list<mixed>
     */
    private static function compile(QueryInterface $query): array
    {
        try {
            $params = new QueryParameters();
            $sql = $query->sqlStatement($params);
        } catch (\Throwable $e) {
            return [$e::class, $e->getMessage()];
        }

        return [$sql, \array_map(self::bound(...), $params->getParameters())];
    }

    private static function bound(mixed $parameter): mixed
    {
        $value = $parameter instanceof Parameter ? $parameter->getValue() : $parameter;

        return \is_array($value)
            ? \array_map(static fn(mixed $item): mixed => $item instanceof FragmentInterface ? (string) $item : $item, $value)
            : $value;
    }
}
