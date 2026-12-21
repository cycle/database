<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Bench;

use Cycle\Database\DatabaseInterface;
use Cycle\Database\Tests\Bench\Support\Environment;
use Tally\Attribute\Before;
use Tally\Attribute\Expected;
use Tally\Attribute\Warmup;

/**
 * Reading table schemas from an in-memory SQLite database.
 */
#[Warmup(1)]
final class IntrospectionBench
{
    private const TABLES = 50;

    private DatabaseInterface $db;

    #[Before]
    public function boot(): void
    {
        $this->db = Environment::sqlite();
        for ($i = 1; $i <= self::TABLES; ++$i) {
            $this->db->execute("CREATE TABLE table_{$i} (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL REFERENCES users (id),
                name TEXT NOT NULL,
                amount NUMERIC(10, 2) DEFAULT 0,
                created_at TEXT
            )");
            $this->db->execute("CREATE INDEX table_{$i}_user_id ON table_{$i} (user_id)");
        }
    }

    #[Expected(instructions: '425.3K', cycles: '629.8K', memory: '13.09KiB')]
    public function benchGetSchema(): void
    {
        $this->db->table('posts')->getSchema();
    }

    #[Expected(instructions: '22.99M', cycles: '32.94M', memory: '614.0KiB')]
    public function benchGetSchemas(): void
    {
        $this->db->getSchemas(\array_map(static fn(int $i): string => "table_{$i}", \range(1, self::TABLES)));
    }
}
