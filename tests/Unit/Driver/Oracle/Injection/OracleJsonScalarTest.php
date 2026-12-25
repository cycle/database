<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Oracle\Injection;

use Cycle\Database\Driver\Oracle\Injection\OracleJsonScalar;
use Cycle\Database\Exception\BuilderException;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
final class OracleJsonScalarTest
{
    #[DataSet([1.0, '1'])]
    #[DataSet([100.0, '100'])]
    #[DataSet([-2.5, '-2.5'])]
    #[DataSet([0.1 + 0.2, '0.30000000000000004'])]
    #[DataSet([12345678.12345678, '12345678.12345678'])]
    #[DataSet([1e25, '10000000000000000000000000'])]
    #[DataSet([1e-7, '0.0000001'])]
    #[DataSet([-1.2345e-5, '-0.000012345'])]
    #[DataSet([0.0, '0'])]
    #[DataSet([0.5, '0.5'])]
    #[DataSet([15.0, '15'])]
    #[DataSet([123.456, '123.456'])]
    #[DataSet([-0.0, '0'])]
    public function rendersANumberAsOracleDoes(float $value, string $text): void
    {
        $scalar = OracleJsonScalar::of($value);

        Assert::same([$scalar->text, $scalar->type], [$text, 'number']);
        Assert::same(OracleJsonScalar::text($value), $text);
    }

    public function rendersANumberWhateverSerializePrecisionIs(): void
    {
        $precision = \ini_set('serialize_precision', '17');
        try {
            Assert::same(OracleJsonScalar::of(0.1)->text, '0.1');
        } finally {
            \ini_set('serialize_precision', (string) $precision);
        }
    }

    public function rendersABooleanOrAnIntegerAsText(): void
    {
        Assert::same([OracleJsonScalar::text(5), OracleJsonScalar::text(false), OracleJsonScalar::text('x')], ['5', 'false', 'x']);
    }

    public function leavesANonFiniteNumberForWhereJsonToMiss(): void
    {
        Assert::same([OracleJsonScalar::text(\INF), OracleJsonScalar::text(\NAN)], ['INF', 'NAN']);
    }

    public function keepsTheJsonType(): void
    {
        Assert::same(
            \array_map(
                static fn(OracleJsonScalar $scalar): array => [$scalar->text, $scalar->type],
                [OracleJsonScalar::of(7), OracleJsonScalar::of(true), OracleJsonScalar::of('7'), OracleJsonScalar::bigInteger('18446744073709551616')],
            ),
            [['7', 'number'], ['true', 'boolean'], ['7', 'string'], ['18446744073709551616', 'number']],
        );
    }

    #[DataSet([\INF], 'infinity')]
    #[DataSet([\NAN], 'not a number')]
    #[DataSet([null], 'null')]
    #[DataSet([''], 'empty string')]
    #[DataSet([[1]], 'array')]
    public function rejectsWhatOracleCannotLookFor(mixed $value): void
    {
        Expect::exception(BuilderException::class);

        OracleJsonScalar::of($value);
    }
}
