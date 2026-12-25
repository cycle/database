<?php

/**
 * This file is part of Cycle ORM package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database;

use Cycle\Database\Driver\BulkSchemaProviderInterface;
use Cycle\Database\Driver\CursorInterface;
use Cycle\Database\Driver\CursorOptions;
use Cycle\Database\Driver\Driver;
use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Exception\DriverException;
use Cycle\Database\Query\DeleteQuery;
use Cycle\Database\Query\InsertQuery;
use Cycle\Database\Query\QueryParameters;
use Cycle\Database\Query\SelectQuery;
use Cycle\Database\Query\UpdateQuery;
use Cycle\Database\Schema\AbstractTable;

/**
 * Database class is high level abstraction at top of Driver. Databases usually linked to real
 * database or logical portion of database (filtered by prefix).
 */
final class Database implements DatabaseInterface
{
    // Isolation levels for transactions
    public const ISOLATION_SERIALIZABLE = DriverInterface::ISOLATION_SERIALIZABLE;
    public const ISOLATION_REPEATABLE_READ = DriverInterface::ISOLATION_REPEATABLE_READ;
    public const ISOLATION_READ_COMMITTED = DriverInterface::ISOLATION_READ_COMMITTED;
    public const ISOLATION_READ_UNCOMMITTED = DriverInterface::ISOLATION_READ_UNCOMMITTED;

    /**
     * @param string $prefix Default database table prefix, will be used for all table identifiers.
     * @param DriverInterface $driver Driver instance responsible for database connection.
     * @param DriverInterface|null $readDriver Read-only driver connection.
     * @psalm-param non-empty-string $name Internal database name/id.
     */
    public function __construct(
        private string $name,
        private string $prefix,
        private DriverInterface $driver,
        private ?DriverInterface $readDriver = null,
    ) {}

    /**
     * @psalm-return non-empty-string
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @psalm-return non-empty-string
     */
    public function getType(): string
    {
        return $this->getDriver(self::WRITE)->getType();
    }

    public function getDriver(int $type = DatabaseInterface::WRITE): DriverInterface
    {
        return $type === self::READ && $this->readDriver !== null ? $this->readDriver : $this->driver;
    }

    public function withPrefix(string $prefix, bool $add = true): DatabaseInterface
    {
        $database = clone $this;

        $add ? $database->prefix .= $prefix : $database->prefix = $prefix;

        return $database;
    }

    public function getPrefix(): string
    {
        return $this->prefix;
    }

    /**
     * @psalm-param non-empty-string $name
     */
    public function hasTable(string $name): bool
    {
        return $this->getDriver()->getSchemaHandler()->hasTable($this->prefix . $name);
    }

    /**
     * @return Table[]
     */
    public function getTables(): array
    {
        $schemaHandler = $this->getDriver(self::READ)->getSchemaHandler();

        $result = [];
        foreach ($schemaHandler->getTableNames($this->prefix) as $table) {
            $table = \str_contains($table, '.')
                ? \str_replace('.' . $this->prefix, '.', $table)
                : \substr($table, \strlen($this->prefix));

            $result[] = new Table($this, $table);
        }

        return $result;
    }

    /**
     * @psalm-param non-empty-string $name
     * @psalm-taint-sink sql $name
     */
    public function table(string $name): Table
    {
        return new Table($this, $name);
    }

    /**
     * Introspect several tables at once. When the driver supports batched introspection (currently
     * Postgres and SQL Server) this costs a constant number of queries instead of a full
     * introspection per table; otherwise it falls back to introspecting each table on its own. The
     * observable result is identical to calling {@see Table::getSchema()} for each table.
     *
     * @param non-empty-string[]|null $tables Table names WITHOUT the database prefix. When `null`,
     *        every table of the database is introspected (names resolved via the driver, then fed
     *        into the batched path — this is the explicit "whole database" entry point).
     *
     * @return array<non-empty-string, AbstractTable> Keyed by the table name.
     */
    public function getSchemas(?array $tables = null): array
    {
        $handler = $this->getDriver(self::READ)->getSchemaHandler();

        if ($tables === null) {
            $tables = [];
            foreach ($handler->getTableNames($this->prefix) as $table) {
                $tables[] = \str_contains($table, '.')
                    ? \str_replace('.' . $this->prefix, '.', $table)
                    : \substr($table, \strlen($this->prefix));
            }
        }

        if ($handler instanceof BulkSchemaProviderInterface) {
            return $handler->getSchemas($tables, $this->prefix);
        }

        $result = [];
        foreach ($tables as $table) {
            $result[$table] = $handler->getSchema($table, $this->prefix);
        }

        return $result;
    }

    /**
     * @psalm-param non-empty-string $query
     * @psalm-taint-sink sql $query
     */
    public function execute(string $query, array $parameters = []): int
    {
        return $this->getDriver(self::WRITE)
            ->execute($query, $parameters);
    }

    /**
     * @psalm-param non-empty-string $query
     * @psalm-taint-sink sql $query
     */
    public function query(string $query, array $parameters = []): StatementInterface
    {
        return $this->getDriver(self::READ)
            ->query($query, $parameters);
    }

    /**
     * Open a server-side cursor for a compiled SELECT query and yield rows lazily.
     *
     * Not on {@see DatabaseInterface} for BC; exposed via `@method` annotation.
     * The read driver must implement {@see CursorInterface} (Postgres, SQLite,
     * SQL Server, Oracle); otherwise a {@see DriverException} is thrown. Cursor semantics —
     * including snapshot consistency within the transaction — are preserved:
     * this method intentionally has no fallback strategy.
     *
     * Driver-specific knobs are passed via {@see CursorOptions} subclasses
     * (e.g. {@see \Cycle\Database\Driver\Postgres\PostgresCursorOptions},
     * {@see \Cycle\Database\Driver\SQLServer\SQLServerCursorOptions}).
     *
     * @return \Generator<int, array<array-key, mixed>>
     */
    public function cursor(
        SelectQuery $query,
        CursorOptions $options = new CursorOptions(),
        int $mode = StatementInterface::FETCH_ASSOC,
    ): \Generator {
        $driver = $this->getDriver(self::READ);
        if (!$driver instanceof CursorInterface) {
            throw new DriverException(\sprintf(
                'Server-side cursors are not supported for driver `%s`.',
                $driver->getType(),
            ));
        }

        $parameters = new QueryParameters();
        $sql = $query->sqlStatement($parameters);

        return $driver->cursor($sql, $parameters->getParameters(), $options, $mode);
    }

    /**
     * @psalm-taint-sink sql $table
     */
    public function insert(?string $table = null): InsertQuery
    {
        return $this->getDriver(self::WRITE)
            ->getQueryBuilder()
            ->insertQuery($this->prefix, $table);
    }

    /**
     * @psalm-taint-sink sql $table
     */
    public function update(?string $table = null, array $values = [], array $where = []): UpdateQuery
    {
        return $this->getDriver(self::WRITE)
            ->getQueryBuilder()
            ->updateQuery($this->prefix, $table, $where, $values);
    }

    /**
     * @psalm-taint-sink sql $table
     */
    public function delete(?string $table = null, array $where = []): DeleteQuery
    {
        return $this->getDriver(self::WRITE)
            ->getQueryBuilder()
            ->deleteQuery($this->prefix, $table, $where);
    }

    /**
     * @psalm-taint-sink sql $columns
     */
    public function select(mixed $columns = '*'): SelectQuery
    {
        $arguments = \func_get_args();
        if (isset($arguments[0]) && \is_array($arguments[0])) {
            //Can be required in some cases while collecting data from Table->select(), stupid bug.
            $arguments = $arguments[0];
        }

        return $this->getDriver(self::READ)
            ->getQueryBuilder()
            ->selectQuery($this->prefix, [], $arguments);
    }

    public function transaction(
        callable $callback,
        ?string $isolationLevel = null,
    ): mixed {
        $this->begin($isolationLevel);

        try {
            $result = $callback($this);
            $this->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    public function begin(?string $isolationLevel = null): bool
    {
        return $this->getDriver(self::WRITE)->beginTransaction($isolationLevel);
    }

    public function commit(): bool
    {
        return $this->getDriver(self::WRITE)->commitTransaction();
    }

    public function rollback(): bool
    {
        return $this->getDriver(self::WRITE)->rollbackTransaction();
    }

    public function withoutCache(): self
    {
        $database = clone $this;

        if ($this->readDriver instanceof Driver && $database->readDriver !== $database->driver) {
            $database->readDriver = $database->readDriver->withoutCache();
        }

        if ($this->driver instanceof Driver) {
            $database->driver = $database->readDriver === $database->driver
                ? ($database->readDriver = $database->driver->withoutCache())
                : $database->driver->withoutCache();

            return $database;
        }

        return $this;
    }

    /**
     * Shortcut to get table abstraction.
     *
     * @psalm-param non-empty-string $name Table name without prefix.
     */
    public function __get(string $name): TableInterface
    {
        return $this->table($name);
    }
}
