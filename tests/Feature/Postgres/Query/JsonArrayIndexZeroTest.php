<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Postgres\Query;

use Cycle\Database\Query\SelectQuery;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

/**
 * Array index 0 in a JSON path is a real index, not "no attribute" or "no path".
 */
final class JsonArrayIndexZeroTest extends DatabaseTestCase
{
    public static function provideConditions(): iterable
    {
        // Index 0 as the last segment.
        yield 'whereJsonContains index 0' => [
            static fn(SelectQuery $q) => $q->whereJsonContains('data->items[0]', 'red'),
            [1],
        ];
        yield 'whereJsonDoesntContain index 0' => [
            // Row 3 has no element 0: NULL, so NOT (...) leaves it out, as for any other index.
            static fn(SelectQuery $q) => $q->whereJsonDoesntContain('data->items[0]', 'red'),
            [2],
        ];
        yield 'whereJsonContainsKey index 0' => [
            static fn(SelectQuery $q) => $q->whereJsonContainsKey('data->items[0]'),
            [1, 2],
        ];
        yield 'whereJsonDoesntContainKey index 0' => [
            static fn(SelectQuery $q) => $q->whereJsonDoesntContainKey('data->items[0]'),
            [3],
        ];
        yield 'whereJsonContainsKey root index 0' => [
            static fn(SelectQuery $q) => $q->whereJsonContainsKey('list->0'),
            [1, 2],
        ];

        // Index 0 as the whole path in front of the last segment.
        yield 'whereJson path 0' => [
            static fn(SelectQuery $q) => $q->whereJson('list->0->name', 'alice'),
            [1],
        ];
        yield 'whereJsonContains path 0' => [
            static fn(SelectQuery $q) => $q->whereJsonContains('list->0->tags', 'admin'),
            [1],
        ];
        yield 'whereJsonContainsKey path 0' => [
            static fn(SelectQuery $q) => $q->whereJsonContainsKey('list->0->tags'),
            [1, 2],
        ];
        yield 'whereJsonLength path 0' => [
            static fn(SelectQuery $q) => $q->whereJsonLength('list->0->tags', 2),
            [1],
        ];

        // Cases that already worked and must keep working.
        yield 'whereJsonContains index 1' => [
            static fn(SelectQuery $q) => $q->whereJsonContains('data->items[1]', 'red'),
            [2],
        ];
        yield 'whereJsonContainsKey index 1' => [
            static fn(SelectQuery $q) => $q->whereJsonContainsKey('data->items[1]'),
            [1, 2],
        ];
        yield 'whereJson path 1' => [
            static fn(SelectQuery $q) => $q->whereJson('list->1->name', 'alice'),
            [2],
        ];
        yield 'whereJsonContains key' => [
            static fn(SelectQuery $q) => $q->whereJsonContains('data->items', 'red'),
            [1, 2],
        ];
        yield 'whereJsonContains column only' => [
            static fn(SelectQuery $q) => $q->whereJsonContains('data', ['items' => []]),
            [1, 2, 3],
        ];
        yield 'whereJsonContainsKey key' => [
            static fn(SelectQuery $q) => $q->whereJsonContainsKey('data->items'),
            [1, 2, 3],
        ];
    }

    #[Test]
    #[DataProvider('provideConditions')]
    public function testSelect(\Closure $condition, array $expected): void
    {
        $select = $this->database->select('id')->from('documents')->orderBy('id');
        $condition($select);

        Assert::same(\array_map('intval', \array_column($select->fetchAll(), 'id')), $expected);
    }

    #[BeforeTest]
    public function setUp(): void
    {
        $schema = $this->schema('documents');
        $schema->primary('id');
        $schema->json('data');
        $schema->json('list');
        $schema->save();

        // `data` holds an array under a key, `list` is an array at the root.
        $this->database->insert('documents')->columns(['data', 'list'])->values([
            ['{"items": ["red", "blue"]}', '[{"name": "alice", "tags": ["admin", "dev"]}, {"name": "bob"}]'],
            ['{"items": ["blue", "red"]}', '[{"name": "bob", "tags": ["dev"]}, {"name": "alice"}]'],
            ['{"items": []}', '[]'],
        ])->run();
    }
}
