<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle\Injection;

/**
 * Whether the JSON at the path holds the value: a scalar value is an element of the array or the scalar
 * itself; a list, passed as one array argument, needs an array holding every element. An element
 * matches by text and JSON type, so `'1'` does not find the number 1.
 *
 * @internal
 */
abstract class OracleJsonMembership extends OracleJsonExpression
{
    private bool $list;

    /** @var array<'boolean'|'number'|'string'> */
    private array $types;

    /**
     * @param non-empty-string $statement
     * @param mixed ...$values Scalars or {@see OracleJsonScalar}, or one list of them.
     */
    public function __construct(string $statement, mixed ...$values)
    {
        $this->list = $values === [];
        if (\count($values) === 1 && \is_array($values[0])) {
            $this->list = true;
            $values = $values[0];
        }

        $scalars = \array_map(
            static fn(mixed $value): OracleJsonScalar => $value instanceof OracleJsonScalar ? $value : OracleJsonScalar::of($value),
            $values,
        );
        // The parent constructor calls compile(), which needs the types.
        $this->types = \array_map(static fn(OracleJsonScalar $scalar): string => $scalar->type, $scalars);

        parent::__construct($statement, ...\array_map(
            static fn(OracleJsonScalar $scalar): string => $scalar->text,
            $scalars,
        ));
    }

    /**
     * @param non-empty-string $statement
     */
    protected function containsAll(string $statement): string
    {
        // EXISTS, not `? IN`: JSON_TABLE yields NULL for a null, object or nested element, which turns
        // `IN` into UNKNOWN and makes the negated check miss the row.
        $rows = \sprintf(
            'JSON_TABLE(%s, %s COLUMNS ("value" VARCHAR2(4000) PATH \'$\', "type" VARCHAR2(20) PATH \'$.type()\'))',
            $this->getField($statement),
            $this->pathLiteral($statement, '[*]'),
        );
        $checks = \array_map(
            static fn(string $type): string => \sprintf(
                'EXISTS (SELECT 1 FROM %s WHERE "value" = ? AND "type" = \'%s\')',
                $rows,
                $type,
            ),
            $this->types,
        );
        $this->list and \array_unshift($checks, $this->isArray($statement));

        return \count($checks) === 1 ? $checks[0] : '(' . \implode(' AND ', $checks) . ')';
    }

    /**
     * A row without the path or with a NULL column is left out, as on MySQL and Postgres.
     *
     * @param non-empty-string $statement
     */
    protected function lacksAny(string $statement): string
    {
        return \sprintf(
            '(JSON_EXISTS(%s, %s) AND NOT %s)',
            $this->getField($statement),
            $this->pathLiteral($statement),
            $this->containsAll($statement),
        );
    }

    /**
     * The type() item method: a lax `[*]` step would wrap a scalar into an array,
     * and Oracle path strings take no `strict` mode.
     *
     * @param non-empty-string $statement
     */
    private function isArray(string $statement): string
    {
        return \sprintf(
            'JSON_VALUE(%s, %s) = \'array\'',
            $this->getField($statement),
            $this->pathLiteral($statement, '.type()'),
        );
    }
}
