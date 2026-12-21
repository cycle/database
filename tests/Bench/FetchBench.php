<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Bench;

use Cycle\Database\DatabaseInterface;
use Cycle\Database\Tests\Bench\Support\Environment;
use Tally\Attribute\Before;
use Tally\Attribute\DataProvider;
use Tally\Attribute\Expected;
use Tally\Attribute\ExpectedFor;
use Tally\Attribute\Warmup;

/**
 * Running queries on an in-memory SQLite database, so the counts include the work of SQLite itself.
 */
#[Warmup(1)]
final class FetchBench
{
    private DatabaseInterface $db;

    /**
     * @return iterable<string, array{int}>
     */
    public static function rows(): iterable
    {
        yield 'rows-10' => [10];
        yield 'rows-100' => [100];
        yield 'rows-1000' => [1000];
    }

    #[Before]
    public function boot(): void
    {
        $this->db = Environment::sqlite();
    }

    #[DataProvider('rows')]
    #[ExpectedFor('rows-10', instructions: '83.98K', cycles: '112.1K', memory: '6.742KiB')]
    #[ExpectedFor('rows-100', instructions: '536.6K', cycles: '584.7K', memory: '55.34KiB')]
    #[ExpectedFor('rows-1000', instructions: '5.063M', cycles: '5.280M', memory: '536.9KiB')]
    public function benchFetchAll(int $limit): void
    {
        $this->db->select()->from('users')->orderBy('id')->limit($limit)->fetchAll();
    }

    #[Expected(instructions: '3.236M', cycles: '3.379M', memory: '51.80KiB')]
    public function benchFetchJoined(): void
    {
        $this->db->select('u.id', 'u.name', 'p.title')
            ->from('users as u')
            ->innerJoin('posts', 'p')->on('p.user_id', 'u.id')
            ->where('u.id', '<=', 20)
            ->orderBy('p.id')
            ->fetchAll();
    }

    #[Expected(instructions: '57.92K', cycles: '91.29K', memory: '2.625KiB')]
    public function benchInsertOne(): void
    {
        $this->db->table('users')->insertOne([
            'name' => 'New user',
            'email' => 'new@example.com',
            'age' => 30,
            'created_at' => Environment::DATE,
        ]);
    }

    #[Expected(instructions: '227.1K', cycles: '263.0K', memory: '2.680KiB')]
    public function benchUpdate(): void
    {
        $this->db->update('users', ['age' => 40])->where('id', 'between', 1, 100)->run();
    }
}
