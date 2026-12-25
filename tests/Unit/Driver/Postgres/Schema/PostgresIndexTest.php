<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Postgres\Schema;

use Cycle\Database\Driver\Postgres\Schema\PostgresIndex;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
final class PostgresIndexTest
{
    public static function indexDefinitionProvider(): iterable
    {
        yield 'plain' => ['USING btree (name)', ['name'], []];
        yield 'uppercase' => ['USING btree ("Name")', ['Name'], []];
        yield 'doubled quote' => ['USING btree ("q""x")', ['q"x'], []];
        yield 'doubled quote, sorted' => ['USING btree ("q""x" DESC)', ['q"x'], ['q"x' => 'DESC']];
        yield 'uppercase, sorted' => ['USING btree ("Name" DESC, email)', ['Name', 'email'], ['Name' => 'DESC']];
        yield 'two columns' => ['USING btree (name, "q""x")', ['name', 'q"x'], []];
    }

    #[DataProvider('indexDefinitionProvider')]
    public function testColumnsAreReadFromDefinition(string $definition, array $columns, array $sort): void
    {
        $index = PostgresIndex::createInstance('t', [
            'indexname' => 't_index',
            'indexdef' => "CREATE INDEX t_index ON public.t {$definition}",
        ]);

        Assert::same($index->getColumns(), $columns);
        Assert::same($index->getSort(), $sort);
    }

    public function testUniqueIndex(): void
    {
        $definition = ['indexname' => 't_index', 'indexdef' => 'CREATE UNIQUE INDEX t_index ON public.t USING btree (name)'];

        Assert::true(PostgresIndex::createInstance('t', $definition)->isUnique());
    }
}
