<?php

/**
 * This file is part of Cycle ORM package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver;

use Cycle\Database\Exception\CompilerException;
use Cycle\Database\Injection\FragmentInterface;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Injection\ParameterInterface;
use Cycle\Database\Query\ConflictAction;
use Cycle\Database\Query\OnConflict;
use Cycle\Database\Query\QueryParameters;

abstract class Compiler implements CompilerInterface
{
    protected const ORDER_OPTIONS = ['ASC', 'DESC'];

    /**
     * Separator between a table or a derived table and its alias.
     *
     * @var non-empty-string
     */
    protected const TABLE_ALIAS = ' AS ';

    private Quoter $quoter;

    /**
     * @psalm-param non-empty-string $quotes
     */
    public function __construct(string $quotes = '""')
    {
        $this->quoter = new Quoter('', $quotes, static::TABLE_ALIAS);
    }

    /**
     * @psalm-param non-empty-string $identifier
     *
     * @psalm-return non-empty-string
     */
    public function quoteIdentifier(string $identifier): string
    {
        return $this->quoter->identifier($identifier);
    }

    /**
     * @psalm-return non-empty-string
     */
    public function compile(
        QueryParameters $params,
        string $prefix,
        FragmentInterface $fragment,
    ): string {
        return $this->fragment(
            $params,
            $this->quoter->withPrefix($prefix),
            $fragment,
            false,
        );
    }

    /**
     * @psalm-return non-empty-string
     */
    public function hashLimit(QueryParameters $params, array $tokens): string
    {
        if ($tokens['limit'] !== null) {
            $params->push(new Parameter($tokens['limit']));
        }

        if ($tokens['offset'] !== null) {
            $params->push(new Parameter($tokens['offset']));
        }

        return '_' . ($tokens['limit'] === null) . '_' . ($tokens['offset'] === null);
    }

    /**
     * @psalm-return non-empty-string
     */
    protected function fragment(
        QueryParameters $params,
        Quoter $q,
        FragmentInterface $fragment,
        bool $nestedQuery = true,
    ): string {
        $tokens = $fragment->getTokens();

        switch ($fragment->getType()) {
            case self::FRAGMENT:
                foreach ($tokens['parameters'] as $param) {
                    $params->push($param);
                }

                return $tokens['fragment'];

            case self::EXPRESSION:
                foreach ($tokens['parameters'] as $param) {
                    $params->push($param);
                }

                return $q->quote($tokens['expression']);

            case self::JSON_EXPRESSION:
                foreach ($tokens['parameters'] as $param) {
                    $params->push($param);
                }

                return $tokens['expression'];

            case self::INSERT_QUERY:
                return $this->insertQuery($params, $q, $tokens);

            case self::UPSERT_QUERY:
                return $this->upsertQuery($params, $q, $tokens);

            case self::SELECT_QUERY:
                if ($nestedQuery) {
                    if ($fragment->getPrefix() !== null) {
                        $q = $q->withPrefix(
                            $fragment->getPrefix(),
                            true,
                        );
                    }

                    return \sprintf(
                        '(%s)',
                        $this->selectQuery($params, $q, $tokens),
                    );
                }

                return $this->selectQuery($params, $q, $tokens);

            case self::SUBQUERY:
                return  $this->subQuery($params, $q, $tokens);

            case self::UPDATE_QUERY:
                return $this->updateQuery($params, $q, $tokens);

            case self::DELETE_QUERY:
                return $this->deleteQuery($params, $q, $tokens);
        }

        throw new CompilerException(
            \sprintf(
                'Unknown fragment type %s',
                $fragment->getType(),
            ),
        );
    }

    /**
     * Append a `RETURNING` clause to the given query when the `return` token is set.
     *
     * Shared by the dialects using the Postgres-compatible syntax (Postgres, SQLite); dialects
     * with a different syntax (e.g. SQL Server `OUTPUT`) render it on their own.
     *
     * @psalm-return non-empty-string
     */
    protected function appendReturning(QueryParameters $params, Quoter $q, string $query, array $tokens): string
    {
        if (empty($tokens['return'])) {
            return $query;
        }

        return \sprintf(
            '%s RETURNING %s',
            $query,
            \implode(',', \array_map(
                fn(string|FragmentInterface|null $return) => $return instanceof FragmentInterface
                    ? $this->fragment($params, $q, $return)
                    : $this->quoteIdentifier($return),
                $tokens['return'],
            )),
        );
    }

    /**
     * @psalm-return non-empty-string
     */
    protected function insertQuery(QueryParameters $params, Quoter $q, array $tokens): string
    {
        $values = [];
        foreach ($tokens['values'] as $value) {
            $values[] = $this->value($params, $q, $value);
        }

        if ($tokens['columns'] === []) {
            return \sprintf(
                'INSERT INTO %s DEFAULT VALUES',
                $this->name($params, $q, $tokens['table'], true),
            );
        }

        return \sprintf(
            'INSERT INTO %s (%s) VALUES %s',
            $this->name($params, $q, $tokens['table'], true),
            $this->columns($params, $q, $tokens['columns']),
            \implode(', ', $values),
        );
    }

    /**
     * Compile UPSERT (INSERT ... ON CONFLICT ...) for Postgres/SQLite-compatible dialects.
     *
     * @param array{
     *     table: non-empty-string,
     *     columns: list<non-empty-string>,
     *     values: list<mixed>,
     *     onConflict: OnConflict,
     * } $tokens
     *
     * @return non-empty-string
     */
    protected function upsertQuery(QueryParameters $params, Quoter $q, array $tokens): string
    {
        $onConflict = $this->requireOnConflict($tokens);

        if ($tokens['columns'] === []) {
            throw new CompilerException('Upsert query must define at least one column.');
        }

        $target = $onConflict->getTarget();
        if ($target === []) {
            throw new CompilerException('Upsert query must define a conflict target.');
        }

        $values = [];
        foreach ($tokens['values'] as $value) {
            $values[] = $this->value($params, $q, $value);
        }

        $head = \sprintf(
            'INSERT INTO %s (%s) VALUES %s ON CONFLICT %s',
            $this->name($params, $q, $tokens['table'], true),
            $this->columns($params, $q, $tokens['columns']),
            \implode(', ', $values),
            $this->conflictTarget($params, $q, $onConflict),
        );

        if ($onConflict->getAction() === ConflictAction::Nothing) {
            return $head . ' DO NOTHING';
        }

        $updates = $this->upsertUpdateClause(
            $params,
            $q,
            $tokens['columns'],
            $target,
            $onConflict->getUpdate(),
            'EXCLUDED',
        );

        return $head . ' DO UPDATE SET ' . $updates;
    }

    /**
     * Render the conflict target after `ON CONFLICT`: `(col, ...)`, plus — on drivers
     * that inherit the Postgres inference clause — an index predicate
     * `(col, ...) WHERE <predicate>`. Driver compilers override to extend it.
     *
     * @psalm-return non-empty-string
     */
    protected function conflictTarget(QueryParameters $params, Quoter $q, OnConflict $onConflict): string
    {
        return '(' . $this->columns($params, $q, $onConflict->getTarget()) . ')';
    }

    protected function requireOnConflict(array $tokens): OnConflict
    {
        $onConflict = $tokens['onConflict'] ?? null;
        $onConflict instanceof OnConflict or throw new CompilerException(
            'Upsert query requires onConflict state to be configured.',
        );

        return $onConflict;
    }

    /**
     * Build the column-assignment list for a DO UPDATE / ON DUPLICATE KEY UPDATE clause.
     *
     * @param list<string>                            $insertedColumns Columns from the INSERT column list.
     * @param list<string>                            $target          Conflict target columns (excluded from auto-update list).
     * @param list<string>|array<string, mixed>|null  $update          Update spec (null = all, list = subset, map = expressions).
     * @param string                                  $sourceAlias     Pseudo-table name for source row (EXCLUDED, new_row, source).
     * @param string|null                             $targetAlias     If non-null, qualifies each LHS column with `<targetAlias>.col` (used by MERGE).
     *
     * @psalm-return non-empty-string
     */
    protected function upsertUpdateClause(
        QueryParameters $params,
        Quoter $q,
        array $insertedColumns,
        array $target,
        null|array $update,
        string $sourceAlias,
        ?string $targetAlias = null,
    ): string {
        // EXCLUDED is a Postgres/SQLite keyword pseudo-table, not a real alias: it must
        // stay unquoted (Postgres rejects the quoted "EXCLUDED" with "missing FROM-clause
        // entry"). MySQL/SQLServer pass real aliases (new_row/source) that are quoted.
        $source = $sourceAlias === 'EXCLUDED' ? 'EXCLUDED' : $this->quoteIdentifier($sourceAlias);
        $targetPrefix = $targetAlias !== null ? $this->quoteIdentifier($targetAlias) . '.' : '';

        if ($update === null) {
            $columns = \array_values(\array_diff($insertedColumns, $target));
            $columns === [] and $columns = $insertedColumns;

            return $this->upsertAssignmentsFromSource($params, $q, $columns, $source, $targetPrefix);
        }

        if (\array_is_list($update)) {
            /** @var list<string> $update */
            return $this->upsertAssignmentsFromSource($params, $q, $update, $source, $targetPrefix);
        }

        $parts = [];
        foreach ($update as $column => $value) {
            $parts[] = \sprintf(
                '%s%s = %s',
                $targetPrefix,
                $this->name($params, $q, $column),
                $this->value($params, $q, $value),
            );
        }

        return \implode(', ', $parts);
    }

    /**
     * @psalm-return non-empty-string
     */
    protected function selectQuery(QueryParameters $params, Quoter $q, array $tokens): string
    {
        // This statement(s) parts should be processed first to define set of table and column aliases
        $tables = [];
        foreach ($tokens['from'] as $table) {
            $tables[] = $this->name($params, $q, $table, true);
        }
        foreach ($tokens['join'] as $join) {
            $this->nameWithAlias(new QueryParameters(), $q, $join['outer'], $join['alias'], true);
        }

        return \sprintf(
            "SELECT%s %s\nFROM %s%s%s%s%s%s%s%s%s%s%s",
            $this->optional(' ', $this->distinct($params, $q, $tokens['distinct'])),
            $this->columns($params, $q, $tokens['columns']),
            \implode(', ', $tables),
            $this->optional(' ', $this->joins($params, $q, $tokens['join']), ' '),
            $this->optional("\nWHERE", $this->where($params, $q, $tokens['where'])),
            $this->optional("\nGROUP BY", $this->groupBy($params, $q, $tokens['groupBy']), ' '),
            $this->optional("\nHAVING", $this->where($params, $q, $tokens['having'])),
            $this->optional("\n", $this->unions($params, $q, $tokens['union'])),
            $this->optional("\n", $this->intersects($params, $q, $tokens['intersect'])),
            $this->optional("\n", $this->excepts($params, $q, $tokens['except'])),
            $this->optional("\nORDER BY", $this->orderBy($params, $q, $tokens['orderBy'])),
            $this->optional("\n", $this->limit($params, $q, $tokens['limit'], $tokens['offset'])),
            $this->optional(' ', $tokens['forUpdate'] ? 'FOR UPDATE' : ''),
        );
    }

    protected function subQuery(QueryParameters $params, Quoter $q, array $tokens): string
    {
        return \sprintf(
            '( %s )%s%s',
            $this->selectQuery($params, $q, $tokens),
            static::TABLE_ALIAS,
            $q->quote($tokens['alias']),
        );
    }

    protected function distinct(QueryParameters $params, Quoter $q, string|bool|array $distinct): string
    {
        return $distinct === false ? '' : 'DISTINCT';
    }

    protected function joins(QueryParameters $params, Quoter $q, array $joins): string
    {
        $statement = '';
        foreach ($joins as $join) {
            $statement .= \sprintf(
                \str_contains($join['type'], 'JOIN') ? "\n%s %s" : "\n%s JOIN %s",
                $join['type'],
                $this->nameWithAlias($params, $q, $join['outer'], $join['alias'], true),
            );

            $statement .= $this->optional(
                "\n    ON",
                $this->where($params, $q, $join['on']),
            );
        }

        return $statement;
    }

    protected function unions(QueryParameters $params, Quoter $q, array $unions): string
    {
        if ($unions === []) {
            return '';
        }

        $statement = '';
        foreach ($unions as $union) {
            $select = $this->fragment($params, $q, $union[1]);

            if ($union[0] !== '') {
                //First key is union type, second united query (no need to share compiler)
                $statement .= "\nUNION {$union[0]}\n{$select}";
            } else {
                //No extra space
                $statement .= "\nUNION \n{$select}";
            }
        }

        return \ltrim($statement, "\n");
    }

    protected function intersects(QueryParameters $params, Quoter $q, array $intersects): string
    {
        if ($intersects === []) {
            return '';
        }

        $statement = '';
        foreach ($intersects as $intersect) {
            $select = $this->fragment($params, $q, $intersect[1]);

            if ($intersect[0] !== '') {
                //First key is intersect type, second intersected query (no need to share compiler)
                $statement .= "\nINTERSECT {$intersect[0]}\n{$select}";
            } else {
                //No extra space
                $statement .= "\nINTERSECT \n{$select}";
            }
        }

        return \ltrim($statement, "\n");
    }

    protected function excepts(QueryParameters $params, Quoter $q, array $excepts): string
    {
        if ($excepts === []) {
            return '';
        }

        $statement = '';
        foreach ($excepts as $except) {
            $select = $this->fragment($params, $q, $except[1]);

            if ($except[0] !== '') {
                //First key is except type, second excepted query (no need to share compiler)
                $statement .= "\nEXCEPT {$except[0]}\n{$select}";
            } else {
                //No extra space
                $statement .= "\nEXCEPT \n{$select}";
            }
        }

        return \ltrim($statement, "\n");
    }

    protected function orderBy(QueryParameters $params, Quoter $q, array $orderBy): string
    {
        $result = [];
        foreach ($orderBy as $order) {
            if (\is_string($order[0]) && $this->isJsonPath($order[0])) {
                $order[0] = $this->compileJsonOrderBy($order[0]);
            }

            if ($order[1] === null) {
                $result[] = $this->name($params, $q, $order[0]);
                continue;
            }

            $direction = \strtoupper($order[1]);

            \in_array($direction, static::ORDER_OPTIONS) or throw new CompilerException(
                \sprintf(
                    'Invalid sorting direction, only `%s` are allowed',
                    \implode('`, `', static::ORDER_OPTIONS),
                ),
            );

            $result[] = $this->name($params, $q, $order[0]) . ' ' . $direction;
        }

        return \implode(', ', $result);
    }

    protected function groupBy(QueryParameters $params, Quoter $q, array $groupBy): string
    {
        $result = [];
        foreach ($groupBy as $identifier) {
            $result[] = $this->name($params, $q, $identifier);
        }

        return \implode(', ', $result);
    }

    abstract protected function limit(
        QueryParameters $params,
        Quoter $q,
        ?int $limit = null,
        ?int $offset = null,
    ): string;

    protected function updateQuery(
        QueryParameters $parameters,
        Quoter $quoter,
        array $tokens,
    ): string {
        $values = [];
        foreach ($tokens['values'] as $column => $value) {
            $values[] = \sprintf(
                '%s = %s',
                $this->name($parameters, $quoter, $column),
                $this->value($parameters, $quoter, $value),
            );
        }

        return \sprintf(
            "UPDATE %s\nSET %s%s",
            $this->name($parameters, $quoter, $tokens['table'], true),
            \trim(\implode(', ', $values)),
            $this->optional("\nWHERE", $this->where($parameters, $quoter, $tokens['where'])),
        );
    }

    /**
     * @psalm-return non-empty-string
     */
    protected function deleteQuery(
        QueryParameters $parameters,
        Quoter $quoter,
        array $tokens,
    ): string {
        return \sprintf(
            'DELETE FROM %s%s',
            $this->name($parameters, $quoter, $tokens['table'], true),
            $this->optional(
                "\nWHERE",
                $this->where($parameters, $quoter, $tokens['where']),
            ),
        );
    }

    /**
     * @param mixed $name
     * @psalm-return non-empty-string
     */
    protected function name(QueryParameters $params, Quoter $q, $name, bool $table = false): string
    {
        if ($name instanceof FragmentInterface) {
            return $this->fragment($params, $q, $name);
        }

        if ($name instanceof ParameterInterface) {
            return $this->value($params, $q, $name);
        }

        return $q->quote($name, $table);
    }

    /**
     * @param mixed $name
     * @psalm-return non-empty-string
     */
    protected function nameWithAlias(
        QueryParameters $params,
        Quoter $q,
        $name,
        ?string $alias = null,
        bool $table = false,
    ): string {
        $quotedName = $this->name($params, $q, $name, $table);

        if ($alias !== null) {
            $q->registerAlias($alias, (string) $name);

            $quotedName .= ($table ? static::TABLE_ALIAS : ' AS ') . $this->name($params, $q, $alias);
        }

        return $quotedName;
    }

    /**
     * @psalm-return non-empty-string
     */
    protected function columns(QueryParameters $params, Quoter $q, array $columns, int $maxLength = 180): string
    {
        // let's quote every identifier
        $columns = \array_map(
            function ($column) use ($params, $q) {
                return $this->name($params, $q, $column);
            },
            $columns,
        );

        return \wordwrap(\implode(', ', $columns), $maxLength);
    }

    /**
     * @param mixed $value
     * @psalm-return non-empty-string
     */
    protected function value(QueryParameters $params, Quoter $q, $value): string
    {
        if ($value instanceof FragmentInterface) {
            return $this->fragment($params, $q, $value);
        }

        if (!$value instanceof ParameterInterface) {
            $value = new Parameter($value);
        }

        if ($value->isArray()) {
            $values = [];
            foreach ($value->getValue() as $child) {
                $values[] = $this->value($params, $q, $child);
            }

            return '(' . \implode(', ', $values) . ')';
        }

        $params->push($value);

        return '?';
    }

    protected function where(QueryParameters $params, Quoter $q, array $tokens): string
    {
        if ($tokens === []) {
            return '';
        }

        $statement = '';

        $activeGroup = true;
        foreach ($tokens as $condition) {
            // OR/AND keyword
            [$boolean, $context] = $condition;

            // first condition in group/query, no any AND, OR required
            if ($activeGroup) {
                // first condition can have a `NOT` keyword (WHERE NOT ...)
                if (\str_contains(\strtoupper($boolean), 'NOT')) {
                    $statement .= 'NOT';
                    $statement .= ' ';
                }

                // next conditions require AND or OR
                $activeGroup = false;
            } else {
                $statement .= $boolean;
                $statement .= ' ';
            }

            /*
             * When context is string it usually represent control keyword/syntax such as opening
             * or closing braces.
             */
            if (\is_string($context)) {
                if ($context === '(') {
                    // new where group.
                    $activeGroup = true;
                }

                $statement .= $context;
                continue;
            }

            if ($context instanceof FragmentInterface) {
                $statement .= $this->fragment($params, $q, $context);
                $statement .= ' ';
                continue;
            }

            // identifier can be column name, expression or even query builder
            $statement .= $this->name($params, $q, $context[0]);
            $statement .= ' ';
            $statement .= $this->condition($params, $q, $context);
            $statement .= ' ';
        }

        $activeGroup and throw new CompilerException('Unable to build where statement, unclosed where group');

        if (\trim($statement, ' ()') === '') {
            return '';
        }

        return $statement;
    }

    /**
     * @psalm-return non-empty-string
     */
    protected function condition(QueryParameters $params, Quoter $q, array $context): string
    {
        $operator = $context[1];
        $value = $context[2];

        if ($operator instanceof FragmentInterface) {
            $operator = $this->fragment($params, $q, $operator);
        } elseif (!\is_string($operator)) {
            throw new CompilerException('Invalid operator type, string or fragment is expected');
        }

        if ($value instanceof FragmentInterface) {
            return $operator . ' ' . $this->fragment($params, $q, $value);
        }

        if (!$value instanceof ParameterInterface) {
            throw new CompilerException('Invalid value format, fragment or parameter is expected');
        }

        $placeholder = '?';
        if ($value->isArray()) {
            return $this->arrayToInOperator($params, $q, $value->getValue(), match (\strtoupper($operator)) {
                'IN', '=' => true,
                'NOT IN', '!=' => false,
                default => throw CompilerException\UnexpectedOperatorException::sequence($operator),
            });
        }

        if ($value->isNull()) {
            if ($operator === '=') {
                $operator = 'IS';
            } elseif ($operator === '!=') {
                $operator = 'IS NOT';
            }

            $placeholder = 'NULL';
        } else {
            $params->push($value);
        }

        if ($operator === 'BETWEEN' || $operator === 'NOT BETWEEN') {
            $params->push($context[3]);

            // possibly support between nested queries
            return $operator . ' ? AND ?';
        }

        return $operator . ' ' . $placeholder;
    }

    /**
     * Combine expression with prefix/postfix (usually SQL keyword) but only if expression is not
     * empty.
     */
    protected function optional(string $prefix, string $expression, string $postfix = ''): string
    {
        if ($expression === '') {
            return '';
        }

        if ($prefix !== "\n" && $prefix !== ' ') {
            $prefix .= ' ';
        }

        return $prefix . $expression . $postfix;
    }

    protected function isJsonPath(string $column): bool
    {
        return \str_contains($column, '->');
    }

    /**
     * Each driver must override this method and implement sorting by JSON column.
     */
    protected function compileJsonOrderBy(string $path): string|FragmentInterface
    {
        return $path;
    }

    /**
     * @param list<string> $columns
     *
     * @psalm-return non-empty-string
     */
    private function upsertAssignmentsFromSource(
        QueryParameters $params,
        Quoter $q,
        array $columns,
        string $quotedSourceAlias,
        string $targetPrefix,
    ): string {
        $parts = \array_map(
            function (string $column) use ($params, $q, $quotedSourceAlias, $targetPrefix) {
                $name = $this->name($params, $q, $column);
                return \sprintf('%s%s = %s.%s', $targetPrefix, $name, $quotedSourceAlias, $name);
            },
            $columns,
        );

        return \implode(', ', $parts);
    }

    private function arrayToInOperator(QueryParameters $params, Quoter $q, array $values, bool $in): string
    {
        $operator = $in ? 'IN' : 'NOT IN';

        $placeholders = $simpleParams = [];
        foreach ($values as $value) {
            if ($value instanceof FragmentInterface) {
                $placeholders[] = $this->fragment($params, $q, $value);
            } else {
                $placeholders[] = '?';
                $simpleParams[] = $value;
            }
        }
        if ($simpleParams !== []) {
            $params->push(new Parameter($simpleParams));
        }

        return \sprintf('%s(%s)', $operator, \implode(',', $placeholders));
    }
}
