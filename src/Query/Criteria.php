<?php

/**
 * This file is part of Cycle ORM package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Query;

/**
 * Conditions of the array syntax where every column states its operators, for example
 * `Criteria::of(['age' => ['>' => 18], 'status' => ['=' => $status]])`.
 *
 * A plain array passed to where(), having() or on() may hold a request value, so an operator map
 * there is deprecated: a request array would choose the operator. Inside Criteria the operators
 * come from code: a column with a plain value is rejected, and a request array under an operator
 * stays a bound value. Groups (`@or`, `@and`) follow the same rule.
 */
final class Criteria
{
    /**
     * @param array<array-key, mixed> $conditions
     */
    private function __construct(
        public readonly array $conditions,
    ) {}

    /**
     * @param array<array-key, mixed> $conditions Column => operator map, groups and closures.
     */
    public static function of(array $conditions): self
    {
        return new self($conditions);
    }

    /**
     * @param array{conditions: array<array-key, mixed>} $an_array
     */
    public static function __set_state(array $an_array): self
    {
        return new self($an_array['conditions']);
    }
}
