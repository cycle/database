<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Firebird\Query;

use Cycle\Database\Exception\BuilderException;
use Cycle\Database\Injection\Expression;
use Cycle\Database\Query\OnConflict;
use Cycle\Testing\Database\Assert\SqlAssert;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

/**
 * An upsert is a MERGE per row from RDB$DATABASE, with the values bound where they are used.
 */
#[Test]
final class MergeUpsertTest extends DatabaseTestCase
{
    #[BeforeTest]
    public function createCounters(): void
    {
        $this->makeTable('counters', ['id' => 'primary', 'key' => 'string(32)', 'n' => 'integer']);
        $schema = $this->schema('counters');
        $schema->index(['key'])->unique();
        $schema->save();
    }

    public function compilesAMerge(): void
    {
        $query = $this->database->insert('counters')->values(['key' => 'x', 'n' => 1])->onConflict('key');

        SqlAssert::same($query, 'MERGE INTO {counters} {target} USING RDB$DATABASE ON ({target}.{key} = ?) '
            . 'WHEN MATCHED THEN UPDATE SET {n} = ? '
            . 'WHEN NOT MATCHED THEN INSERT ({key}, {n}) VALUES (?, ?)');
        SqlAssert::sameParameters($query, ['x', 1, 'x', 1]);
    }

    public function insertsThenUpdates(): void
    {
        $this->database->insert('counters')->values(['key' => 'x', 'n' => 1])->onConflict('key')->run();
        $this->database->insert('counters')->values(['key' => 'x', 'n' => 5])->onConflict('key')->run();

        Assert::same($this->database->select('key', 'n')->from('counters')->fetchAll(), [['key' => 'x', 'n' => 5]]);
    }

    public function updatesWithAnExpression(): void
    {
        $upsert = fn() => $this->database->insert('counters')
            ->values(['key' => 'x', 'n' => 1])
            ->onConflict(OnConflict::target('key')->doUpdate(['n' => new Expression('target.n + 1')]))
            ->run();

        $upsert();
        $upsert();
        $upsert();

        Assert::same($this->database->select('n')->from('counters')->fetchAll(), [['n' => 3]]);
    }

    public function updatesTheListedColumnsOnly(): void
    {
        $this->makeTable('pairs', ['id' => 'primary', 'key' => 'string(32)', 'a' => 'integer', 'b' => 'integer']);
        $schema = $this->schema('pairs');
        $schema->index(['key'])->unique();
        $schema->save();

        $this->database->insert('pairs')->values(['key' => 'x', 'a' => 1, 'b' => 1])->run();
        $this->database->insert('pairs')
            ->values(['key' => 'x', 'a' => 2, 'b' => 2])
            ->onConflict(OnConflict::target('key')->doUpdate(['a']))
            ->run();

        Assert::same($this->database->select('a', 'b')->from('pairs')->fetchAll(), [['a' => 2, 'b' => 1]]);
    }

    public function doNothingKeepsTheRowAndTakesSeveralRows(): void
    {
        $this->database->insert('counters')->values(['key' => 'x', 'n' => 1])->run();

        $this->database->insert('counters')
            ->values([['key' => 'x', 'n' => 9], ['key' => 'y', 'n' => 2]])
            ->onConflict(OnConflict::target('key')->doNothing())
            ->run();

        Assert::same(
            $this->database->select('key', 'n')->from('counters')->orderBy('key')->fetchAll(),
            [['key' => 'x', 'n' => 1], ['key' => 'y', 'n' => 2]],
        );
    }

    public function conflictColumnMustBeInserted(): void
    {
        Expect::exception(\Cycle\Database\Exception\CompilerException::class);

        $this->database->insert('counters')->values(['n' => 1])->onConflict('key')->sqlStatement();
    }

    public function returningIsRejected(): void
    {
        Expect::exception(BuilderException::class);

        $this->database->insert('counters')->values(['key' => 'x', 'n' => 1])->onConflict('key')->returning('id');
    }

    public function streamIsWrittenToANewRow(): void
    {
        $this->makeTable('files', ['id' => 'primary', 'name' => 'string(32)', 'body' => 'binary']);
        $schema = $this->schema('files');
        $schema->index(['name'])->unique();
        $schema->save();

        $stream = \fopen('php://memory', 'r+');
        \fwrite($stream, 'PAYLOAD');
        \rewind($stream);
        $this->database->insert('files')->values(['name' => 'a', 'body' => $stream])->onConflict('name')->run();

        Assert::same($this->database->select('body')->from('files')->fetchAll(), [['body' => 'PAYLOAD']]);
    }
}
