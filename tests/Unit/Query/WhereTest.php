<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Query;

use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\Database;
use Cycle\Database\Driver\SQLite\SQLiteDriver;
use Cycle\Database\Exception\BuilderException;
use Cycle\Database\Exception\CompilerException;
use Cycle\Database\Exception\CompilerException\UnexpectedOperatorException;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Query\SelectQuery;
use Testo\Assert;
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
        $query = $this->db->select()->from('t')->where(['a' => [$operator => 1]]);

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
        $builds = [
            fn() => $this->db->select()->from('t')->where(['a' => [$operator => 1]]),
            fn() => $this->db->select()->from('t')->where(['a' => ['>' => 1, $operator => 2]]),
            fn() => $this->db->select()->from('t')->where(['@or' => [['a' => [$operator => 1]], ['b' => 2]]]),
            fn() => $this->db->select()->from('t')->having(['a' => [$operator => 1]]),
            fn() => $this->db->select()->from('t')->join('LEFT', 'u')->on(['u.a' => [$operator => 't.a']]),
            fn() => $this->db->update('t', ['a' => 1])->where(['a' => [$operator => 1]]),
            fn() => $this->db->delete('t')->where(['a' => [$operator => 1]]),
        ];

        $rejected = 0;
        foreach ($builds as $build) {
            try {
                $build();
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
}
