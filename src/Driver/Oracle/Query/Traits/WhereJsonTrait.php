<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle\Query\Traits;

use Cycle\Database\Driver\Oracle\Injection\CompileJson;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonContains;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonContainsKey;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonDoesntContain;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonDoesntContainKey;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonLength;
use Cycle\Database\Exception\BuilderException;

/**
 * @internal
 */
trait WhereJsonTrait
{
    /**
     * @param non-empty-string $column
     * @param non-empty-string $method
     * @param array<non-empty-string, mixed> $params
     */
    protected function buildJsonInjection(
        string $column,
        mixed $value,
        string $method,
        array $params,
    ): array {
        return match ($method) {
            'whereJson', 'orWhereJson' => [new CompileJson($column), self::jsonScalar($value)],
            'whereJsonContains', 'orWhereJsonContains' => [
                new CompileJsonContains($column, self::jsonScalar($value)),
            ],
            'whereJsonDoesntContain', 'orWhereJsonDoesntContain' => [
                new CompileJsonDoesntContain($column, self::jsonScalar($value)),
            ],
            'whereJsonContainsKey', 'orWhereJsonContainsKey' => [new CompileJsonContainsKey($column)],
            'whereJsonDoesntContainKey', 'orWhereJsonDoesntContainKey' => [new CompileJsonDoesntContainKey($column)],
            'whereJsonLength', 'orWhereJsonLength' => [new CompileJsonLength($column, $value, $params['operator'])],
            default => null,
        } ?? throw new BuilderException("This database engine can't handle the `$method` method.");
    }

    /**
     * JSON_VALUE and JSON_TABLE return a scalar as text, `true` or `1.5`. The value is bound as that
     * text, so Oracle does not convert the column to a number, which fails on a non-numeric row.
     */
    private static function jsonScalar(mixed $value): mixed
    {
        return match (true) {
            \is_bool($value) => $value ? 'true' : 'false',
            \is_int($value), \is_float($value) => (string) $value,
            default => $value,
        };
    }
}
