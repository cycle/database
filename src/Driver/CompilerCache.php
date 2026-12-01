<?php

/**
 * This file is part of Cycle ORM package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver;

use Cycle\Database\Injection\Expression;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\FragmentInterface;
use Cycle\Database\Injection\JsonExpression;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Injection\ParameterInterface;
use Cycle\Database\Injection\SubQuery;
use Cycle\Database\Query\OnConflict;
use Cycle\Database\Query\OnConflictWithPredicate;
use Cycle\Database\Query\QueryInterface;
use Cycle\Database\Query\QueryParameters;
use Cycle\Database\Query\SelectQuery;

/**
 * Caches calculated queries. Code in this class is performance optimized.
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
        if ($fragment->getType() === self::SELECT_QUERY) {
            $queryHash = \strlen($prefix) . ':' . $prefix . $this->hashSelectQuery($params, $fragment->getTokens());

            if (isset($this->cache[$queryHash])) {
                return $this->cache[$queryHash];
            }

            return $this->cache[$queryHash] = $this->compiler->compile(
                new QueryParameters(),
                $prefix,
                $fragment,
            );
        }

        if ($fragment->getType() === self::INSERT_QUERY) {
            $tokens = $fragment->getTokens();

            if (\count($tokens['values']) === 1) {
                $queryHash = \strlen($prefix) . ':' . $prefix . $this->hashInsertQuery($params, $tokens);
                if (isset($this->cache[$queryHash])) {
                    return $this->cache[$queryHash];
                }

                return $this->cache[$queryHash] = $this->compiler->compile(
                    new QueryParameters(),
                    $prefix,
                    $fragment,
                );
            }
        }

        if ($fragment->getType() === self::UPSERT_QUERY) {
            $tokens = $fragment->getTokens();

            if (\count($tokens['values']) === 1) {
                $queryHash = \strlen($prefix) . ':' . $prefix . $this->hashUpsertQuery($params, $tokens);
                if (isset($this->cache[$queryHash])) {
                    return $this->cache[$queryHash];
                }

                return $this->cache[$queryHash] = $this->compiler->compile(
                    new QueryParameters(),
                    $prefix,
                    $fragment,
                );
            }
        }

        if ($fragment->getType() === self::UPDATE_QUERY) {
            $tokens = $fragment->getTokens();

            if ($this->isCacheableUpdate($tokens['values'])) {
                $queryHash = \strlen($prefix) . ':' . $prefix . $this->hashUpdateQuery($params, $tokens);
                if (isset($this->cache[$queryHash])) {
                    return $this->cache[$queryHash];
                }

                return $this->cache[$queryHash] = $this->compiler->compile(
                    new QueryParameters(),
                    $prefix,
                    $fragment,
                );
            }
        }

        if ($fragment->getType() === self::DELETE_QUERY) {
            $queryHash = \strlen($prefix) . ':' . $prefix . $this->hashDeleteQuery($params, $fragment->getTokens());
            if (isset($this->cache[$queryHash])) {
                return $this->cache[$queryHash];
            }

            return $this->cache[$queryHash] = $this->compiler->compile(
                new QueryParameters(),
                $prefix,
                $fragment,
            );
        }

        return $this->compiler->compile(
            $params,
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
            $hash .= $this->hashName((string) $column) . '=';

            // isCacheableUpdate() lets only plain fragments through.
            if ($value instanceof FragmentInterface) {
                $hash .= $this->hashFragment($params, $value);
                continue;
            }

            $params->push($value instanceof ParameterInterface ? $value : new Parameter($value));
            $hash .= '?';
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

        foreach ($tokens['from'] as $table) {
            if ($table instanceof SelectQuery) {
                $hash .= 's_' . ($table->getPrefix() ?? '');
                $hash .= $this->hashSelectQuery($params, $table->getTokens());
                continue;
            } elseif ($table instanceof SubQuery) {
                $hash .= 'sb_';
                $hash .= $this->hashSelectQuery($params, $table->getTokens());
                continue;
            }

            $hash .= $table;
        }

        $hash .= $this->hashColumns($params, $tokens['columns']);

        foreach ($tokens['join'] as $join) {
            $hash .= 'j' . $join['alias'] . \str_replace(['JOIN', ' '], '', $join['type']);

            if ($join['outer'] instanceof SelectQuery) {
                $hash .= $join['outer']->getPrefix() === null ? '' : 'p_' . $join['outer']->getPrefix();
                $hash .= $this->hashSelectQuery($params, $join['outer']->getTokens());
            } else {
                $hash .= $join['outer'];
            }

            $hash .= 'on' . $this->hashWhere($params, $join['on']);
        }

        if ($tokens['where'] !== []) {
            $hash .= 'w' . $this->hashWhere($params, $tokens['where']);
        }

        if ($tokens['having'] !== []) {
            $hash .= 'h' . $this->hashWhere($params, $tokens['having']);
        }

        $hash .= \implode(',', $tokens['groupBy']);

        $hash .= $this->hashOrderBy($params, $tokens['orderBy']);

        $hash .= $this->compiler->hashLimit($params, $tokens);

        foreach ($tokens['union'] as $union) {
            $hash .= $union[0];
            if ($union[1] instanceof SelectQuery) {
                $hash .= $union[1]->getPrefix() === null ? '' : 'p_' . $union[1]->getPrefix();
                $hash .= $this->hashSelectQuery($params, $union[1]->getTokens());
                continue;
            }

            $hash .= $union[1];
        }

        foreach ($tokens['intersect'] as $intersect) {
            $hash .= $intersect[0];
            if ($intersect[1] instanceof SelectQuery) {
                $hash .= $intersect[1]->getPrefix() === null ? '' : 'i_' . $intersect[1]->getPrefix();
                $hash .= $this->hashSelectQuery($params, $intersect[1]->getTokens());
                continue;
            }

            $hash .= $intersect[1];
        }

        foreach ($tokens['except'] as $except) {
            $hash .= $except[0];
            if ($except[1] instanceof SelectQuery) {
                $hash .= $except[1]->getPrefix() === null ? '' : 'e_' . $except[1]->getPrefix();
                $hash .= $this->hashSelectQuery($params, $except[1]->getTokens());
                continue;
            }

            $hash .= $except[1];
        }

        return $hash;
    }

    /**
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

            // identifier, operator, value and the second value of BETWEEN
            $hash .= $this->hashOperand($params, $context[0]);
            $hash .= $this->hashOperand($params, $context[1]);
            $hash .= $this->hashOperand($params, $context[2]);
            if (isset($context[3])) {
                $hash .= $this->hashOperand($params, $context[3]);
            }
        }

        return $hash;
    }

    /**
     * Hashes a fragment the way {@see Compiler} compiles it and pushes its parameters in the same order.
     *
     * An expression and a json expression print the same text, yet only the first one is quoted; a fragment's
     * text may look like either. Hence the kind and the length in front of the text.
     */
    protected function hashFragment(QueryParameters $params, FragmentInterface $fragment): string
    {
        if ($fragment instanceof QueryInterface) {
            $prefix = $fragment->getPrefix();

            return ($prefix === null ? '' : 'p_' . $prefix) . $this->hashSelectQuery($params, $fragment->getTokens());
        }

        if ($fragment instanceof SubQuery) {
            $tokens = $fragment->getTokens();

            return 'sb_' . $this->hashName((string) $tokens['alias']) . $this->hashSelectQuery($params, $tokens);
        }

        if ($fragment instanceof Expression || $fragment instanceof JsonExpression || $fragment instanceof Fragment) {
            foreach ($fragment->getTokens()['parameters'] as $param) {
                $params->push($param);
            }

            $text = (string) $fragment;

            return match (true) {
                $fragment instanceof Expression => 'E',
                $fragment instanceof JsonExpression => 'J',
                default => 'F',
            } . $this->hashName($text);
        }

        return $fragment instanceof \Stringable ? (string) $fragment : $fragment::class;
    }

    /**
     * @psalm-return non-empty-string
     */
    protected function hashColumns(QueryParameters $params, array $columns): string
    {
        $hash = '';
        foreach ($columns as $column) {
            if ($column instanceof Expression || $column instanceof Fragment || $column instanceof SubQuery) {
                foreach ($column->getTokens()['parameters'] as $param) {
                    $params->push($param);
                }
            }

            $hash .= (string) $column . ',';
        }

        return $hash;
    }

    private function hashOperand(QueryParameters $params, mixed $operand): string
    {
        return match (true) {
            $operand instanceof ParameterInterface => $this->hashParam($params, $operand),
            $operand instanceof FragmentInterface => $this->hashFragment($params, $operand),
            default => (string) $operand,
        };
    }

    /**
     * A name that cannot run into the next part of the hash.
     */
    private function hashName(string $name): string
    {
        return \strlen($name) . ':' . $name;
    }

    /**
     * @psalm-return non-empty-string
     */
    private function hashParam(QueryParameters $params, ParameterInterface $param): string
    {
        if ($param->isNull()) {
            return 'N';
        }

        if ($param->isArray()) {
            // The compiler renders each fragment in its place and binds the plain values after all of them.
            $hash = 'A' . \count($param->getValue()) . '(';
            $simpleParams = [];
            foreach ($param->getValue() as $value) {
                if ($value instanceof FragmentInterface) {
                    $hash .= $this->hashFragment($params, $value) . ',';
                } else {
                    $simpleParams[] = $value;
                    $hash .= '?,';
                }
            }

            if ($simpleParams !== []) {
                $params->push(new Parameter($simpleParams));
            }

            return $hash . ')';
        }

        $params->push($param);

        return '?';
    }

    /**
     * Checked before hashing pushes any parameter: an uncached query compiles with the original ones.
     * An array value compiles into a list and a nested query brings its own tokens; those stay uncached.
     */
    private function isCacheableUpdate(array $values): bool
    {
        foreach ($values as $value) {
            if ($value instanceof FragmentInterface) {
                if (!$value instanceof Expression && !$value instanceof Fragment && !$value instanceof JsonExpression) {
                    return false;
                }
                continue;
            }

            if (\is_array($value) || ($value instanceof ParameterInterface && $value->isArray())) {
                return false;
            }
        }

        return true;
    }

    private function hashOrderBy(QueryParameters $params, array $tokens): string
    {
        $hash = '';
        foreach ($tokens as $order) {
            if ($order[0] instanceof FragmentInterface) {
                foreach ($order[0]->getTokens()['parameters'] as $param) {
                    $params->push($param);
                }
            }
            $hash .= $order[0] . $order[1];
        }

        return $hash;
    }
}
