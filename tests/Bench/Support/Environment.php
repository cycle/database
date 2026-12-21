<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Bench\Support;

use Cycle\Database\Config\DatabaseConfig;
use Cycle\Database\Config\DriverConfig;
use Cycle\Database\Config\Postgres\TcpConnectionConfig;
use Cycle\Database\Config\PostgresDriverConfig;
use Cycle\Database\Config\SQLite\MemoryConnectionConfig;
use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\DatabaseManager;
use Cycle\Testing\Database\Env;

/**
 * Databases of the benchmarks, configured as in production: no query logging, no interpolation.
 */
final class Environment
{
    public const USERS = 1000;
    public const POSTS_PER_USER = 5;
    public const DATE = '2026-01-01 12:00:00';

    /**
     * An in-memory SQLite database with {@see self::USERS} users of {@see self::POSTS_PER_USER} posts each.
     */
    public static function sqlite(): DatabaseInterface
    {
        $db = self::database(new SQLiteDriverConfig(new MemoryConnectionConfig()));
        self::seed($db);

        return $db;
    }

    /**
     * A schema of its own, created empty, on the Postgres server of the test suites: `DB_POSTGRES_*` from the
     * environment or the cycle/testing defaults. Tally runs cases at once, so each case needs its own schema.
     */
    public static function postgres(string $schema): DatabaseInterface
    {
        $env = Env::load();

        return self::database(new PostgresDriverConfig(
            connection: new TcpConnectionConfig(
                database: $env->get('DB_POSTGRES_DATABASE'),
                host: $env->get('DB_POSTGRES_HOST'),
                port: (int) $env->get('DB_POSTGRES_PORT'),
                user: $env->get('DB_POSTGRES_USER'),
                password: $env->get('DB_POSTGRES_PASSWORD'),
            ),
            schema: $schema,
        ));
    }

    private static function database(DriverConfig $config): DatabaseInterface
    {
        return (new DatabaseManager(new DatabaseConfig([
            'default' => 'default',
            'databases' => ['default' => ['connection' => 'default']],
            'connections' => ['default' => $config],
        ])))->database();
    }

    private static function seed(DatabaseInterface $db): void
    {
        $db->execute('CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            email TEXT NOT NULL,
            age INTEGER NOT NULL,
            created_at TEXT NOT NULL
        )');
        $db->execute('CREATE TABLE posts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users (id),
            title TEXT NOT NULL,
            body TEXT NOT NULL,
            created_at TEXT NOT NULL
        )');
        $db->execute('CREATE INDEX posts_user_id ON posts (user_id)');

        $date = self::DATE;
        foreach (\array_chunk(\range(1, self::USERS), 100) as $ids) {
            $db->execute('INSERT INTO users (id, name, email, age, created_at) VALUES ' . \implode(', ', \array_map(
                static fn(int $id): string => \sprintf("(%d, 'User %d', 'user%d@example.com', %d, '%s')", $id, $id, $id, 18 + $id % 50, $date),
                $ids,
            )));

            $posts = [];
            foreach ($ids as $id) {
                for ($i = 1; $i <= self::POSTS_PER_USER; ++$i) {
                    $posts[] = \sprintf("(%d, 'Post %d of user %d', '%s', '%s')", $id, $i, $id, \str_repeat('Lorem ipsum ', 20), $date);
                }
            }
            $db->execute('INSERT INTO posts (user_id, title, body, created_at) VALUES ' . \implode(', ', $posts));
        }
    }
}
