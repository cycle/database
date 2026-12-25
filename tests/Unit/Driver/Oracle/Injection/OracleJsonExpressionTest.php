<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Oracle\Injection;

use Cycle\Database\Driver\Oracle\Injection\CompileJson;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonContains;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonContainsKey;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonDoesntContain;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonDoesntContainKey;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonLength;
use Cycle\Database\Injection\Parameter;
use Testo\Assert;
use Testo\Test;

#[Test]
final class OracleJsonExpressionTest
{
    public function valueAtAPath(): void
    {
        Assert::same((string) new CompileJson('data->a->b[1]'), 'exp:JSON_VALUE("data", \'$."a"."b"[1]\')');
        Assert::same((string) new CompileJson('data'), 'exp:JSON_VALUE("data", \'$\')');
        Assert::same((string) new CompileJson("data->it's"), 'exp:JSON_VALUE("data", \'$."it\'\'s"\')');
    }

    public function arrayMembership(): void
    {
        Assert::same(
            (string) new CompileJsonContains('data->tags', 'x'),
            'exp:EXISTS (SELECT 1 FROM JSON_TABLE("data", \'$."tags"[*]\' COLUMNS ("value" VARCHAR2(4000) PATH \'$\', "type" VARCHAR2(20) PATH \'$.type()\')) WHERE "value" = ? AND "type" = \'string\')',
        );
        Assert::same(
            (string) new CompileJsonDoesntContain('data', 'x'),
            'exp:(JSON_EXISTS("data", \'$\') AND NOT EXISTS (SELECT 1 FROM JSON_TABLE("data", \'$[*]\' COLUMNS ("value" VARCHAR2(4000) PATH \'$\', "type" VARCHAR2(20) PATH \'$.type()\')) WHERE "value" = ? AND "type" = \'string\'))',
        );
    }

    public function membershipOfEveryValue(): void
    {
        $contains = new CompileJsonContains('data', 'x', 'y');
        $check = 'EXISTS (SELECT 1 FROM JSON_TABLE("data", \'$[*]\' COLUMNS ("value" VARCHAR2(4000) PATH \'$\', "type" VARCHAR2(20) PATH \'$.type()\')) WHERE "value" = ? AND "type" = \'string\')';

        Assert::same((string) $contains, "exp:($check AND $check)");
        Assert::same(
            (string) new CompileJsonDoesntContain('data', 'x', 'y'),
            "exp:(JSON_EXISTS(\"data\", '\$') AND NOT ($check AND $check))",
        );
        Assert::count($contains->getTokens()['parameters'], 2);
        Assert::same(
            (string) new CompileJsonContains('data', ['x']),
            "exp:(JSON_VALUE(\"data\", '\$.type()') = 'array' AND $check)",
        );
        Assert::same(
            (string) new CompileJsonContains('data'),
            'exp:JSON_VALUE("data", \'$.type()\') = \'array\'',
        );
        Assert::same(
            (string) new CompileJsonDoesntContain('data->a'),
            'exp:(JSON_EXISTS("data", \'$."a"\') AND NOT JSON_VALUE("data", \'$."a".type()\') = \'array\')',
        );
    }

    public function keyExistence(): void
    {
        Assert::same((string) new CompileJsonContainsKey('data->a[0]'), 'exp:JSON_EXISTS("data", \'$."a"[0]\')');
        Assert::same((string) new CompileJsonDoesntContainKey('data->a'), 'exp:NOT JSON_EXISTS("data", \'$."a"\')');
    }

    public function arrayLength(): void
    {
        $length = new CompileJsonLength('data->tags', 2, '>=');

        Assert::same(
            (string) $length,
            'exp:(SELECT COUNT(*) FROM JSON_TABLE("data", \'$."tags"[*]\' COLUMNS ("value" VARCHAR2(4000) PATH \'$\'))) >= ?',
        );
        $parameter = $length->getTokens()['parameters'][0];
        Assert::instanceOf($parameter, Parameter::class);
        Assert::same($parameter->getValue(), 2);
    }
}
