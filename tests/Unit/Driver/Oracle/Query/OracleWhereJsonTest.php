<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Oracle\Query;

use Cycle\Database\Database;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonContains;
use Cycle\Database\Driver\Oracle\Injection\CompileJsonDoesntContain;
use Cycle\Database\Driver\Oracle\Query\OracleSelectQuery;
use Cycle\Database\Exception\BuilderException;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Tests\Fixtures\FooBarEnum;
use Cycle\Database\Tests\Fixtures\IntegerEnum;
use Cycle\Database\Tests\Unit\Stub\FakeOracleDriver;
use Cycle\Testing\Database\Assert\SqlAssert;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
final class OracleWhereJsonTest
{
    private const ARRAY = 'JSON_TABLE({data}, \'$."tags"[*]\' COLUMNS ({value} VARCHAR2(4000) PATH \'$\'))';
    private const IS_ARRAY = 'JSON_VALUE({data}, \'$."tags".type()\') = \'array\'';

    private ?FakeOracleDriver $driver = null;

    public function comparesAValueAsText(): void
    {
        $select = $this->db()->select()->from('t')
            ->whereJson('data->a', true)
            ->orWhereJson('data->b', false)
            ->orWhereJson('data->c', 5)
            ->orWhereJson('data->d', 1e-7)
            ->orWhereJson('data->e', 'x')
            ->orWhereJson('data->f', null);

        SqlAssert::sameWithParameters(
            $select,
            'SELECT * FROM {t} WHERE JSON_VALUE({data}, \'$."a"\') = ? OR JSON_VALUE({data}, \'$."b"\') = ? '
            . 'OR JSON_VALUE({data}, \'$."c"\') = ? OR JSON_VALUE({data}, \'$."d"\') = ? '
            . 'OR JSON_VALUE({data}, \'$."e"\') = ? OR JSON_VALUE({data}, \'$."f"\') IS NULL',
            ['true', 'false', '5', '0.0000001', 'x'],
            $this->driver(),
        );
    }

    public function looksIntoAnArray(): void
    {
        [$n, $s, $b] = [self::has('number'), self::has('string'), self::has('boolean')];
        $exists = 'JSON_EXISTS({data}, \'$."tags"\')';
        $select = $this->db()->select()->from('t')
            ->whereJsonContains('data->tags', 7)
            ->orWhereJsonContains('data->tags', true)
            ->whereJsonDoesntContain('data->tags', 'x')
            ->orWhereJsonDoesntContain('data->tags', 2.5);

        SqlAssert::sameWithParameters(
            $select,
            "SELECT * FROM {t} WHERE $n OR $b AND ($exists AND NOT $s) OR ($exists AND NOT $n)",
            ['7', 'true', 'x', '2.5'],
            $this->driver(),
        );
    }

    public function looksForEveryElementOfAList(): void
    {
        [$n, $s, $b] = [self::has('number'), self::has('string'), self::has('boolean')];
        $isArray = self::IS_ARRAY;
        $exists = 'JSON_EXISTS({data}, \'$."tags"\')';
        $select = $this->db()->select()->from('t')
            ->whereJsonContains('data->tags', ['a', 7, true])
            ->orWhereJsonDoesntContain('data->tags', ['b', 2.5])
            ->orWhereJsonContains('data->tags', ['c'])
            ->orWhereJsonContains('data->tags', [])
            ->orWhereJsonDoesntContain('data->tags', [])
            ->orWhereJsonContains('data->tags', new Parameter(['d']));

        SqlAssert::sameWithParameters(
            $select,
            "SELECT * FROM {t} WHERE ($isArray AND $s AND $n AND $b) "
            . "OR ($exists AND NOT ($isArray AND $s AND $n)) OR ($isArray AND $s) "
            . "OR $isArray OR ($exists AND NOT $isArray) OR ($isArray AND $s)",
            ['a', '7', 'true', 'b', '2.5', 'c', 'd'],
            $this->driver(),
        );
    }

    public function decodesAValueThatIsAlreadyJson(): void
    {
        [$n, $s] = [self::has('number'), self::has('string')];
        $isArray = self::IS_ARRAY;
        $select = $this->db()->select()->from('t')
            ->whereJsonContains('data->tags', '["a",12345678901234567890,"12345678901234567890"]', encode: false)
            ->orWhereJsonDoesntContain('data->tags', '"b"', encode: false);

        SqlAssert::sameWithParameters(
            $select,
            "SELECT * FROM {t} WHERE ($isArray AND $s AND $n AND $s) OR (JSON_EXISTS({data}, '$.\"tags\"') AND NOT $s)",
            ['a', '12345678901234567890', '12345678901234567890', 'b'],
            $this->driver(),
        );
    }

    public function encodesAValueAsTheOtherDriversDo(): void
    {
        [$n, $s] = [self::has('number'), self::has('string')];
        $isArray = self::IS_ARRAY;
        $select = $this->db()->select()->from('t')
            ->whereJsonContains('data->tags', FooBarEnum::FOO)
            ->orWhereJsonContains('data->tags', [IntegerEnum::ANSWER, 1.0])
            ->orWhereJsonContains('data->tags', new Parameter('["x"]'), encode: false);

        SqlAssert::sameWithParameters(
            $select,
            "SELECT * FROM {t} WHERE $s OR ($isArray AND $n AND $n) OR ($isArray AND $s)",
            ['foo', '42', '1', 'x'],
            $this->driver(),
        );
    }

    #[DataSet([true], 'validated')]
    #[DataSet([false], 'not validated')]
    public function rejectsInvalidJsonText(bool $validate): void
    {
        Expect::exception(BuilderException::class);

        $this->db()->select()->from('t')->whereJsonContains('data->tags', '["a"', encode: false, validate: $validate);
    }

    #[DataSet([['a' => 1]], 'object')]
    #[DataSet([[1 => 'a']], 'list with a gap')]
    #[DataSet([[['a']]], 'nested array')]
    #[DataSet([['a', null]], 'null element')]
    #[DataSet([null], 'null')]
    #[DataSet([''], 'empty string')]
    #[DataSet(['{}', false], 'empty object as JSON')]
    #[DataSet(['[{"a":1}]', false], 'object element as JSON')]
    #[DataSet([new Parameter(null)], 'null parameter')]
    public function rejectsWhatOracleCannotLookFor(mixed $value, bool $encode = true): void
    {
        Expect::exception(BuilderException::class);

        $this->db()->select()->from('t')->whereJsonDoesntContain('data->tags', $value, $encode);
    }

    #[DataSet(['whereJsonContains', CompileJsonContains::class])]
    #[DataSet(['whereJsonDoesntContain', CompileJsonDoesntContain::class])]
    public function encodesTheValueWithoutAnEncodeFlag(string $method, string $class): void
    {
        [$fragment] = self::buildJsonInjection($method, 'x');

        Assert::instanceOf($fragment, $class);
        Assert::same($fragment->getTokens()['parameters'][0]->getValue(), 'x');
    }

    public function rejectsAnUnknownJsonMethod(): void
    {
        Expect::exception(BuilderException::class);

        self::buildJsonInjection('whereJsonSomething', 'x');
    }

    public function checksKeysAndLength(): void
    {
        $select = $this->db()->select()->from('t')
            ->whereJsonContainsKey('data->a')
            ->orWhereJsonContainsKey('data->b')
            ->whereJsonDoesntContainKey('data->c')
            ->orWhereJsonDoesntContainKey('data->d')
            ->whereJsonLength('data->tags', 2, '>')
            ->orWhereJsonLength('data->tags', 0);

        SqlAssert::sameWithParameters(
            $select,
            'SELECT * FROM {t} WHERE JSON_EXISTS({data}, \'$."a"\') OR JSON_EXISTS({data}, \'$."b"\') '
            . 'AND NOT JSON_EXISTS({data}, \'$."c"\') OR NOT JSON_EXISTS({data}, \'$."d"\') '
            . 'AND (SELECT COUNT(*) FROM ' . self::ARRAY . ') > ? OR (SELECT COUNT(*) FROM ' . self::ARRAY . ') = ?',
            [2, 0],
            $this->driver(),
        );
    }

    public function updateAndDeleteTakeJsonConditions(): void
    {
        SqlAssert::sameWithParameters(
            $this->db()->update('t', ['a' => 1])->whereJson('data->a', true),
            'UPDATE {t} SET {a} = ? WHERE JSON_VALUE({data}, \'$."a"\') = ?',
            [1, 'true'],
            $this->driver(),
        );
        SqlAssert::sameWithParameters(
            $this->db()->delete('t')->whereJsonContainsKey('data->a'),
            'DELETE FROM {t} WHERE JSON_EXISTS({data}, \'$."a"\')',
            [],
            $this->driver(),
        );
    }

    private static function has(string $type): string
    {
        return 'EXISTS (SELECT 1 FROM JSON_TABLE({data}, \'$."tags"[*]\' COLUMNS ({value} VARCHAR2(4000) PATH \'$\', '
            . "{type} VARCHAR2(20) PATH '\$.type()')) WHERE {value} = ? AND {type} = '$type')";
    }

    private static function buildJsonInjection(string $method, mixed $value): array
    {
        return (new \ReflectionMethod(OracleSelectQuery::class, 'buildJsonInjection'))
            ->invoke(new OracleSelectQuery(), 'data->tags', $value, $method, []);
    }

    private function driver(): FakeOracleDriver
    {
        return $this->driver ??= FakeOracleDriver::make();
    }

    private function db(): Database
    {
        return new Database('default', '', $this->driver());
    }
}
