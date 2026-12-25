<?php

/**
 * This file is part of Cycle ORM package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database;

use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Exception\StatementException;
use Cycle\Database\Query\DeleteQuery;
use Cycle\Database\Query\InsertQuery;
use Cycle\Database\Query\SelectQuery;
use Cycle\Database\Query\UpdateQuery;

/**
 * DatabaseInterface is high level abstraction used to represent single database. You must always
 * check database type using getType() method before writing plain SQL for execute and query methods
 * (unless you are locking your module/application to one database).
 *
 * @method DatabaseInterface withoutCache() Get a new Database instance without query cache or the same instance
 *         if no cache is used. Will be added the next major release.
 * @method \Generator cursor(SelectQuery $query, \Cycle\Database\Driver\CursorOptions $options = new \Cycle\Database\Driver\CursorOptions(), int $mode = StatementInterface::FETCH_ASSOC)
 *         Open a server-side cursor for the SELECT query and yield rows lazily, with snapshot
 *         consistency for the duration of the enclosing transaction. Requires the read driver to
 *         implement {@see Driver\CursorInterface} (Postgres, SQLite, SQL Server, Oracle)
 *         and an active transaction. Driver-specific knobs (FETCH FORWARD batch, WITH HOLD,
 *         SQL Server cursor type, …) are passed via driver-specific {@see CursorOptions} subclasses.
 *         Throws {@see Exception\DriverException} when the driver lacks cursor
 *         support. Will be added to the interface in the next major release.
 * @method array<non-empty-string, \Cycle\Database\Schema\AbstractTable> getSchemas(?array $tables = null)
 *         Introspect several tables at once, keyed by table name. On a driver that supports batched
 *         introspection this costs a constant number of queries instead of a full introspection per
 *         table; otherwise it falls back to introspecting each table on its own. Pass the table
 *         names without the database prefix, or `null` to introspect every table of the database.
 *         Will be added to the interface in the next major release.
 */
interface DatabaseInterface
{
    // Driver types
    public const WRITE = 0;
    public const READ = 1;

    /**
     * @psalm-return non-empty-string
     */
    public function getName(): string;

    /**
     * Database type matched to one of database constants. You MUST write SQL for execute and query
     * methods by respecting result of this method.
     *
     * @psalm-return non-empty-string
     */
    public function getType(): string;

    public function getDriver(int $type = self::WRITE): DriverInterface;

    /**
     * Return database with new isolation prefix.
     */
    public function withPrefix(string $prefix, bool $add = true): self;

    public function getPrefix(): string;

    /**
     * Check if table exists.
     *
     * @psalm-param non-empty-string $name
     */
    public function hasTable(string $name): bool;

    /**
     * Get all associated database tables.
     *
     * @return TableInterface[]
     */
    public function getTables(): array;

    /**
     * @psalm-param non-empty-string $name
     * @psalm-taint-sink sql $name
     */
    public function table(string $name): TableInterface;

    /**
     * Execute statement and return number of affected rows.
     *
     * @param array $parameters Parameters to be binded into query.
     * @psalm-param non-empty-string $query
     *
     * @throws StatementException
     * @psalm-taint-sink sql $query
     */
    public function execute(string $query, array $parameters = []): int;

    /**
     * Execute statement and return query iterator.
     *
     * @param array  $parameters Parameters to be binded into query.
     * @psalm-param non-empty-string $query
     *
     * @throws StatementException
     * @psalm-taint-sink sql $query
     */
    public function query(string $query, array $parameters = []): StatementInterface;

    /**
     * Get instance of InsertBuilder associated with current Database.
     *
     * @param string $table Table where values should be inserted to.
     *
     * @see self::withoutCache() May be useful to disable query cache for batch inserts.
     * @psalm-taint-sink sql $table
     */
    public function insert(string $table = ''): InsertQuery;

    /**
     * Get instance of UpdateBuilder associated with current Database.
     *
     * @param string $table  Table where rows should be updated in.
     * @param array  $values Initial set of columns to update associated with their values.
     * @param array  $where  Initial set of where rules specified as array.
     * @psalm-taint-sink sql $table
     */
    public function update(string $table = '', array $values = [], array $where = []): UpdateQuery;

    /**
     * Get instance of DeleteBuilder associated with current Database.
     *
     * @param string $table Table where rows should be deleted from.
     * @param array  $where Initial set of where rules specified as array.
     * @psalm-taint-sink sql $table
     */
    public function delete(string $table = '', array $where = []): DeleteQuery;

    /**
     * Get instance of SelectBuilder associated with current Database.
     *
     * @param array|string $columns Columns to select.
     * @psalm-taint-sink sql $columns
     */
    public function select(mixed $columns = '*'): SelectQuery;

    /**
     * Execute multiple commands defined by Closure function inside one transaction. Closure or
     * function must receive only one argument - DatabaseInterface instance.
     *
     * @link http://en.wikipedia.org/wiki/Database_transaction
     *
     * @template CallbackResult
     *
     * @param callable(DatabaseInterface): CallbackResult $callback
     *
     * @return CallbackResult
     * @throws \Throwable
     *
     */
    public function transaction(callable $callback, ?string $isolationLevel = null): mixed;

    /**
     * Start database transaction.
     *
     * @link http://en.wikipedia.org/wiki/Database_transaction
     */
    public function begin(?string $isolationLevel = null): bool;

    /**
     * Commit the active database transaction.
     */
    public function commit(): bool;

    /**
     * Rollback the active database transaction.
     */
    public function rollback(): bool;
}
