<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Firebird\Query;

use Cycle\Database\Exception\BuilderException;
use Cycle\Database\Exception\StatementException;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Tests\Feature\Common\Query\InsertQueryTest as CommonClass;
use Cycle\Testing\Database\Assert\SqlAssert;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

final class InsertQueryTest extends CommonClass
{
    #[Test]
    public function testSimpleInsertMultipleRows(): void
    {
        $insert = $this->database->insert()->into('table')
            ->columns('name', 'balance')
            ->values('Anton', 100)
            ->values('John', 200);

        SqlAssert::same(
            $insert,
            'INSERT INTO {table} ({name}, {balance}) VALUES (?, ?); INSERT INTO {table} ({name}, {balance}) VALUES (?, ?)',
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
            'INSERT INTO {table} ({name}, {balance}) VALUES (?, ?); INSERT INTO {table} ({name}, {balance}) VALUES (?, ?)',
        );
    }

    #[Test]
    public function primaryKeyIsReturned(): void
    {
        $this->createTable();

        Assert::same($this->database->insert('table')->values(['name' => 'Anton'])->run(), 1);
        Assert::same($this->database->insert('table')->values(['name' => 'John'])->run(), 2);
    }

    #[Test]
    public function multipleRowsAreInsertedOneByOne(): void
    {
        $this->createTable();

        $id = $this->database->insert('table')->values([['name' => 'Anton'], ['name' => 'John']])->run();

        Assert::same($id, 1);
        Assert::same($this->database->select('name')->from('table')->orderBy('id')->fetchAll(), [
            ['name' => 'Anton'],
            ['name' => 'John'],
        ]);
    }

    #[Test]
    public function failedRowRollsBackTheRowsBeforeIt(): void
    {
        $this->createTable();

        try {
            $this->database->insert('table')->values([['name' => 'Anton'], ['name' => \str_repeat('x', 300)]])->run();
            Assert::fail('The second row is too long for its column.');
        } catch (StatementException) {
        }

        Assert::same($this->database->table('table')->count(), 0);
    }

    #[Test]
    public function returningGivesTheChosenColumns(): void
    {
        $this->createTable();

        $row = $this->database->insert('table')->values(['name' => 'Anton'])->returning('id', 'name')->run();

        Assert::same($row, ['id' => 1, 'name' => 'Anton']);
    }

    #[Test]
    public function defaultValuesRowIsInserted(): void
    {
        $this->createTable();

        Assert::same($this->database->insert('table')->values([])->run(), 1);
    }

    #[Test]
    public function returningIsRejectedForUpsert(): void
    {
        Expect::exception(BuilderException::class);

        $this->database->insert('table')->values(['name' => 'Anton'])->onConflict('name')->returning('id');
    }

    #[Test]
    public function stringPrimaryKeyIsReturnedAsItIs(): void
    {
        $schema = $this->schema('codes');
        $schema->string('code', 10);
        $schema->setPrimaryKeys(['code']);
        $schema->save();

        Assert::same($this->database->insert('codes')->values(['code' => '00123'])->run(), '00123');
    }

    #[Test]
    public function datetimeWithMicrosecondsKeepsFourDigits(): void
    {
        $config = ['options' => ['withDatetimeMicroseconds' => true]];
        $schema = $this->schema('with_microseconds', driverConfig: $config);
        $schema->primary('id');
        $schema->datetime('datetime', 6);
        $schema->save();

        $db = $this->db(driverConfig: $config);
        $id = $db->insert('with_microseconds')->values([
            'datetime' => new \DateTimeImmutable('2026-12-29 10:20:30.123456', $db->getDriver()->getTimezone()),
        ])->run();

        // pdo_firebird reads a timestamp without the fraction.
        Assert::same(
            $db->select(new Fragment('CAST("datetime" AS VARCHAR(24))'))
                ->from('with_microseconds')
                ->where('id', $id)
                ->run()
                ->fetchColumn(),
            '2026-12-29 10:20:30.1234',
        );
    }

    private function createTable(): void
    {
        $schema = $this->schema('table');
        $schema->primary('id');
        $schema->string('name', 255)->nullable(true);
        $schema->save();
    }
}
