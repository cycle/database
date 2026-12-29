<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Firebird;

use Cycle\Database\Config\DriverConfig;
use Cycle\Database\Config\FirebirdDriverConfig;
use Cycle\Database\Driver\CursorInterface;
use Cycle\Database\Driver\CursorOptions;
use Cycle\Database\Driver\Driver;
use Cycle\Database\Driver\Firebird\Query\FirebirdDeleteQuery;
use Cycle\Database\Driver\Firebird\Query\FirebirdInsertQuery;
use Cycle\Database\Driver\Firebird\Query\FirebirdSelectQuery;
use Cycle\Database\Driver\Firebird\Query\FirebirdUpdateQuery;
use Cycle\Database\Driver\PDOInterface;
use Cycle\Database\Driver\PDOStatementInterface;
use Cycle\Database\Exception\DriverException;
use Cycle\Database\Exception\ReadonlyConnectionException;
use Cycle\Database\Exception\StatementException;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Injection\ParameterInterface;
use Cycle\Database\Query\Interpolator;
use Cycle\Database\Query\QueryBuilder;
use Cycle\Database\StatementInterface;

/**
 * Firebird 5+ driver over pdo_firebird, which needs PHP 8.4+ for its isolation levels and Firebird 4 types.
 *
 * Identifiers are always quoted, so they keep their case: a table made as `users` is the system table
 * name `users`, not `USERS`.
 */
class FirebirdDriver extends Driver implements CursorInterface
{
    /**
     * Firebird error codes ({@see \PDOException::$errorInfo}[1]) of a broken or refused connection.
     */
    private const CONNECTION_ERRORS = [
        335544344, // I/O error during the operation on the database file
        335544375, // unavailable database
        335544421, // connection rejected by the remote interface
        335544528, // database shutdown
        335544648, // connection lost to pipe server
        335544721, // unable to complete network request
        335544722, // failed to establish a connection
        335544726, // error reading data from the connection
        335544727, // error writing data to the connection
        335544741, // connection lost to database
        335544856, // connection shutdown
        335545106, // error while sending an authentication response
    ];

    /**
     * Firebird error codes of an integrity constraint violation.
     */
    private const CONSTRAINT_ERRORS = [
        335544347, // validation error for a column, a NULL in a NOT NULL one among them
        335544349, // duplicate value in a unique index
        335544466, // foreign key violated
        335544558, // check constraint violated
        335544665, // primary or unique key violated
    ];

    /**
     * Firebird names its levels after their effect: `SNAPSHOT` is repeatable read and `SNAPSHOT TABLE
     * STABILITY` serializable; read uncommitted is not there and is raised to read committed.
     */
    private const ISOLATION_LEVELS = [
        self::ISOLATION_READ_UNCOMMITTED => 'READ_COMMITTED',
        self::ISOLATION_READ_COMMITTED => 'READ_COMMITTED',
        self::ISOLATION_REPEATABLE_READ => 'REPEATABLE_READ',
        self::ISOLATION_SERIALIZABLE => 'SERIALIZABLE',
    ];

    /**
     * Cached primary keys, by full table name; `null` for none or a composite one.
     *
     * @var array<non-empty-string, non-empty-string|null>
     */
    private array $primaryKeys = [];

    /**
     * The isolation level of the transactions started without one; set when a transaction took its own.
     */
    private ?int $defaultIsolationLevel = null;

    /**
     * Set by a cursor while it prepares its statement, which bypasses the statement cache.
     */
    private bool $preparingCursor = false;

    /**
     * @param FirebirdDriverConfig $config
     */
    #[\Override]
    public static function create(DriverConfig $config): static
    {
        return new static(
            $config,
            new FirebirdHandler(),
            new FirebirdCompiler('""'),
            new QueryBuilder(
                new FirebirdSelectQuery(),
                new FirebirdInsertQuery(),
                new FirebirdUpdateQuery(),
                new FirebirdDeleteQuery(),
            ),
        );
    }

    #[\Override]
    public function getType(): string
    {
        return 'Firebird';
    }

    /**
     * Get the single-column primary key of a table, or `null` for none or a composite one.
     *
     * @throws DriverException The table does not exist.
     */
    public function getPrimaryKey(string $prefix, string $table): ?string
    {
        $name = $prefix . $table;
        if (\array_key_exists($name, $this->primaryKeys)) {
            return $this->primaryKeys[$name];
        }

        $this->getSchemaHandler()->hasTable($name) or throw new DriverException(
            "Unable to fetch table primary key, no such table '{$name}' exists",
        );

        $primaryKeys = $this->getSchemaHandler()->getSchema($table, $prefix)->getPrimaryKeys();

        return $this->primaryKeys[$name] = \count($primaryKeys) === 1 ? $primaryKeys[0] : null;
    }

    /**
     * Reset the primary keys cache.
     */
    public function resetPrimaryKeys(): void
    {
        $this->primaryKeys = [];
    }

    /**
     * pdo_firebird has no `lastInsertId()`; {@see FirebirdInsertQuery} reads generated keys with
     * `RETURNING` instead.
     */
    #[\Override]
    public function lastInsertID(?string $sequence = null)
    {
        if ($sequence === null) {
            return null;
        }

        return $this->query(
            \sprintf('SELECT GEN_ID(%s, 0) FROM RDB$DATABASE', $this->identifier($sequence)),
        )->fetchColumn();
    }

    /**
     * The level of a transaction is an attribute of the connection, set before BEGIN and kept until it is
     * changed while no transaction is open: a transaction without a level gets the default back.
     */
    #[\Override]
    public function beginTransaction(?string $isolationLevel = null): bool
    {
        $this->getTransactionLevel() === 0 and $this->closeCursors();

        if ($isolationLevel === null && $this->getTransactionLevel() === 0 && $this->defaultIsolationLevel !== null) {
            // Set only by setIsolationLevel(), which connects; disconnect() clears it.
            $this->getPDO()->setAttribute(\Pdo\Firebird::TRANSACTION_ISOLATION_LEVEL, $this->defaultIsolationLevel);
            $this->defaultIsolationLevel = null;
        }

        return parent::beginTransaction($isolationLevel);
    }

    /**
     * Firebird keeps a transaction whose commit failed, such as one with DDL that breaks a dependency: it is
     * rolled back, or the connection would hold it and the objects it touched.
     */
    #[\Override]
    public function commitTransaction(): bool
    {
        $this->getTransactionLevel() === 1 and $this->closeCursors();

        try {
            return parent::commitTransaction();
        } catch (\Throwable $e) {
            try {
                if ($this->getTransactionLevel() === 0 && $this->isConnected() && $this->getPDO()->inTransaction()) {
                    $this->getPDO()->rollBack();
                }
            } catch (\Throwable) {
                // The commit error tells why; a lost connection fails the rollback too.
            }

            throw $e;
        }
    }

    /**
     * DDL outside a transaction runs in one of its own. In autocommit mode pdo_firebird commits with
     * `COMMIT RETAINING`, and a DDL statement whose commit fails leaves that transaction neither committed nor
     * possible to roll back: the connection is unusable, and keeps the objects it touched from other ones.
     *
     * Only `execute()` does it, for a statement that starts with a DDL keyword after any comments: DDL through
     * `query()` or inside `EXECUTE BLOCK` keeps autocommit.
     */
    #[\Override]
    public function execute(string $query, array $parameters = []): int
    {
        if ($this->getTransactionLevel() > 0 || !self::isDdl($query)) {
            return parent::execute($query, $parameters);
        }

        $this->isReadonly() and throw ReadonlyConnectionException::onWriteStatementExecution();

        $this->beginTransaction();
        try {
            $count = parent::execute($query, $parameters);
        } catch (\Throwable $e) {
            try {
                $this->rollbackTransaction();
            } catch (\Throwable) {
                // The statement error tells why; a lost connection fails the rollback too.
            }

            throw $e;
        }
        $this->commitTransaction();

        return $count;
    }

    /**
     * pdo_firebird fetches the rows from the server cursor as they are read. A statement reads one snapshot
     * from start to end: that of the transaction in a snapshot one, its own in a read committed one (read
     * consistency, the default since Firebird 4). The end of the transaction closes the cursor.
     */
    #[\Override]
    public function cursor(
        string $statement,
        iterable $parameters = [],
        CursorOptions $options = new CursorOptions(),
        int $mode = StatementInterface::FETCH_ASSOC,
    ): \Generator {
        if ($this->getTransactionLevel() === 0) {
            throw new DriverException(
                'Firebird cursor requires an active transaction. '
                . 'Wrap the cursor iteration in Database::transaction() or call beginTransaction() before cursor().',
            );
        }

        // A statement of its own, outside the cache: a cached one would share its rows with an
        // open result of the same query, and restart when that query runs during the iteration.
        $this->preparingCursor = true;
        try {
            $cursor = $this->statement($statement, $parameters);
        } finally {
            $this->preparingCursor = false;
        }

        try {
            while (($row = $cursor->fetch($mode)) !== false) {
                yield $row;
            }
        } catch (\PDOException $e) {
            throw $this->mapException($e, Interpolator::interpolate($statement, $parameters));
        } finally {
            // An open cursor keeps its tables from DDL.
            $cursor->close();
        }
    }

    #[\Override]
    public function rollbackTransaction(): bool
    {
        $this->getTransactionLevel() === 1 and $this->closeCursors();

        return parent::rollbackTransaction();
    }

    #[\Override]
    public function disconnect(): void
    {
        parent::disconnect();

        // A new connection starts with the default level.
        $this->defaultIsolationLevel = null;
    }

    /**
     * Let DDL change the tables this connection used, here or in another connection.
     *
     * A prepared statement holds its tables: Firebird refuses to change them in the same connection. In
     * autocommit mode pdo_firebird keeps one transaction open and commits it with `COMMIT RETAINING`,
     * which keeps the tables it read in use: DDL of another connection waits for them, with no timeout.
     * Switching autocommit off and on commits that transaction for real. Outside of a transaction only:
     * the commit closes the cursors of the statements still being read.
     */
    public function releaseTables(): void
    {
        $this->queryCache = [];

        if ($this->isConnected() && $this->getTransactionLevel() === 0) {
            $pdo = $this->getPDO();
            $pdo->setAttribute(\PDO::ATTR_AUTOCOMMIT, false);
            $pdo->setAttribute(\PDO::ATTR_AUTOCOMMIT, true);
        }
    }

    #[\Override]
    protected function setIsolationLevel(string $level): void
    {
        $this->logger?->info("Transaction isolation level '{$level}'");

        $name = self::ISOLATION_LEVELS[\strtoupper($level)] ?? throw new DriverException(
            "Firebird does not support the isolation level '{$level}'.",
        );

        $pdo = $this->getPDO();
        $this->defaultIsolationLevel ??= $pdo->getAttribute(\Pdo\Firebird::TRANSACTION_ISOLATION_LEVEL);
        $pdo->setAttribute(\Pdo\Firebird::TRANSACTION_ISOLATION_LEVEL, \constant(\Pdo\Firebird::class . '::' . $name));
    }

    /**
     * @throws DriverException pdo_firebird is older than PHP 8.4.
     */
    #[\Override]
    protected function createPDO(): \PDO|PDOInterface
    {
        \class_exists(\Pdo\Firebird::class) or throw new DriverException(
            'Firebird driver requires PHP 8.4+ with the pdo_firebird extension.',
        );

        $pdo = parent::createPDO();
        $pdo->exec('SET TIME ZONE ' . $pdo->quote($this->config->timezone));

        return $pdo;
    }

    #[\Override]
    protected function prepare(string $query): \PDOStatement|PDOStatementInterface
    {
        if (!$this->preparingCursor) {
            return parent::prepare($query);
        }

        $statement = $this->getPDO()->prepare($query);
        // Without PDO::ERRMODE_EXCEPTION a failed prepare returns false instead of throwing.
        $statement === false and throw new DriverException('Unable to prepare the statement.');

        return $statement;
    }

    /**
     * A timestamp keeps 1/10000 s, and Firebird refuses a literal with more digits: of `Y-m-d H:i:s.u` the
     * first 24 characters are kept, which leaves a value without microseconds as it is.
     */
    #[\Override]
    protected function formatDatetime(\DateTimeInterface $value): string
    {
        return \substr(parent::formatDatetime($value), 0, 24);
    }

    /**
     * Values are checked before the statement is prepared. An exception thrown while binding them would keep
     * the statement in its trace, and a live statement keeps its tables from any DDL.
     */
    #[\Override]
    protected function statement(string $query, iterable $parameters = [], bool $retry = true): StatementInterface
    {
        try {
            $parameters = $this->normalizeParameters($parameters);
        } catch (\Throwable $e) {
            throw $this->mapException($e, $query);
        }

        return parent::statement($query, $parameters, $retry);
    }

    /**
     * Binds the values {@see self::normalizeParameters()} prepared.
     *
     * @param \PDOStatement<*>|PDOStatementInterface $statement
     * @return \PDOStatement<*>|PDOStatementInterface
     */
    #[\Override]
    protected function bindParameters(
        \PDOStatement|PDOStatementInterface $statement,
        iterable $parameters,
    ): \PDOStatement|PDOStatementInterface {
        $index = 0;
        foreach ($parameters as $name => $parameter) {
            \is_string($name) ? $index = $name : ++$index;
            \assert($parameter instanceof ParameterInterface);

            $statement->bindValue($index, $parameter->getValue(), $parameter->getType());
        }

        return $statement;
    }

    #[\Override]
    protected function mapException(\Throwable $exception, string $query): StatementException
    {
        $code = self::getFirebirdCode($exception);
        $sqlState = self::getSqlState($exception);

        if (
            ($code !== null && \in_array($code, self::CONNECTION_ERRORS, true))
            || ($sqlState !== null && \str_starts_with($sqlState, '08'))
        ) {
            return new StatementException\ConnectionException($exception, $query);
        }

        if (
            ($code !== null && \in_array($code, self::CONSTRAINT_ERRORS, true))
            || ($sqlState !== null && \str_starts_with($sqlState, '23'))
        ) {
            return new StatementException\ConstrainException($exception, $query);
        }

        return new StatementException($exception, $query);
    }

    /**
     * Whether the statement changes metadata, `SET GENERATOR` and `SET STATISTICS` among them. Comments before
     * the keyword are skipped; the quantifiers are possessive, or a long indent would hit the backtrack limit.
     */
    private static function isDdl(string $query): bool
    {
        $pattern = '~^(?:\s++|/\*.*?\*/|--[^\n]*+)*+'
            . '(?:CREATE|ALTER(?!\s+SESSION\b)|DROP|RECREATE|COMMENT|GRANT|REVOKE|SET\s+(?:GENERATOR|STATISTICS))\b~is';

        return \preg_match($pattern, $query) === 1;
    }

    /**
     * Read the ISC error code of a pdo_firebird exception.
     */
    private static function getFirebirdCode(\Throwable $exception): ?int
    {
        $code = $exception instanceof \PDOException ? $exception->errorInfo[1] ?? null : null;

        // A statement error carries the negative SQLCODE there, a connection error the ISC code.
        if (\is_int($code) && $code > 0) {
            return $code;
        }

        if (\preg_match('/\[(3355\d{5})]/', $exception->getMessage(), $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * Close the cursors of the cached statements before a real commit or rollback, BEGIN among them: the end
     * of a transaction closes them on the server, and pdo_firebird then fails to run the statement again
     * ("Attempt to reclose a closed cursor"). A savepoint leaves them open.
     */
    private function closeCursors(): void
    {
        foreach ($this->queryCache as $statement) {
            try {
                $statement->closeCursor();
            } catch (\Throwable) {
                // A statement of a lost connection is dropped with it.
            }
        }
    }

    /**
     * Resolve every value to one pdo_firebird binds: a boolean as `BOOLEAN`, which Firebird does not take
     * from an integer, and binary data as a string, which it writes into a BLOB.
     *
     * @return array<array-key, Parameter>
     *
     * @throws DriverException A value cannot be bound.
     */
    private function normalizeParameters(iterable $parameters): array
    {
        $result = [];
        // An upsert binds a value more than once; a stream gives its contents only once.
        $streams = [];
        foreach ($parameters as $name => $parameter) {
            $type = \PDO::PARAM_STR;

            if ($parameter instanceof ParameterInterface) {
                $type = $parameter->getType();
                $parameter = $parameter->getValue();
            }

            if ($parameter instanceof \BackedEnum) {
                $type = \PDO::PARAM_STR;
                $parameter = $parameter->value;
            }

            if ($parameter instanceof \DateTimeInterface) {
                $parameter = $this->formatDatetime($parameter);
            }

            if (\is_resource($parameter)) {
                $parameter = $streams[\get_resource_id($parameter)] ??= \stream_get_contents($parameter);
            }

            // PDO turns a Stringable into its text when it binds it, as the other drivers leave it to.
            \is_scalar($parameter) || $parameter === null || $parameter instanceof \Stringable
                or throw new DriverException(\sprintf('Unable to bind a value of type `%s`.', \get_debug_type($parameter)));

            $result[$name] = new Parameter($parameter, match (true) {
                \is_bool($parameter) => \PDO::PARAM_BOOL,
                $parameter === null => \PDO::PARAM_NULL,
                $type === \PDO::PARAM_LOB => \PDO::PARAM_STR,
                default => $type,
            });
        }

        return $result;
    }
}
