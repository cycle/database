<?php

/**
 * This file is part of Cycle ORM package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Query\Traits;

use Closure;
use Cycle\Database\Exception\BuilderException;
use Cycle\Database\Injection\Expression;
use Cycle\Database\Injection\FragmentInterface;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Injection\ParameterInterface;
use Cycle\Database\Query\ActiveQuery;

/**
 * Provides ability to generate QueryCompiler JOIN tokens including ON conditions and table/column
 * aliases.
 *
 * Simple joins (ON userID = users.id):
 * $select->join('LEFT', 'info', 'userID', 'users.id');
 * $select->leftJoin('info', 'userID', '=', 'users.id');
 * $select->rightJoin('info', ['userID' => 'users.id']);
 *
 * More complex ON conditions:
 * $select->leftJoin('info', function($select) {
 *      $select->on('userID', 'users.id')->orOn('userID', 'users.masterID');
 * });
 *
 * To specify on conditions outside join method use "on" methods.
 * $select->leftJoin('info')->on('userID', '=', 'users.id');
 *
 * On methods will only support conditions based on outer table columns. You can not use parametric
 * values here, use "on where" conditions instead.
 * $select->leftJoin('info')->on('userID', '=', 'users.id')->onWhere('value', 100);
 *
 * Arguments and syntax in "on" and "onWhere" conditions is identical to "where" method defined in
 * AbstractWhere.
 * Attention, "on" and "onWhere" conditions will be applied to last registered join only!
 *
 * You can also use table aliases and use them in conditions after:
 * $select->join('LEFT', 'info as i')->on('i.userID', 'users.id');
 * $select->join('LEFT', 'info as i', function($select) {
 *      $select->on('i.userID', 'users.id')->orOn('i.userID', 'users.masterID');
 * });
 *
 * @see AbstractWhere
 */
trait JoinTrait
{
    /**
     * Set of join tokens with on and on where conditions associated, must be supported by
     * QueryCompilers.
     */
    protected array $joinTokens = [];

    /**
     * Name/id of last join, every ON and ON WHERE call will be associated with this join.
     */
    private int|string|null $lastJoin = null;

    /**
     * Register new JOIN with specified type with set of on conditions (linking one table to
     * another, no parametric on conditions allowed here).
     *
     * @param ActiveQuery|string $type    Join type. Allowed values, LEFT, RIGHT, INNER and etc.
     * @param ActiveQuery|string $outer   Joined table name (without prefix), may include AS statement.
     * @param string             $alias   Joined table or query alias.
     * @param mixed              $on      Simplified on definition linking table names (no
     *                                    parameters allowed) or closure.
     *
     * @throws BuilderException
     * @psalm-taint-sink sql $type
     * @psalm-taint-sink sql $outer
     * @psalm-taint-sink sql $alias
     */
    public function join(
        ActiveQuery|string $type,
        ActiveQuery|string $outer,
        ?string $alias = null,
        mixed $on = null,
    ): self {
        $this->joinTokens[++$this->lastJoin] = [
            'outer' => $outer,
            'alias' => $alias,
            'type' => \strtoupper($type),
            'on' => [],
        ];

        if ($on === null) {
            return $this;
        }

        if (\is_array($on) && \array_is_list($on)) {
            return $this->on(...$on);
        }

        return $this->on($on);
    }

    /**
     * Register new INNER JOIN with set of on conditions (linking one table to another, no
     * parametric on conditions allowed here).
     *
     * @link http://www.w3schools.com/sql/sql_join_inner.asp
     * @see  join()
     *
     * @param ActiveQuery|string $outer Joined table name (without prefix), may include AS statement.
     * @param string             $alias Joined table or query alias.
     *
     * @throws BuilderException
     * @psalm-taint-sink sql $outer
     * @psalm-taint-sink sql $alias
     */
    public function innerJoin(ActiveQuery|string $outer, ?string $alias = null): self
    {
        $this->joinTokens[++$this->lastJoin] = [
            'outer' => $outer,
            'alias' => $alias,
            'type' => 'INNER',
            'on' => [],
        ];

        return $this;
    }

    /**
     * Register new RIGHT JOIN with set of on conditions (linking one table to another, no
     * parametric on conditions allowed here).
     *
     * @link http://www.w3schools.com/sql/sql_join_right.asp
     * @see  join()
     *
     * @param ActiveQuery|string $outer   Joined table name (without prefix), may include AS statement.
     * @param string             $alias   Joined table or query alias.
     * @param mixed              $on      Simplified on definition linking table names (no
     *                                    parameters allowed) or closure.
     *
     * @throws BuilderException
     * @psalm-taint-sink sql $outer
     * @psalm-taint-sink sql $alias
     */
    public function rightJoin(ActiveQuery|string $outer, ?string $alias = null, mixed $on = null): self
    {
        $this->joinTokens[++$this->lastJoin] = [
            'outer' => $outer,
            'alias' => $alias,
            'type' => 'RIGHT',
            'on' => [],
        ];

        return $this;
    }

    /**
     * Register new LEFT JOIN with set of on conditions (linking one table to another, no
     * parametric
     * on conditions allowed here).
     *
     * @link http://www.w3schools.com/sql/sql_join_left.asp
     * @see  join()
     *
     * @param ActiveQuery|string $outer Joined table name (without prefix), may include AS statement.
     * @param string             $alias Joined table or query alias.
     *
     * @throws BuilderException
     * @psalm-taint-sink sql $outer
     * @psalm-taint-sink sql $alias
     */
    public function leftJoin(ActiveQuery|string $outer, ?string $alias = null): self
    {
        $this->joinTokens[++$this->lastJoin] = [
            'outer' => $outer,
            'alias' => $alias,
            'type' => 'LEFT',
            'on' => [],
        ];

        return $this;
    }

    /**
     * Register new FULL JOIN with set of on conditions (linking one table to another, no
     * parametric
     * on conditions allowed here).
     *
     * @link http://www.w3schools.com/sql/sql_join_full.asp
     * @see  join()
     *
     * @param ActiveQuery|string $outer Joined table name (without prefix), may include AS statement.
     * @param string             $alias Joined table or query alias.
     *
     * @return $this
     * @throws BuilderException
     *
     * @psalm-taint-sink sql $outer
     * @psalm-taint-sink sql $alias
     */
    public function fullJoin(ActiveQuery|string $outer, ?string $alias = null): self
    {
        $this->joinTokens[++$this->lastJoin] = [
            'outer' => $outer,
            'alias' => $alias,
            'type' => 'FULL',
            'on' => [],
        ];

        return $this;
    }

    /**
     * Simple ON condition with various set of arguments. Can only be used to link column values
     * together, no parametric values allowed.
     *
     * @param mixed ...$args [(column, outer column), (column, operator, outer column)]
     *
     * @throws BuilderException
     */
    public function on(mixed ...$args): self
    {
        $this->registerToken(
            'AND',
            $args,
            $this->joinTokens[$this->lastJoin]['on'],
            $this->onWrapper(),
        );

        return $this;
    }

    /**
     * Simple AND ON condition with various set of arguments. Can only be used to link column values
     * together, no parametric values allowed.
     *
     * @param mixed ...$args [(column, outer column), (column, operator, outer column)]
     *
     * @throws BuilderException
     */
    public function andOn(mixed ...$args): self
    {
        $this->registerToken(
            'AND',
            $args,
            $this->joinTokens[$this->lastJoin]['on'],
            $this->onWrapper(),
        );

        return $this;
    }

    /**
     * Simple OR ON condition with various set of arguments. Can only be used to link column values
     * together, no parametric values allowed.
     *
     * @param mixed ...$args [(column, outer column), (column, operator, outer column)]
     *
     * @throws BuilderException
     */
    public function orOn(mixed ...$args): self
    {
        $this->registerToken(
            'OR',
            $args,
            $this->joinTokens[$this->lastJoin]['on'],
            $this->onWrapper(),
        );

        return $this;
    }

    /**
     * Simple ON WHERE condition with various set of arguments. You can use parametric values in
     * such methods.
     *
     * @param mixed ...$args [(column, value), (column, operator, value)]
     *
     * @throws BuilderException
     *
     * @see AbstractWhere
     */
    public function onWhere(mixed ...$args): self
    {
        $this->registerToken(
            'AND',
            $args,
            $this->joinTokens[$this->lastJoin]['on'],
            $this->onWhereWrapper(),
        );

        return $this;
    }

    /**
     * Simple AND ON WHERE condition with various set of arguments. You can use parametric values in
     * such methods.
     *
     * @param mixed ...$args [(column, value), (column, operator, value)]
     *
     * @throws BuilderException
     *
     * @see AbstractWhere
     */
    public function andOnWhere(mixed ...$args): self
    {
        $this->registerToken(
            'AND',
            $args,
            $this->joinTokens[$this->lastJoin]['on'],
            $this->onWhereWrapper(),
        );

        return $this;
    }

    /**
     * Simple OR ON WHERE condition with various set of arguments. You can use parametric values in
     * such methods.
     *
     * @param mixed ...$args [(column, value), (column, operator, value)]
     *
     * @throws BuilderException
     *
     * @see AbstractWhere
     */
    public function orOnWhere(mixed ...$args): self
    {
        $this->registerToken(
            'OR',
            $args,
            $this->joinTokens[$this->lastJoin]['on'],
            $this->onWhereWrapper(),
        );

        return $this;
    }

    /**
     * Wrap all currently registered ON conditions of the last registered JOIN into a single
     * nested AND-group. Mirror of {@see WhereTrait::wrapWhere()} for JOIN ON tokens.
     *
     * After the call, the last JOIN's ON-state holds exactly one top-level token — a nested
     * group containing everything added before. Subsequent `onWhere/orOnWhere/...` calls
     * append at the top level alongside this group:
     *
     *     $q->leftJoin('posts')->on('posts.user_id', 'users.id')
     *       ->onWhere('posts.published', true)
     *       ->orOnWhere('posts.featured', true)
     *       ->wrapOnWhere()
     *       ->onWhere('posts.archived', false);
     *     // ... LEFT JOIN posts ON posts.user_id = users.id
     *     //     AND (posts.published = ? OR posts.featured = ?)
     *     //     AND posts.archived = ?
     *
     * No-op when no JOIN has been registered yet, or when the last JOIN has no ON tokens.
     *
     * Typical use case: ORM scopes attached to joined relation loaders that must stay
     * protected from a later `orOnWhere` added by user code.
     *
     * @return $this|self
     */
    public function wrapOnWhere(): self
    {
        if (
            $this->lastJoin === null
            || !isset($this->joinTokens[$this->lastJoin]['on'])
            || $this->joinTokens[$this->lastJoin]['on'] === []
        ) {
            return $this;
        }

        $this->joinTokens[$this->lastJoin]['on'] = [
            ['AND', '('],
            ...$this->joinTokens[$this->lastJoin]['on'],
            ['', ')'],
        ];

        return $this;
    }

    /**
     * Convert various amount of where function arguments into valid where token.
     *
     * @param array $params Set of parameters collected from where functions.
     * @param array $tokens Array to aggregate compiled tokens. Reference.
     * @param callable $wrapper Callback or closure used to wrap/collect every potential parameter.
     * @psalm-param non-empty-string $boolean Boolean joiner (AND | OR).
     *
     * @throws BuilderException
     */
    abstract protected function registerToken(
        string $boolean,
        array $params,
        array &$tokens,
        callable $wrapper,
    );

    /**
     * Convert parameters used in JOIN ON statements into sql expressions.
     */
    private function onWrapper(): \Closure
    {
        return static fn($parameter) =>
            $parameter instanceof FragmentInterface || $parameter instanceof ParameterInterface
                ? $parameter
                : new Expression($parameter);
    }

    /**
     * Applied to every potential parameter while ON WHERE tokens generation.
     */
    private function onWhereWrapper(): \Closure
    {
        return static function ($parameter) {
            \is_array($parameter) and throw new BuilderException('Arrays must be wrapped with Parameter instance');

            //Wrapping all values with ParameterInterface
            return !$parameter instanceof ParameterInterface && !$parameter instanceof FragmentInterface
                ? new Parameter($parameter)
                : $parameter;
        };
    }
}
