<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Query;

use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\Database;
use Cycle\Database\Driver\Postgres\PostgresOnConflict;
use Cycle\Database\Driver\SQLite\SQLiteDriver;
use Cycle\Database\Exception\BuilderException;
use Cycle\Database\Exception\CompilerException;
use Cycle\Database\Exception\CompilerException\UnexpectedOperatorException;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Query\Criteria;
use Cycle\Database\Query\SelectQuery;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
final class WhereTest
{
    private Database $db;

    #[BeforeTest]
    public function connect(): void
    {
        $this->db = new Database('default', '', SQLiteDriver::create(new SQLiteDriverConfig(queryCache: false)));
    }

    public function ignoresAWhereWithoutArguments(): void
    {
        $query = $this->db->select()->from('t')->where()->where(null);

        Assert::same($query->sqlStatement(), "SELECT *\nFROM \"t\"");
    }

    public function rejectsASingleScalarCondition(): never
    {
        Expect::exception(BuilderException::class)->withMessage('Expected array where or closure');

        $this->db->select()->from('t')->where('a');
    }

    public function castsAScalarOperatorToAString(): void
    {
        $query = $this->db->select()->from('t')->where('a', 5, 1);

        Assert::same($query->sqlStatement(), "SELECT *\nFROM \"t\"\nWHERE \"a\" 5 ? ");
    }

    #[DataSet(['='])]
    #[DataSet(['!='])]
    #[DataSet(['<>'])]
    #[DataSet(['<=>'])]
    #[DataSet(['>='])]
    #[DataSet(['&&'])]
    #[DataSet(['@>'])]
    #[DataSet(['~*'])]
    #[DataSet(['like'])]
    #[DataSet(['Not Like'])]
    #[DataSet(['ilike'])]
    #[DataSet(['not ilike'])]
    #[DataSet(['in'])]
    #[DataSet(['regexp'])]
    #[DataSet(['not rlike'])]
    #[DataSet(['glob'])]
    #[DataSet(['match'])]
    #[DataSet(['similar to'])]
    #[DataSet(['not similar to'])]
    #[DataSet(['is'])]
    #[DataSet(['is not'])]
    #[DataSet(['is distinct from'])]
    #[DataSet(['is not distinct from'])]
    public function acceptsASupportedOperatorInTheArraySyntax(string $operator): void
    {
        $query = $this->db->select()->from('t')->where(Criteria::of(['a' => [$operator => 1]]));

        Assert::same($query->sqlStatement(), "SELECT *\nFROM \"t\"\nWHERE \"a\" " . \strtoupper($operator) . ' ? ');
    }

    public function keepsAnyOperatorOfTheThreeArgumentForm(): void
    {
        $query = $this->db->select()->from('t')->where('a', '<-> 2 +', 1);

        Assert::same($query->sqlStatement(), "SELECT *\nFROM \"t\"\nWHERE \"a\" <-> 2 + ? ");
    }

    #[DataSet(["= '' OR 1=1 OR '' ="])]
    #[DataSet(["= '') UNION SELECT 1 FROM u WHERE ('' <>"])]
    #[DataSet(['= 1 --'])]
    #[DataSet(['=#'])]
    #[DataSet(['/**/='])]
    #[DataSet(['= ?'])]
    #[DataSet(['=;'])]
    #[DataSet([' ='])]
    #[DataSet(['LIKE '])]
    #[DataSet(['IN ('])]
    #[DataSet(["=\n"])]
    #[DataSet(['NOT'])]
    public function rejectsAnUnsupportedOperatorInTheArraySyntax(string $operator): void
    {
        $conditions = [
            ['a' => [$operator => 'x']],
            ['a' => ['>' => 'x', $operator => 'y']],
            ['@or' => [['a' => [$operator => 'x']], ['b' => ['=' => 'y']]]],
        ];
        $builds = [];
        foreach ([...$conditions, ...\array_map(Criteria::of(...), $conditions)] as $where) {
            $builds[] = fn() => $this->db->select()->from('t')->where($where);
            $builds[] = fn() => $this->db->select()->from('t')->having($where);
            $builds[] = fn() => $this->db->select()->from('t')->join('LEFT', 'u')->on($where);
            $builds[] = fn() => $this->db->update('t', ['a' => 1])->where($where);
            $builds[] = fn() => $this->db->delete('t')->where($where);
        }

        $rejected = 0;
        foreach ($builds as $build) {
            try {
                self::collectDeprecations($build);
            } catch (BuilderException) {
                ++$rejected;
            }
        }

        Assert::same($rejected, \count($builds));
    }

    public function rejectsAnEmptyArrayOfConditionsForAColumn(): void
    {
        $builds = [
            fn() => $this->db->select()->from('t')->where(['a' => []]),
            fn() => $this->db->select()->from('t')->where(['b' => 1, 'a' => []]),
            fn() => $this->db->select()->from('t')->orWhere(['a' => []]),
            fn() => $this->db->select()->from('t')->where(['@or' => [['a' => []], ['b' => 2]]]),
            fn() => $this->db->select()->from('t')->having(['a' => []]),
            fn() => $this->db->select()->from('t')->join('LEFT', 'u')->on(['a' => []]),
            fn() => $this->db->update('t', ['a' => 1])->where(['a' => []]),
            fn() => $this->db->delete('t')->where(['a' => []]),
            fn() => $this->db->delete('t', ['a' => []]),
        ];

        $rejected = 0;
        foreach ($builds as $build) {
            try {
                $build();
            } catch (BuilderException $e) {
                Assert::same($e->getMessage(), 'Empty array of conditions for column `a`');
                ++$rejected;
            }
        }

        Assert::same($rejected, \count($builds));
    }

    #[DataSet([['@or' => []], 'Group `@or` expects a non-empty array of conditions'])]
    #[DataSet([['@and' => []], 'Group `@and` expects a non-empty array of conditions'])]
    #[DataSet([['@AND NOT' => []], 'Group `@AND NOT` expects a non-empty array of conditions'])]
    #[DataSet([['@or' => 'a'], 'Group `@or` expects a non-empty array of conditions'])]
    #[DataSet([['@or' => [[]]], 'Group `@or` expects every member to be a non-empty array of conditions'])]
    #[DataSet([['@or' => [['a' => 'x'], []]], 'Group `@or` expects every member to be a non-empty array of conditions'])]
    #[DataSet([['@or' => [['a' => 'x'], 'b']], 'Group `@or` expects every member to be a non-empty array of conditions'])]
    #[DataSet([['@and' => [['@or' => []]]], 'Group `@or` expects a non-empty array of conditions'])]
    public function rejectsAGroupWithoutConditions(array $where, string $message): void
    {
        $builds = [
            fn() => $this->db->select()->from('t')->where($where),
            fn() => $this->db->select()->from('t')->where(['b' => 1] + $where),
            fn() => $this->db->select()->from('t')->having($where),
            fn() => $this->db->select()->from('t')->join('LEFT', 'u')->on($where),
            fn() => $this->db->update('t', ['a' => 1])->where($where),
            fn() => $this->db->delete('t')->where($where),
        ];

        $rejected = 0;
        foreach ($builds as $build) {
            try {
                $build();
            } catch (BuilderException $e) {
                Assert::same($e->getMessage(), $message);
                ++$rejected;
            }
        }

        Assert::same($rejected, \count($builds));
    }

    public function keepsAnEmptyWhereArrayAsNoCondition(): void
    {
        $query = $this->db->select()->from('t')->where([]);

        Assert::same($query->sqlStatement(), "SELECT *\nFROM \"t\"");
    }

    #[DataSet([['a' => []], 'Empty array of conditions for column `a`'])]
    #[DataSet([['@or' => []], 'Group `@or` expects a non-empty array of conditions'])]
    #[DataSet([['@or' => [[]]], 'Group `@or` expects every member to be a non-empty array of conditions'])]
    public function rejectsEmptyConditionsInsideCriteria(array $conditions, string $message): never
    {
        Expect::exception(BuilderException::class)->withMessage($message);

        $this->db->delete('t')->where(Criteria::of($conditions));
    }

    /**
     * Every entry point of the array syntax, each given the conditions to register.
     */
    public function conditionMethods(): iterable
    {
        yield 'where' => [static fn(Database $db, mixed $c) => $db->select()->from('t')->where($c)];
        yield 'andWhere' => [static fn(Database $db, mixed $c) => $db->select()->from('t')->andWhere($c)];
        yield 'orWhere' => [static fn(Database $db, mixed $c) => $db->select()->from('t')->orWhere($c)];
        yield 'whereNot' => [static fn(Database $db, mixed $c) => $db->select()->from('t')->whereNot($c)];
        yield 'andWhereNot' => [static fn(Database $db, mixed $c) => $db->select()->from('t')->andWhereNot($c)];
        yield 'orWhereNot' => [static fn(Database $db, mixed $c) => $db->select()->from('t')->orWhereNot($c)];
        yield 'having' => [static fn(Database $db, mixed $c) => $db->select()->from('t')->having($c)];
        yield 'andHaving' => [static fn(Database $db, mixed $c) => $db->select()->from('t')->andHaving($c)];
        yield 'orHaving' => [static fn(Database $db, mixed $c) => $db->select()->from('t')->orHaving($c)];
        yield 'on' => [static fn(Database $db, mixed $c) => $db->select()->from('t')->join('LEFT', 'u')->on($c)];
        yield 'andOn' => [static fn(Database $db, mixed $c) => $db->select()->from('t')->join('LEFT', 'u')->andOn($c)];
        yield 'orOn' => [static fn(Database $db, mixed $c) => $db->select()->from('t')->join('LEFT', 'u')->orOn($c)];
        yield 'onWhere' => [static fn(Database $db, mixed $c) => $db->select()->from('t')->join('LEFT', 'u')->onWhere($c)];
        yield 'andOnWhere' => [static fn(Database $db, mixed $c) => $db->select()->from('t')->join('LEFT', 'u')->andOnWhere($c)];
        yield 'orOnWhere' => [static fn(Database $db, mixed $c) => $db->select()->from('t')->join('LEFT', 'u')->orOnWhere($c)];
        yield 'update' => [static fn(Database $db, mixed $c) => $db->update('t', ['a' => 1])->where($c)];
        yield 'delete' => [static fn(Database $db, mixed $c) => $db->delete('t')->where($c)];
        yield 'targetWhere' => [static fn(Database $db, mixed $c) => PostgresOnConflict::target('a')->targetWhere($c)];
    }

    #[DataProvider('conditionMethods')]
    public function deprecatesOperatorsInAPlainArray(\Closure $register): void
    {
        $deprecations = self::collectDeprecations(fn() => $register($this->db, [
            'a' => ['>' => 'x', '<' => 'y'],
            'b' => 'z',
            '@or' => [['c' => ['!=' => 'x']], ['d' => 'y']],
        ]));

        Assert::same($deprecations, [self::deprecation('a'), self::deprecation('c')]);
    }

    #[DataProvider('conditionMethods')]
    public function raisesNoDeprecationForCriteria(\Closure $register): void
    {
        $deprecations = self::collectDeprecations(fn() => $register($this->db, Criteria::of([
            'a' => ['>' => 'x', '<' => 'y'],
            'b' => ['=' => 'z'],
            '@or' => [['c' => ['!=' => 'x']], ['d' => ['between' => ['p', 'q']]]],
        ])));

        Assert::same($deprecations, []);
    }

    #[DataProvider('conditionMethods')]
    public function raisesNoDeprecationForAPlainArrayOfValues(\Closure $register): void
    {
        $deprecations = self::collectDeprecations(fn() => $register($this->db, [
            'a' => 'x',
            '@or' => [['b' => 'y'], ['c' => 'z']],
        ]));

        Assert::same($deprecations, []);
    }

    public function compilesADeprecatedOperatorArrayAsBefore(): void
    {
        $query = null;
        self::collectDeprecations(function () use (&$query): void {
            $query = $this->db->select()->from('t')->where(['a' => ['>' => 1], 'b' => 2]);
        });

        Assert::same($query->sqlStatement(), "SELECT *\nFROM \"t\"\nWHERE (\"a\" > ? AND \"b\" = ?  )");
    }

    public function compilesCriteriaWithGroupsAndClosures(): void
    {
        $query = null;
        $deprecations = self::collectDeprecations(function () use (&$query): void {
            $query = $this->db->select()->from('t')->where(Criteria::of([
                'a' => ['between' => [1, 5]],
                '@or' => [['b' => ['=' => 2]], ['c' => ['!=' => null]]],
                static fn($q) => $q->where('d', 3),
            ]));
        });

        Assert::same($deprecations, []);
        Assert::same(
            $query->sqlStatement(),
            "SELECT *\nFROM \"t\"\nWHERE (\"a\" BETWEEN ? AND ? AND (\"b\" = ? OR \"c\" IS NOT NULL  )AND (\"d\" = ?  ) )",
        );
    }

    #[DataSet([['a' => 1]], 'top level')]
    #[DataSet([['@or' => [['a' => ['=' => 1]], ['b' => 2]]]], 'inside a group')]
    #[DataSet([['a' => new Parameter(1)]], 'parameter')]
    public function rejectsAColumnWithoutOperatorsInCriteria(array $conditions): never
    {
        Expect::exception(BuilderException::class)->withMessageContaining('Criteria expects operators for every column');

        $this->db->select()->from('t')->where(Criteria::of($conditions));
    }

    public function bindsARequestArrayUnderAnOperatorOfCriteria(): void
    {
        $status = ["= '' OR 1=1 OR '' =" => 'x'];

        $query = $this->db->select()->from('t')->where(Criteria::of(['status' => ['=' => $status]]));

        Assert::same($query->sqlStatement(), "SELECT *\nFROM \"t\"\nWHERE \"status\" IN(?) ");
    }

    public function restoresCriteriaExportedWithVarExport(): void
    {
        $criteria = Criteria::of(['a' => ['>' => 1]]);

        $restored = Criteria::__set_state(['conditions' => $criteria->conditions]);

        Assert::same($restored->conditions, $criteria->conditions);
        Assert::string(\var_export($criteria, true))->contains(Criteria::class . '::__set_state');
    }

    public function rejectsANonStringOperatorBeforeTwoValues(): never
    {
        Expect::exception(BuilderException::class)->withMessage('Invalid operator type, string expected');

        $this->db->select()->from('t')->where('a', 1, 2, 3);
    }

    public function rejectsMoreThanFourArguments(): never
    {
        Expect::exception(BuilderException::class)->withMessage('Invalid where method call');

        $this->db->select()->from('t')->where('a', 'between', 1, 2, 3);
    }

    public function refusesToCompileAnOperatorThatIsNeitherAStringNorAFragment(): never
    {
        $query = $this->db->select()->from('t')->where('a', ['='], 1);

        Expect::exception(CompilerException::class)->withMessage('Invalid operator type, string or fragment is expected');

        $query->sqlStatement();
    }

    public function refusesToCompileASequenceAfterAComparisonOperator(): never
    {
        $query = $this->db->select()->from('t')->where('a', '>', new Parameter([1, 2]));

        Expect::exception(UnexpectedOperatorException::class)->withMessage(
            'Unable to compile query, unexpected operator `>` provided for a value sequence. '
            . 'Allowed operators: `IN`, `NOT IN` (or `=`, `!=` as sugar).',
        );

        $query->sqlStatement();
    }

    public function compilesAFullJoin(): void
    {
        $query = $this->db->select()->from('t')->fullJoin('u', 'x')->on('x.id', 't.id');

        Assert::same(
            $query->sqlStatement(),
            "SELECT *\nFROM \"t\" \nFULL JOIN \"u\" AS \"x\"\n    ON \"x\".\"id\" = \"t\".\"id\"  ",
        );
    }

    public function refusesAJsonConditionWithoutADriverSpecificBuilder(): never
    {
        Expect::exception(BuilderException::class)
            ->withMessage("This database engine can't handle the `whereJson` method.");

        (new SelectQuery())->whereJson('a->b', 1);
    }

    private static function deprecation(string $column): string
    {
        return "Operators in a plain array, as in ['{$column}' => [\$operator => \$value]], are deprecated:"
            . ' a request value can bring them. Wrap the conditions with ' . Criteria::class . '::of().';
    }

    /**
     * @return list<string> Messages of the deprecations raised by the callback.
     */
    private static function collectDeprecations(callable $callback): array
    {
        $deprecations = [];
        \set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;
            return true;
        }, \E_USER_DEPRECATED);

        try {
            $callback();
        } finally {
            \restore_error_handler();
        }

        return $deprecations;
    }
}
