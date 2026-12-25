<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle\Query\Traits;

use Cycle\Database\Driver\Jsoner;
use Cycle\Database\Driver\Oracle\Injection\CompileJson;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonContains;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonContainsKey;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonDoesntContain;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonDoesntContainKey;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonLength;
use Cycle\Database\Driver\Oracle\Injection\OracleJsonScalar;
use Cycle\Database\Exception\BuilderException;
use Cycle\Database\Injection\ParameterInterface;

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
            'whereJson', 'orWhereJson' => [new CompileJson($column), OracleJsonScalar::text($value)],
            'whereJsonContains', 'orWhereJsonContains' => [
                new CompileJsonContains($column, self::jsonMember($value, ($params['encode'] ?? true) !== false)),
            ],
            'whereJsonDoesntContain', 'orWhereJsonDoesntContain' => [
                new CompileJsonDoesntContain($column, self::jsonMember($value, ($params['encode'] ?? true) !== false)),
            ],
            'whereJsonContainsKey', 'orWhereJsonContainsKey' => [new CompileJsonContainsKey($column)],
            'whereJsonDoesntContainKey', 'orWhereJsonDoesntContainKey' => [new CompileJsonDoesntContainKey($column)],
            'whereJsonLength', 'orWhereJsonLength' => [new CompileJsonLength($column, $value, $params['operator'])],
            default => null,
        } ?? throw new BuilderException("This database engine can't handle the `$method` method.");
    }

    /**
     * The value to find, taken through JSON as the other drivers encode it: a scalar, or a list whose
     * every element an array at the path must hold, as on MySQL and Postgres.
     *
     * The `validate` flag is not used: text passed with `encode: false` is always validated.
     *
     * @return OracleJsonScalar|list<OracleJsonScalar>
     */
    private static function jsonMember(mixed $value, bool $encode): OracleJsonScalar|array
    {
        if ($value instanceof ParameterInterface) {
            return self::jsonMember($value->getValue(), $encode);
        }

        $json = Jsoner::toJson($value, $encode);

        // An object stays an object, so a map or a list with gaps in its keys is rejected, not read as a list.
        return self::jsonScalars(
            \json_decode($json, flags: \JSON_THROW_ON_ERROR | \JSON_BIGINT_AS_STRING),
            \json_decode($json, flags: \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * An integer too big for PHP is a string in `$exact` and a float in `$approximate`.
     *
     * @return OracleJsonScalar|list<OracleJsonScalar>
     */
    private static function jsonScalars(mixed $exact, mixed $approximate): OracleJsonScalar|array
    {
        $scalar = static fn(mixed $exact, mixed $approximate): OracleJsonScalar => \is_string($exact) && \is_float($approximate)
            ? OracleJsonScalar::bigInteger($exact)
            : OracleJsonScalar::of($exact);

        return \is_array($exact)
            ? \array_map($scalar, $exact, (array) $approximate)
            : $scalar($exact, $approximate);
    }
}
