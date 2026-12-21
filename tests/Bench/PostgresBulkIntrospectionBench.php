<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Bench;

use Cycle\Database\DatabaseInterface;
use Cycle\Database\Tests\Bench\Support\Environment;
use Tally\Attribute\Before;
use Tally\Attribute\Expected;
use Tally\Attribute\Warmup;

/**
 * Reading the schemas of many tables at once from the Postgres server. Only the PHP side is counted: the server is
 * another process.
 */
#[Warmup(1)]
final class PostgresBulkIntrospectionBench
{
    private const SCHEMA = 'bench_bulk';
    private const TABLES = 50;

    private DatabaseInterface $db;

    #[Before]
    public function boot(): void
    {
        $this->db = Environment::postgres(self::SCHEMA);
        $this->db->execute('DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE');
        $this->db->execute('CREATE SCHEMA ' . self::SCHEMA);
        $this->db->execute('CREATE TABLE parent (id serial PRIMARY KEY)');

        for ($i = 1; $i <= self::TABLES; ++$i) {
            $key = $i % 2 === 0 ? 'id serial PRIMARY KEY' : 'id integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
            $this->db->execute("CREATE TABLE table_{$i} (
                {$key},
                parent_id integer NOT NULL REFERENCES parent (id),
                name varchar(255) NOT NULL,
                amount numeric(10, 2) DEFAULT 0,
                created_at timestamp
            )");
            $this->db->execute("CREATE INDEX table_{$i}_parent_id ON table_{$i} (parent_id)");
        }
    }

    #[Expected(instructions: '21.22M', cycles: '25.57M', memory: '2.938MiB')]
    public function benchGetSchemas(): void
    {
        $this->db->getSchemas(\array_map(static fn(int $i): string => "table_{$i}", \range(1, self::TABLES)));
    }
}
