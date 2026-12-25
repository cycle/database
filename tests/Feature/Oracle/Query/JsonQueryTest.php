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
            'SELECT {name} FROM {users} WHERE ? IN (SELECT {value} FROM JSON_TABLE({settings}, \'$."tags"[*]\' COLUMNS ({value} VARCHAR2(4000) PATH \'$\'))) ORDER BY {id} ASC',
        );
        Assert::same(self::names($select->fetchAll()), ['anna', 'bob']);

        Assert::same(
            self::names($this->database->select('name')->from('users')->whereJsonDoesntContain('settings->tags', 'a')->orderBy('id')->fetchAll()),
            ['bob', 'carl'],
        );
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
