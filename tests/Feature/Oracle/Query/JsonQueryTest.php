<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Query;

use Cycle\Testing\Database\Assert\SqlAssert;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

/**
 * JSON is stored in a CLOB and queried with JSON_VALUE, JSON_EXISTS and JSON_TABLE.
 */
#[Test]
final class JsonQueryTest extends DatabaseTestCase
{
    #[BeforeTest]
    public function fillUsers(): void
    {
        $this->makeTable('users', ['id' => 'primary', 'name' => 'string', 'settings' => 'json, nullable']);

        $this->database->table('users')->insertMultiple(['name', 'settings'], [
            ['anna', '{"theme":"dark","flags":{"beta":true},"tags":["a","b"],"score":10}'],
            ['bob', '{"theme":"light","flags":{"beta":false},"tags":["b"],"score":"n/a"}'],
            ['carl', '{"theme":"dark","tags":[]}'],
        ]);
    }

    public function whereJsonComparesTheValue(): void
    {
        $select = $this->database->select('name')->from('users')->whereJson('settings->theme', 'dark')->orderBy('id');

        SqlAssert::same($select, 'SELECT {name} FROM {users} WHERE JSON_VALUE({settings}, \'$."theme"\') = ? ORDER BY {id} ASC');
        Assert::same(self::names($select->fetchAll()), ['anna', 'carl']);
    }

    public function whereJsonComparesBooleansAndNumbersAsText(): void
    {
        Assert::same(
            self::names($this->database->select('name')->from('users')->whereJson('settings->flags->beta', true)->fetchAll()),
            ['anna'],
        );
        // A non-numeric score in another row must not break the comparison.
        Assert::same(
            self::names($this->database->select('name')->from('users')->whereJson('settings->score', 10)->fetchAll()),
            ['anna'],
        );
    }

    public function whereJsonContainsLooksIntoTheArray(): void
    {
        $select = $this->database->select('name')->from('users')->whereJsonContains('settings->tags', 'b')->orderBy('id');

        SqlAssert::same(
            $select,
            'SELECT {name} FROM {users} WHERE EXISTS (SELECT 1 FROM JSON_TABLE({settings}, \'$."tags"[*]\' COLUMNS ({value} VARCHAR2(4000) PATH \'$\', {type} VARCHAR2(20) PATH \'$.type()\')) WHERE {value} = ? AND {type} = \'string\') ORDER BY {id} ASC',
        );
        Assert::same(self::names($select->fetchAll()), ['anna', 'bob']);

        Assert::same(
            self::names($this->database->select('name')->from('users')->whereJsonDoesntContain('settings->tags', 'a')->orderBy('id')->fetchAll()),
            ['bob', 'carl'],
        );
    }

    public function whereJsonContainsLooksForEveryElementOfAList(): void
    {
        $this->database->table('users')->insertMultiple(['name', 'settings'], [
            ['dave', '{"tags":["a",null,{"x":1}]}'],
            ['eve', '{"theme":"light"}'],
            ['fred', null],
            ['gina', '{"tags":{"a":1}}'],
            ['hank', '{"tags":"a"}'],
            ['ivy', '{"tags":[ ]}'],
        ]);
        $names = fn(\Closure $where): array => self::names(
            $where($this->database->select('name')->from('users'))->orderBy('id')->fetchAll(),
        );

        Assert::same($names(static fn($q) => $q->whereJsonContains('settings->tags', ['a', 'b'])), ['anna']);
        // A null or object element does not hide the row; a row without the path is left out.
        Assert::same(
            $names(static fn($q) => $q->whereJsonDoesntContain('settings->tags', ['a', 'b'])),
            ['bob', 'carl', 'dave', 'gina', 'hank', 'ivy'],
        );
        // A scalar value matches the scalar itself, a list needs an array.
        Assert::same($names(static fn($q) => $q->whereJsonContains('settings->tags', 'a')), ['anna', 'dave', 'hank']);
        Assert::same($names(static fn($q) => $q->whereJsonContains('settings->tags', ['a'])), ['anna', 'dave']);
        Assert::same($names(static fn($q) => $q->whereJsonDoesntContain('settings->tags', 'a')), ['bob', 'carl', 'gina', 'ivy']);
        Assert::same(
            $names(static fn($q) => $q->whereJsonContains('settings->tags', [])),
            ['anna', 'bob', 'carl', 'dave', 'ivy'],
        );
        Assert::same($names(static fn($q) => $q->whereJsonDoesntContain('settings->tags', [])), ['gina', 'hank']);
        Assert::same(
            $names(static fn($q) => $q->whereJsonContains('settings->tags', '["b"]', encode: false)),
            ['anna', 'bob'],
        );
    }

    public function whereJsonContainsFindsNumbersAndBooleansAsOracleRendersThem(): void
    {
        $this->database->table('users')->insertMultiple(['name', 'settings'], [
            ['nina', '{"tags":[1.0, 1.50, 1e2, true, 12345678.12345678, 0.30000000000000004, 1e-7, 12345678901234567890]}'],
            ['omar', '{"tags":["1","true","12345678901234567890"]}'],
        ]);
        $find = fn(mixed $value, bool $encode = true): array => self::names(
            $this->database->select('name')->from('users')->whereJsonContains('settings->tags', $value, $encode)->fetchAll(),
        );

        Assert::same($find([1, 1.5, 100.0, true]), ['nina']);
        Assert::same($find([12345678.12345678, 0.1 + 0.2, 1e-7]), ['nina']);
        Assert::same($find('[12345678901234567890]', false), ['nina']);
        Assert::same($find([false]), []);
        // A JSON string is not a number or a boolean with the same text.
        Assert::same([$find(1), $find('1'), $find(true), $find('true')], [['nina'], ['omar'], ['nina'], ['omar']]);
        Assert::same($find('["12345678901234567890"]', false), ['omar']);
    }

    public function whereJsonContainsKeyChecksThePath(): void
    {
        $select = $this->database->select('name')->from('users')->whereJsonContainsKey('settings->flags->beta')->orderBy('id');

        SqlAssert::same($select, 'SELECT {name} FROM {users} WHERE JSON_EXISTS({settings}, \'$."flags"."beta"\') ORDER BY {id} ASC');
        Assert::same(self::names($select->fetchAll()), ['anna', 'bob']);

        Assert::same(
            self::names($this->database->select('name')->from('users')->whereJsonDoesntContainKey('settings->flags')->fetchAll()),
            ['carl'],
        );
        Assert::same(
            self::names($this->database->select('name')->from('users')->whereJsonContainsKey('settings->tags[1]')->fetchAll()),
            ['anna'],
        );
    }

    public function whereJsonLengthCountsTheArray(): void
    {
        Assert::same(
            self::names($this->database->select('name')->from('users')->whereJsonLength('settings->tags', 1, '>=')->orderBy('id')->fetchAll()),
            ['anna', 'bob'],
        );
        Assert::same(
            self::names($this->database->select('name')->from('users')->whereJsonLength('settings->tags', 0)->fetchAll()),
            ['carl'],
        );
    }

    public function ordersByAJsonValue(): void
    {
        $select = $this->database->select('name')->from('users')->orderBy('settings->theme', 'DESC')->orderBy('id');

        Assert::same(self::names($select->fetchAll()), ['bob', 'anna', 'carl']);
    }

    public function updatesAndDeletesByAJsonValue(): void
    {
        $this->database->update('users', ['name' => 'dark'])->whereJson('settings->theme', 'dark')->run();
        $this->database->delete('users')->whereJson('settings->theme', 'light')->run();

        Assert::same(
            self::names($this->database->select('name')->from('users')->orderBy('id')->fetchAll()),
            ['dark', 'dark'],
        );
    }

    /**
     * @return list<string>
     */
    private static function names(array $rows): array
    {
        return \array_column($rows, 'name');
    }
}
