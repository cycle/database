<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Query;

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
 * An upsert is a MERGE over the rows selected from DUAL.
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

        SqlAssert::same($query, 'MERGE INTO {counters} {target} USING (SELECT ? {key}, ? {n} FROM DUAL) {source} '
            . 'ON ({target}.{key} = {source}.{key}) '
            . 'WHEN MATCHED THEN UPDATE SET {target}.{n} = {source}.{n} '
            . 'WHEN NOT MATCHED THEN INSERT ({key}, {n}) VALUES ({source}.{key}, {source}.{n})');
    }

    public function insertsThenUpdates(): void
    {
        $this->database->insert('counters')->values(['key' => 'x', 'n' => 1])->onConflict('key')->run();
        $this->database->insert('counters')->values(['key' => 'x', 'n' => 5])->onConflict('key')->run();

        Assert::same($this->database->select('key', 'n')->from('counters')->fetchAll(), [['key' => 'x', 'n' => '5']]);
    }

    public function updatesWithAnExpression(): void
    {
        $upsert = fn() => $this->database->insert('counters')
            ->values(['key' => 'x', 'n' => 1])
            ->onConflict(OnConflict::target('key')->doUpdate(['n' => new Expression('target.n + source.n')]))
            ->run();

        $upsert();
        $upsert();
        $upsert();

        Assert::same($this->database->select('n')->from('counters')->fetchAll(), [['n' => '3']]);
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
            [['key' => 'x', 'n' => '1'], ['key' => 'y', 'n' => '2']],
        );
    }

    public function returningIsRejected(): void
    {
        Expect::exception(BuilderException::class);

        $this->database->insert('counters')->values(['key' => 'x', 'n' => 1])->onConflict('key')->returning('id');
    }
}
