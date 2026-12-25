<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle;

use Cycle\Database\Config\DriverConfig;
use Cycle\Database\Config\OracleDriverConfig;
use Cycle\Database\Driver\CursorInterface;
use Cycle\Database\Driver\CursorOptions;
use Cycle\Database\Driver\Driver;
use Cycle\Database\Driver\Oracle\Query\OracleDeleteQuery;
use Cycle\Database\Driver\Oracle\Query\OracleInsertQuery;
use Cycle\Database\Driver\Oracle\Query\OracleSelectQuery;
use Cycle\Database\Driver\Oracle\Query\OracleUpdateQuery;
use Cycle\Database\Driver\PDOInterface;
use Cycle\Database\Driver\PDOStatementInterface;
use Cycle\Database\Exception\DriverException;
use Cycle\Database\Exception\ReadonlyConnectionException;
use Cycle\Database\Exception\StatementException;
use Cycle\Database\Injection\ParameterInterface;
use Cycle\Database\Query\Interpolator;
use Cycle\Database\Query\QueryBuilder;
use Cycle\Database\StatementInterface;

/**
 * Oracle Database 12.2+ driver over pdo_oci.
 *
 * Identifiers are always quoted, so they keep their case: a table made as `users` is the
 * dictionary name `users`, not `USERS`. Tables are looked up in the current schema.
 */
class OracleDriver extends Driver implements CursorInterface
{
    /**
     * Prepared statements kept per connection, well below the default `OPEN_CURSORS` of 300.
     */
    private const STATEMENT_CACHE_SIZE = 50;

    /**
     * Largest binary value a parameter takes: its hex text must fit the 32767 bytes of a bind.
     */
    private const MAX_LOB_BYTES = 16383;

    /**
     * Oracle error codes ({@see \PDOException::$errorInfo}[1]) of a broken or refused connection.
     */
    private const CONNECTION_ERRORS = [
        28,    // your session has been killed
        1012,  // not logged on
        1033,  // initialization or shutdown in progress
        1034,  // Oracle not available
        1089,  // immediate shutdown in progress
        2396,  // exceeded maximum idle time
        3113,  // end-of-file on communication channel
        3114,  // not connected to Oracle
        3135,  // connection lost contact
        12170, // connect timeout occurred
        12514, // listener does not currently know of service
        12528, // listener: all appropriate instances are blocking new connections
        12537, // TNS: connection closed
        12541, // no listener
        12543, // destination host unreachable
        12545, // target host or object does not exist
    ];

    /**
     * Oracle error codes of an integrity constraint violation.
     */
    private const CONSTRAINT_ERRORS = [
        1,    // unique constraint violated
        1400, // cannot insert NULL
        1407, // cannot update to NULL
        2290, // check constraint violated
        2291, // parent key not found
        2292, // child record found
    ];

    /**
     * Cached primary keys, by full table name; `null` for none or a composite one.
     *
     * @var array<non-empty-string, non-empty-string|null>
     */
    private array $primaryKeys = [];

    /**
     * Set by a cursor for its next prepared statement, which bypasses the statement cache.
     */
    private bool $preparingCursor = false;

    /**
     * @param OracleDriverConfig $config
     */
    #[\Override]
    public static function create(DriverConfig $config): static
    {
        return new static(
            $config,
            new OracleHandler(),
            new OracleCompiler('""'),
            new QueryBuilder(
                new OracleSelectQuery(),
                new OracleInsertQuery(),
                new OracleUpdateQuery(),
                new OracleDeleteQuery(),
            ),
        );
    }

    #[\Override]
    public function getType(): string
    {
        return 'Oracle';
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
     * pdo_oci has no `lastInsertId()`; {@see OracleInsertQuery} reads generated keys with
     * `RETURNING … INTO` instead.
     */
    #[\Override]
    public function lastInsertID(?string $sequence = null)
    {
        if ($sequence === null) {
            return null;
        }

        return $this->query(
            \sprintf('SELECT %s.CURRVAL FROM DUAL', $this->identifier($sequence)),
        )->fetchColumn();
    }

    /**
     * Execute a DML statement ending with `RETURNING … INTO ?, ?` and return the returned values.
     *
     * The first `count($parameters)` placeholders take the parameters; the trailing `$returning`
     * placeholders receive the values.
     *
     * @param non-empty-string $query
     * @param positive-int $returning Number of output placeholders at the end of the query.
     *
     * @return list<mixed>
     *
     * @throws StatementException
     * @throws ReadonlyConnectionException
     * @psalm-taint-sink sql $query
     */
    public function executeReturning(string $query, array $parameters, int $returning): array
    {
        $this->isReadonly() and throw ReadonlyConnectionException::onWriteStatementExecution();

        $queryStart = \microtime(true);
        try {
            $statement = $this->bindParameters($this->prepare($query), $parameters);
            \assert($statement instanceof OracleStatement);

            $offset = \count($parameters);
            for ($i = 1; $i <= $returning; ++$i) {
                $statement->bindOutput($offset + $i);
            }

            $statement->execute();

            $result = [];
            for ($i = 1; $i <= $returning; ++$i) {
                $result[] = $statement->boundValue($offset + $i);
            }

            return $result;
        } catch (\Throwable $e) {
            throw $this->mapException($e, Interpolator::interpolate($query, $parameters));
        } finally {
            $this->logger?->info(
                $this->config->options['logInterpolatedQueries']
                    ? Interpolator::interpolate($query, $parameters, $this->config->options)
                    : $query,
                $this->defineLoggerContext($queryStart, null),
            );
        }
    }

    /**
     * Every Oracle query reads one consistent snapshot, taken when it starts, and pdo_oci fetches
     * its rows in prefetch-sized batches, so the result set of a plain SELECT is the cursor. A long
     * iteration can fail with ORA-01555 once the server's undo no longer holds that snapshot.
     *
     * The transaction is required to keep the {@see CursorInterface} contract the same for every driver;
     * the snapshot does not depend on it, so the cursor keeps reading after a commit, where Postgres fails.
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
                'Oracle cursor requires an active transaction. '
                . 'Wrap the cursor iteration in Database::transaction() or call beginTransaction() before cursor().',
            );
        }

        // A statement of its own, outside the cache: a cached one would share its rows with an
        // open result of the same query, and restart when that query runs during the iteration.
        $this->preparingCursor = true;
        $cursor = $this->statement($statement, $parameters);

        try {
            while (($row = $cursor->fetch($mode)) !== false) {
                yield $row;
            }
        } catch (\PDOException $e) {
            throw $this->mapException($e, Interpolator::interpolate($statement, $parameters));
        }
    }

    /**
     * Oracle takes the isolation level as the first statement of a transaction, and pdo_oci starts
     * the transaction lazily, so the level is set after `beginTransaction()`, not before.
     */
    #[\Override]
    public function beginTransaction(?string $isolationLevel = null): bool
    {
        $result = parent::beginTransaction();

        if ($isolationLevel !== null && $this->transactionLevel === 1) {
            $this->setIsolationLevel($isolationLevel);
        }

        return $result;
    }

    /**
     * Oracle has only READ COMMITTED and SERIALIZABLE: a level it lacks is raised to the next
     * stricter one, as the SQL standard allows.
     */
    #[\Override]
    protected function setIsolationLevel(string $level): void
    {
        parent::setIsolationLevel(match (\strtoupper($level)) {
            self::ISOLATION_READ_UNCOMMITTED => self::ISOLATION_READ_COMMITTED,
            self::ISOLATION_REPEATABLE_READ => self::ISOLATION_SERIALIZABLE,
            default => $level,
        });
    }

    #[\Override]
    protected function createPDO(): \PDO|PDOInterface
    {
        $pdo = parent::createPDO();
        $this->configureSession($pdo);

        return $pdo;
    }

    /**
     * Implicit string conversions follow these formats; they match how the driver binds dates.
     */
    protected function configureSession(\PDO|PDOInterface $pdo): void
    {
        $pdo->exec(
            "ALTER SESSION SET NLS_DATE_FORMAT = 'YYYY-MM-DD HH24:MI:SS'"
            . " NLS_TIMESTAMP_FORMAT = 'YYYY-MM-DD HH24:MI:SS.FF'"
            . " NLS_TIMESTAMP_TZ_FORMAT = 'YYYY-MM-DD HH24:MI:SS.FF TZH:TZM'"
            . " NLS_NUMERIC_CHARACTERS = '.,'"
            . " TIME_ZONE = '" . \str_replace("'", "''", $this->config->timezone) . "'",
        );
    }

    /**
     * The cache keeps the wrapper, whose bound values pdo_oci references, and at most
     * {@see self::STATEMENT_CACHE_SIZE} statements: each one holds an open cursor on the server.
     *
     * @psalm-param non-empty-string $query
     */
    #[\Override]
    protected function prepare(string $query): OracleStatement
    {
        if ($this->preparingCursor) {
            $this->preparingCursor = false;
            $statement = $this->getPDO()->prepare($query);
            $statement === false and throw new DriverException('Unable to prepare the statement.');

            return new OracleStatement($statement);
        }

        $statement = parent::prepare($query);
        if ($statement instanceof OracleStatement) {
            return $statement;
        }

        $wrapper = new OracleStatement($statement);

        if (($this->queryCache[$query] ?? null) === $statement) {
            $this->queryCache[$query] = $wrapper;

            if (\count($this->queryCache) > self::STATEMENT_CACHE_SIZE) {
                unset($this->queryCache[\array_key_first($this->queryCache)]);
            }
        }

        return $wrapper;
    }

    /**
     * Strings are bound with their length, so a string over 4000 bytes reaches a CLOB column.
     *
     * @param \PDOStatement<*>|PDOStatementInterface $statement
     * @return \PDOStatement<*>|PDOStatementInterface
     */
    #[\Override]
    protected function bindParameters(
        \PDOStatement|PDOStatementInterface $statement,
        iterable $parameters,
    ): \PDOStatement|PDOStatementInterface {
        \assert($statement instanceof OracleStatement);

        $index = 0;
        foreach ($parameters as $name => $parameter) {
            if (\is_string($name)) {
                $index = $name;
            } else {
                $index++;
            }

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

            if ($type === \PDO::PARAM_LOB) {
                $parameter === null
                    ? $statement->bindValue($index, null, \PDO::PARAM_NULL)
                    : $statement->bindString($index, self::lobToHex($parameter));
                continue;
            }

            match (true) {
                \is_bool($parameter) => $statement->bindValue($index, (int) $parameter, \PDO::PARAM_INT),
                \is_string($parameter) => $statement->bindString($index, $parameter),
                default => $statement->bindValue($index, $parameter, $type),
            };
        }

        return $statement;
    }

    /**
     * Oracle has no `RELEASE SAVEPOINT`: a savepoint lives until the transaction ends.
     */
    #[\Override]
    protected function releaseSavepoint(int $level): void
    {
        $this->logger?->info("Transaction: release savepoint 'SVP{$level}'");
    }

    #[\Override]
    protected function mapException(\Throwable $exception, string $query): StatementException
    {
        $code = self::getOracleCode($exception);

        if ($code !== null && \in_array($code, self::CONNECTION_ERRORS, true)) {
            return new StatementException\ConnectionException($exception, $query);
        }

        if ($code !== null && \in_array($code, self::CONSTRAINT_ERRORS, true)) {
            return new StatementException\ConstrainException($exception, $query);
        }

        return new StatementException($exception, $query);
    }

    /**
     * pdo_oci binds a LOB from a stream only into a locator of `RETURNING … INTO`. Bytes bound as hex
     * text reach a BLOB or RAW column through the implicit HEXTORAW conversion, within the 32767 bytes
     * of text a bind takes.
     *
     * @throws DriverException The value is over {@see self::MAX_LOB_BYTES}.
     */
    private static function lobToHex(mixed $value): string
    {
        $bytes = (string) (\is_resource($value) ? \stream_get_contents($value) : $value);

        \strlen($bytes) <= self::MAX_LOB_BYTES or throw new DriverException(\sprintf(
            'Oracle driver binds at most %d bytes of binary data, %d given.',
            self::MAX_LOB_BYTES,
            \strlen($bytes),
        ));

        return \bin2hex($bytes);
    }

    /**
     * Read the `ORA-NNNNN` number of a pdo_oci exception.
     */
    private static function getOracleCode(\Throwable $exception): ?int
    {
        $errorInfo = $exception instanceof \PDOException ? $exception->errorInfo : null;

        if (\is_array($errorInfo) && \is_int($errorInfo[1] ?? null) && $errorInfo[1] > 0) {
            return $errorInfo[1];
        }

        if (\preg_match('/ORA-(\d{5})/', $exception->getMessage(), $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }
}
