<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Bench;

use Cycle\Database\DatabaseInterface;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Tests\Bench\Support\Environment;
use Tally\Attribute\Before;
use Tally\Attribute\Expected;
use Tally\Attribute\Warmup;

/**
 * Building and compiling queries to SQL, without running them.
 */
#[Warmup(1)]
final class QueryBench
{
    private DatabaseInterface $db;

    #[Before]
    public function boot(): void
    {
        $this->db = Environment::sqlite();
    }

    #[Expected(instructions: '60.02K', cycles: '84.60K', memory: '5.531KiB')]
    public function benchCompileSelect(): void
    {
        $this->db->select('u.id', 'u.name', 'p.title')
            ->from('users as u')
            ->leftJoin('posts', 'p')->on('p.user_id', 'u.id')
            ->where('u.age', '>', 20)
            ->where('u.name', 'like', 'User%')
            ->orderBy('u.id')
            ->limit(10)
            ->offset(5)
            ->sqlStatement();
    }

    #[Expected(instructions: '1.874M', cycles: '1.953M', memory: '99.61KiB')]
    public function benchCompileInsertBatch(): void
    {
        $query = $this->db->insert('posts')->columns('user_id', 'title', 'body', 'created_at');
        for ($i = 1; $i <= 100; ++$i) {
            $query->values([$i, "Title {$i}", 'Body', Environment::DATE]);
        }

        $query->sqlStatement();
    }

    #[Expected(instructions: '84.98K', cycles: '111.7K', memory: '7.945KiB')]
    public function benchCompileUpdate(): void
    {
        $this->db->update('users', ['name' => 'Renamed', 'age' => 30])
            ->where('id', 'in', new Parameter(\range(1, 50)))
            ->sqlStatement();
    }

    #[Expected(instructions: '82.01K', cycles: '108.0K', memory: '7.906KiB')]
    public function benchCompileDelete(): void
    {
        $this->db->delete('posts')
            ->where('user_id', 'in', new Parameter(\range(1, 50)))
            ->where('created_at', '<', Environment::DATE)
            ->sqlStatement();
    }
}
