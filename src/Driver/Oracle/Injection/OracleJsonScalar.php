<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle\Injection;

use Cycle\Database\Exception\BuilderException;

/**
 * A JSON scalar as JSON_VALUE and JSON_TABLE return it: its text and the name the type() item method gives
 * its type.
 *
 * @internal
 */
final class OracleJsonScalar
{
    /**
     * @param 'boolean'|'number'|'string' $type
     */
    private function __construct(
        public readonly string $text,
        public readonly string $type,
    ) {}

    /**
     * @throws BuilderException When the value is not a string, a finite number or a boolean.
     */
    public static function of(mixed $value): self
    {
        return match (true) {
            \is_bool($value) => new self($value ? 'true' : 'false', 'boolean'),
            \is_int($value) => new self((string) $value, 'number'),
            \is_float($value) && \is_finite($value) => new self(self::numberText($value), 'number'),
            // Oracle stores an empty string as NULL, which equals nothing.
            \is_string($value) && $value !== '' => new self($value, 'string'),
            default => throw new BuilderException(
                'Oracle looks for a string, a finite number or a boolean in a JSON array, not for null, an empty string, an object or a nested array.',
            ),
        };
    }

    /**
     * An integer too big for PHP, kept as its digits.
     */
    public static function bigInteger(string $digits): self
    {
        return new self($digits, 'number');
    }

    /**
     * The text of a scalar, so that Oracle compares text and does not convert the column to a number,
     * which fails on a non-numeric row. Any other value is returned as it is.
     */
    public static function text(mixed $value): mixed
    {
        return match (true) {
            \is_bool($value) => $value ? 'true' : 'false',
            \is_int($value) => (string) $value,
            \is_float($value) => self::numberText($value),
            default => $value,
        };
    }

    /**
     * Oracle renders a JSON number in plain decimal notation with every significant digit and no
     * trailing zeros: `1.0` as `1`, `1e-7` as `0.0000001`. `(string)` would round to 14 digits and
     * use an exponent.
     */
    private static function numberText(float $value): string
    {
        if (!\is_finite($value)) {
            return (string) $value;
        }

        // The shortest text that reads back as the same float, whatever serialize_precision is: `1.5e+1`.
        for ($precision = 0; (float) ($exponential = \sprintf('%.' . $precision . 'e', $value)) !== $value; ++$precision);
        [$mantissa, $exponent] = \explode('e', $exponential);
        // The significant digits, with no trailing zero at the shortest precision; `%e` puts exactly one
        // of them before the point, and renders -0.0 as `0e+0`.
        $digits = \str_replace(['-', '.'], '', $mantissa);
        $point = \intval($exponent) + 1;
        $text = match (true) {
            $point <= 0 => '0.' . \str_repeat('0', -$point) . $digits,
            $point >= \strlen($digits) => $digits . \str_repeat('0', $point - \strlen($digits)),
            default => \substr($digits, 0, $point) . '.' . \substr($digits, $point),
        };

        return \str_starts_with($mantissa, '-') ? '-' . $text : $text;
    }
}
