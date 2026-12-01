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
use Cycle\Database\Injection\Expression;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\FragmentInterface;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Injection\ParameterInterface;
use Cycle\Database\Query\OnConflict;
use Cycle\Database\Query\OnConflictWithPredicate;
use Cycle\Database\Query\QueryInterface;
use Cycle\Database\Query\QueryParameters;

/**
 * Caches calculated queries. Code in this class is performance optimized.
 *
 * A query is keyed by a hash of its tokens, and hashing pushes the parameters the query binds. So each hash
 * method follows its counterpart in {@see Compiler}: two queries that compile differently must never share a
 * key, and the parameters must come in the order the compiler pushes them.
 */
final class CompilerCache implements CompilerInterface
{
    private array $cache = [];

    public function __construct(
        private CachingCompilerInterface $compiler,
    ) {}

    /**
     * @psalm-param non-empty-string $identifier
     */
    public function quoteIdentifier(string $identifier): string
    {
        return $this->compiler->quoteIdentifier($identifier);
    }

    /**
     * @psalm-return non-empty-string
     */
    public function compile(QueryParameters $params, string $prefix, FragmentInterface $fragment): string
    {
        $tokens = $fragment->getTokens();
        $hash = match ($fragment->getType()) {
            self::SELECT_QUERY => $this->hashSelectQuery($params, $tokens),
            // A multi-row insert binds as many rows as it has: it compiles every time.
            self::INSERT_QUERY => \count($tokens['values']) === 1 ? $this->hashInsertQuery($params, $tokens) : null,
            self::UPSERT_QUERY => \count($tokens['values']) === 1 ? $this->hashUpsertQuery($params, $tokens) : null,
            self::UPDATE_QUERY => $this->hashUpdateQuery($params, $tokens),
            self::DELETE_QUERY => $this->hashDeleteQuery($params, $tokens),
            default => null,
        };

        if ($hash === null) {
            return $this->compiler->compile($params, $prefix, $fragment);
        }

        return $this->cache[$this->hashName($prefix) . $hash] ??= $this->compiler->compile(
            new QueryParameters(),
            $prefix,
            $fragment,
        );
    }

    /**
     * @psalm-return non-empty-string
     */
    protected function hashUpdateQuery(QueryParameters $params, array $tokens): string
    {
        $hash = 'up_' . $this->hashName((string) $tokens['table']);
        foreach ($tokens['values'] as $column => $value) {
            $hash .= $this->hashName((string) $column) . $this->hashValue($params, $value) . ',';
        }

        if ($tokens['where'] !== []) {
            $hash .= 'w' . $this->hashWhere($params, $tokens['where']);
        }

        return $hash;
    }

    /**
     * @psalm-return non-empty-string
     */
    protected function hashDeleteQuery(QueryParameters $params, array $tokens): string
    {
        $hash = 'd_' . $this->hashName((string) $tokens['table']);
        if ($tokens['where'] !== []) {
            $hash .= 'w' . $this->hashWhere($params, $tokens['where']);
        }

        return $hash;
    }

    /**
     * @psalm-return non-empty-string
     */
    protected function hashInsertQuery(QueryParameters $params, array $tokens): string
    {
        foreach ((array) ($tokens['return'] ?? []) as $return) {
            if ($return instanceof FragmentInterface) {
                foreach ($return->getTokens()['parameters'] as $param) {
                    $params->push($param);
                }
            }
        }

        $hash = \sprintf(
            'i_%s%s_r%s',
            $tokens['table'],
            \implode('_', $tokens['columns']),
            \implode('_', (array) ($tokens['return'] ?? [])),
        );
        foreach ($tokens['values'] as $value) {
            if ($value instanceof FragmentInterface) {
                if ($value instanceof Expression || $value instanceof Fragment) {
                    foreach ($tokens['parameters'] as $param) {
                        $params->push($param);
                    }
                }

                $hash .= $value;
                continue;
            }

            if (!$value instanceof ParameterInterface) {
                $value = new Parameter($value);
            }

            if ($value->isArray()) {
                foreach ($value->getValue() as $child) {
                    if ($child instanceof FragmentInterface) {
                        if ($child instanceof \Stringable) {
                            $hash .= '_F_' . $child;
                        }
                        continue;
                    }

                    if (!$child instanceof ParameterInterface) {
                        $child = new Parameter($child);
                    }

                    $params->push($child);
                }

                $hash .= 'P?';
                continue;
            }

            $params->push($value);
            $hash .= 'P?';
        }

        return $hash;
    }

    /**
     * @psalm-return non-empty-string
     */
    protected function hashUpsertQuery(QueryParameters $params, array $tokens): string
    {
        $hash = 'u_' . $this->hashInsertQuery($params, $tokens);

        $onConflict = $tokens['onConflict'] ?? null;
        if (!$onConflict instanceof OnConflict) {
            return $hash;
        }

        // The index-inference predicate is rendered between the conflict target and
        // DO UPDATE, so its parameters must be pushed before the update parameters.
        // Reuse the regular where-hasher to keep that order identical to Compiler::where().
        if ($onConflict instanceof OnConflictWithPredicate && ($predicate = $onConflict->getIndexPredicate()) !== []) {
            $hash .= '_w' . $this->hashWhere($params, $predicate);
        }

        // Driver-specific subclasses extend getCacheKey() to append their own fields
        // and push any embedded fragment parameters via $params.
        return $hash . '_oc' . $onConflict->getCacheKey($params);
    }

    /**
     * Follows {@see Compiler::selectQuery()}: tables, columns, joins, conditions and set operations bind
     * their parameters before the order and the limit.
     *
     * @psalm-return non-empty-string
     */
    protected function hashSelectQuery(QueryParameters $params, array $tokens): string
    {
        // stable part of hash
        if (\is_array($tokens['distinct']) && isset($tokens['distinct']['on'])) {
            $hash = 's_' . $tokens['forUpdate'] . '_on_' . $tokens['distinct']['on'];
        } else {
            $hash = 's_' . $tokens['forUpdate'] . '_' . $tokens['distinct'];
        }

        // A plain name is hashed in place, see hashName(): this runs for every table and column of every select.
        foreach ($tokens['from'] as $table) {
            $hash .= \is_string($table) ? $table . "\0" : $this->hashIdentifier($params, $table);
        }

        $hash .= 'c' . $this->hashColumns($params, $tokens['columns']);

        foreach ($tokens['join'] as $join) {
            $hash .= 'j' . $this->hashName((string) $join['alias']) . \str_replace(['JOIN', ' '], '', $join['type'])
                . $this->hashIdentifier($params, $join['outer'])
                . 'on' . $this->hashWhere($params, $join['on']);
        }

        if ($tokens['where'] !== []) {
            $hash .= 'w' . $this->hashWhere($params, $tokens['where']);
        }

        foreach ($tokens['groupBy'] as $identifier) {
            $hash .= 'g' . $this->hashIdentifier($params, $identifier);
        }

        if ($tokens['having'] !== []) {
            $hash .= 'h' . $this->hashWhere($params, $tokens['having']);
        }

        foreach ($tokens['union'] as $union) {
            $hash .= 'U' . $union[0] . ':' . $this->hashIdentifier($params, $union[1]);
        }

        foreach ($tokens['intersect'] as $intersect) {
            $hash .= 'I' . $intersect[0] . ':' . $this->hashIdentifier($params, $intersect[1]);
        }

        foreach ($tokens['except'] as $except) {
            $hash .= 'X' . $except[0] . ':' . $this->hashIdentifier($params, $except[1]);
        }

        foreach ($tokens['orderBy'] as $order) {
            $name = $order[0];
            $hash .= 'o' . (\is_string($name) ? $name . "\0" : $this->hashIdentifier($params, $name)) . $order[1];
        }

        return $hash . $this->compiler->hashLimit($params, $tokens);
    }

    /**
     * Follows {@see Compiler::where()} and {@see Compiler::condition()}.
     *
     * @psalm-return non-empty-string
     */
    protected function hashWhere(QueryParameters $params, array $where): string
    {
        $hash = '';
        foreach ($where as $condition) {
            // OR/AND keyword
            [$boolean, $context] = $condition;

            $hash .= $boolean;
            if (\is_string($context)) {
                $hash .= $context;
                continue;
            }

            if ($context instanceof FragmentInterface) {
                $hash .= $this->hashFragment($params, $context);
                continue;
            }

            $name = $context[0];
            $hash .= \is_string($name) ? $name . "\0" : $this->hashIdentifier($params, $name);

            $operator = $context[1];
            if ($operator instanceof FragmentInterface) {
                $hash .= $this->hashFragment($params, $operator);
            } else {
                $hash .= $operator . "\0";
            }

            $value = $context[2];
            if ($value instanceof FragmentInterface) {
                $hash .= $this->hashFragment($params, $value);
                continue;
            }

            if (!$value instanceof ParameterInterface) {
                // The compiler rejects such a value, so nothing gets cached.
                $hash .= '!';
                continue;
            }

            if ($value->isArray()) {
                $hash .= $this->hashInList($params, $value->getValue());
                continue;
            }

            if ($value->isNull()) {
                $hash .= 'N';
            } else {
                $params->push($value);
                $hash .= '?';
            }

            // The second value of BETWEEN is bound as is, even when null.
            if ($operator === 'BETWEEN' || $operator === 'NOT BETWEEN') {
                $params->push($context[3]);
                $hash .= '?';
            }
        }

        return $hash;
    }

    /**
     * @psalm-return non-empty-string
     */
    protected function hashColumns(QueryParameters $params, array $columns): string
    {
        $hash = '';
        foreach ($columns as $column) {
            $hash .= \is_string($column) ? $column . "\0" : $this->hashIdentifier($params, $column);
        }

        return $hash;
    }

    /**
     * Follows {@see Compiler::fragment()}.
     *
     * An expression and a json expression may carry the same text, yet only the first one is quoted, and a
     * fragment's text may look like either: hence the kind in front of the text.
     */
    private function hashFragment(QueryParameters $params, FragmentInterface $fragment): string
    {
        $type = $fragment->getType();
        $tokens = $fragment->getTokens();

        switch ($type) {
            case self::FRAGMENT:
            case self::EXPRESSION:
            case self::JSON_EXPRESSION:
                foreach ($tokens['parameters'] as $param) {
                    $params->push($param);
                }

                return 'f' . $type . $this->hashName((string) ($tokens[$type === self::FRAGMENT ? 'fragment' : 'expression']));

            case self::SELECT_QUERY:
                // Another prefix of a nested query changes the table names, none keeps the outer one.
                $prefix = $fragment instanceof QueryInterface ? $fragment->getPrefix() : null;

                return '(' . ($prefix === null ? 'n' : 'p' . $this->hashName($prefix))
                    . $this->hashSelectQuery($params, $tokens) . ')';

            case self::SUBQUERY:
                return '(sb' . $this->hashName((string) $tokens['alias']) . $this->hashSelectQuery($params, $tokens) . ')';

            case self::UPDATE_QUERY:
                return '(' . $this->hashUpdateQuery($params, $tokens) . ')';

            case self::DELETE_QUERY:
                return '(' . $this->hashDeleteQuery($params, $tokens) . ')';
        }

        throw new CompilerException(\sprintf(
            'Unable to cache a query holding a fragment of type %d, disable the query cache of the driver.',
            $type,
        ));
    }

    /**
     * Follows {@see Compiler::name()}: a table, a column or the left side of a condition.
     */
    private function hashIdentifier(QueryParameters $params, mixed $name): string
    {
        return match (true) {
            $name instanceof FragmentInterface => $this->hashFragment($params, $name),
            $name instanceof ParameterInterface => $this->hashValue($params, $name),
            default => $this->hashName((string) $name),
        };
    }

    /**
     * Follows {@see Compiler::value()}: each element of an array binds a parameter of its own.
     */
    private function hashValue(QueryParameters $params, mixed $value): string
    {
        if ($value instanceof FragmentInterface) {
            return $this->hashFragment($params, $value);
        }

        if (!$value instanceof ParameterInterface) {
            $value = new Parameter($value);
        }

        if ($value->isArray()) {
            $hash = '[';
            foreach ($value->getValue() as $child) {
                $hash .= $this->hashValue($params, $child) . ',';
            }

            return $hash . ']';
        }

        $params->push($value);

        return '?';
    }

    /**
     * Follows {@see Compiler::arrayToInOperator()}: a fragment renders in its place, the plain values are
     * bound as one array parameter after all the fragments.
     */
    private function hashInList(QueryParameters $params, array $values): string
    {
        $hash = 'A' . \count($values);
        $simpleParams = [];
        foreach ($values as $i => $value) {
            if ($value instanceof FragmentInterface) {
                $hash .= '@' . $i . $this->hashFragment($params, $value);
            } else {
                $simpleParams[] = $value;
            }
        }

        if ($simpleParams !== []) {
            $params->push(new Parameter($simpleParams));
        }

        return $hash . ';';
    }

    /**
     * A name ends with a NUL byte, which neither an identifier nor SQL text can hold, so it cannot run into
     * the next part of the hash. The plain names of selects and conditions inline the same.
     */
    private function hashName(string $name): string
    {
        return $name . "\0";
    }
}
