<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Driver;

use Cycle\Database\Injection\Parameter;
use Cycle\Database\Query\SelectQuery;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Test;

/**
 * pdo_oci reads a LOB stream through a locator that the next fetched row reuses.
 */
#[Test]
final class LobFetchTest extends DatabaseTestCase
{
    public function fetchAllKeepsTheLobOfEveryRow(): void
    {
        $this->makeRows();

        Assert::same($this->select()->fetchAll(), [
            ['id' => '1', 'text' => 'first', 'data' => "\x00\x01"],
            ['id' => '2', 'text' => null, 'data' => null],
            ['id' => '3', 'text' => 'second', 'data' => "\x00\x02"],
            ['id' => '4', 'text' => null, 'data' => null],
        ]);
    }

    public function fetchAllOfAColumnKeepsTheLobOfEveryRow(): void
    {
        $this->makeRows();

        Assert::same(
            $this->select()->columns('text')->run()->fetchAll(\PDO::FETCH_COLUMN),
            ['first', null, 'second', null],
        );
    }

    public function fetchedRowsKeepTheirLobAfterTheNextFetch(): void
    {
        $this->makeRows();
        $statement = $this->select()->run();

        $first = $statement->fetch();
        $statement->fetch();

        Assert::same($first, ['id' => '1', 'text' => 'first', 'data' => "\x00\x01"]);
    }

    public function fetchesALargeClobWhole(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'text' => 'longText']);
        $text = \str_repeat("ab\0c", 50000);

        $this->database->table('table')->insertOne(['text' => $text]);

        $fetched = $this->database->select('text')->from('table')->fetchAll()[0]['text'];

        // Lengths and hashes keep the NUL bytes out of a failure report.
        Assert::same(\strlen($fetched), \strlen($text));
        Assert::same(\md5($fetched), \md5($text));
    }

    private function makeRows(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'text' => 'text, nullable', 'data' => 'binary, nullable']);
        $table = $this->database->table('table');
        $table->insertOne(['text' => 'first', 'data' => new Parameter("\x00\x01", \PDO::PARAM_LOB)]);
        $table->insertOne(['text' => null, 'data' => new Parameter(null, \PDO::PARAM_LOB)]);
        $table->insertOne(['text' => 'second', 'data' => new Parameter("\x00\x02", \PDO::PARAM_LOB)]);
        $table->insertOne(['text' => null, 'data' => new Parameter(null, \PDO::PARAM_LOB)]);
    }

    private function select(): SelectQuery
    {
        return $this->database->select('id', 'text', 'data')->from('table')->orderBy('id');
    }
}
