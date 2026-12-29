<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Query;

use Cycle\Database\Tests\Feature\Common\Query\InsertQueryTest as CommonClass;
use Cycle\Testing\Database\Assert\SqlAssert;
use Testo\Assert;
use Testo\Test;

final class InsertQueryTest extends CommonClass
{
    #[Test]
    public function testCompileQueryDefaults(): void
    {
        $insert = $this->db()->insert('table')->values([]);

        SqlAssert::same((string) $insert, 'INSERT INTO {table} VALUES (DEFAULT)');
    }

    #[Test]
    public function testSimpleInsertEmptyDataset(): void
    {
        $insert = $this->database->insert()->into('table')->values([]);

        SqlAssert::same($insert, 'INSERT INTO {table} VALUES (DEFAULT)');
    }

    #[Test]
    public function testSimpleInsertMultipleRows(): void
    {
        $insert = $this->database->insert()->into('table')
            ->columns('name', 'balance')
            ->values('Anton', 100)
            ->values('John', 200);

        SqlAssert::same(
            $insert,
            'INSERT INTO {table} ({name}, {balance}) SELECT ?, ? FROM DUAL UNION ALL SELECT ?, ? FROM DUAL',
        );
    }

    #[Test]
    public function testInsertMultipleRowsAsArray(): void
    {
        $insert = $this->database->insert()->into('table')->values([
            ['name' => 'Anton', 'balance' => 100],
            ['name' => 'John', 'balance' => 200],
        ]);

        SqlAssert::same(
            $insert,
            'INSERT INTO {table} ({name}, {balance}) SELECT ?, ? FROM DUAL UNION ALL SELECT ?, ? FROM DUAL',
        );
    }

    #[Test]
    public function primaryKeyIsReturnedThroughReturningInto(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'name' => 'string']);

        $insert = $this->database->insert('table')->values(['name' => 'Anton']);

        SqlAssert::same($insert, 'INSERT INTO {table} ({name}) VALUES (?) RETURNING {id} INTO ?');
        Assert::same($insert->run(), 1);
        Assert::same($this->database->insert('table')->values(['name' => 'John'])->run(), 2);
    }

    #[Test]
    public function emptyInsertFillsThePrimaryKey(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'name' => 'string, nullable']);

        $insert = $this->database->insert('table')->values([]);

        SqlAssert::same($insert, 'INSERT INTO {table} ({id}) VALUES (DEFAULT) RETURNING {id} INTO ?');
        Assert::same($insert->run(), 1);
    }

    #[Test]
    public function returningReadsTheGivenColumns(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'name' => 'string', 'balance' => 'integer'], defaults: ['balance' => 7]);

        $result = $this->database->insert('table')->values(['name' => 'Anton'])->returning('id', 'balance')->run();

        // pdo_oci returns every value as a string.
        Assert::same($result, ['id' => '1', 'balance' => '7']);
    }

    #[Test]
    public function returnedStringIsAnOrdinaryString(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'name' => 'string']);

        $name = $this->database->insert('table')->values(['name' => 'Anton'])->returning('name')->run();

        // The pdo_oci of PHP 8.2 and 8.3 marks the string it fills as interned, so PHP may free it while in use.
        Assert::same($name, 'Anton');
        \ob_start();
        \debug_zval_dump($name);
        Assert::false(\str_contains((string) \ob_get_clean(), ' interned'));
    }

    #[Test]
    public function multipleRowsAreInsertedWithoutReturningAKey(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'name' => 'string']);

        $result = $this->database->insert('table')->values([['name' => 'Anton'], ['name' => 'John']])->run();

        Assert::null($result);
        Assert::same($this->database->table('table')->count(), 2);
    }

    #[Test]
    public function longStringReachesClobColumn(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'body' => 'text']);
        $body = \str_repeat('ж', 5000);

        $this->database->insert('table')->values(['body' => $body])->run();

        Assert::same($this->database->select('body')->from('table')->fetchAll()[0]['body'], $body);
    }
}
