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
            'exp:? IN (SELECT "value" FROM JSON_TABLE("data", \'$."tags"[*]\' COLUMNS ("value" VARCHAR2(4000) PATH \'$\')))',
        );
        Assert::same(
            (string) new CompileJsonDoesntContain('data', 'x'),
            'exp:? NOT IN (SELECT "value" FROM JSON_TABLE("data", \'$[*]\' COLUMNS ("value" VARCHAR2(4000) PATH \'$\')))',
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
