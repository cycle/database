<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle;

use Cycle\Database\Driver\PDOStatementInterface;

/**
 * Smooths over pdo_oci habits: a TIMESTAMP(0) value comes back as `Y-m-d H:i:s.`, a LOB as a stream
 * unless fetches are stringified, and a string longer than 4000 bytes bound by value overflows VARCHAR2
 * (ORA-01461).
 *
 * @internal
 *
 * @implements \IteratorAggregate<array-key, mixed>
 */
final class OracleStatement implements PDOStatementInterface
{
    public readonly string $queryString;

    /**
     * Values bound by reference must outlive the bind call, until the statement executes.
     *
     * @var array<array-key, mixed>
     */
    private array $bound = [];

    public function __construct(
        private readonly \PDOStatement|PDOStatementInterface $statement,
    ) {
        // A PDOStatementInterface implementation need not have the property.
        $this->queryString = \property_exists($statement, 'queryString') ? $statement->queryString : '';
    }

    /**
     * Bind a string with its length, so pdo_oci binds it as a LOB-capable buffer instead of VARCHAR2.
     */
    public function bindString(int|string $param, string $value): bool
    {
        $this->bound[$param] = $value;

        return $this->statement->bindParam($param, $this->bound[$param], \PDO::PARAM_STR, \max(1, \strlen($value)));
    }

    /**
     * Bind an output variable of `RETURNING … INTO`; read it with {@see self::boundValue()} after execution.
     *
     * @param positive-int $maxLength
     */
    public function bindOutput(int|string $param, int $maxLength = 4000): bool
    {
        // PHP 8.2 pdo_oci leaves an output variable that starts as null untouched; an empty string is filled.
        $this->bound[$param] = '';

        return $this->statement->bindParam(
            $param,
            $this->bound[$param],
            \PDO::PARAM_STR | \PDO::PARAM_INPUT_OUTPUT,
            $maxLength,
        );
    }

    public function boundValue(int|string $param): mixed
    {
        if (!\is_string($this->bound[$param] ?? null)) {
            return $this->bound[$param] ?? null;
        }

        // The pdo_oci bundled with PHP 8.2 and 8.3 fills an output string with malloc() and keeps the flags of the
        // interned '' it replaced, so PHP shares it without counting references and its allocator may resize or
        // free it while in use; PECL pdo_oci fixed it (php/pecl-database-pdo_oci#20).
        // pack() always builds a new string; sprintf('%s') would return the same one.
        return \pack('a*', $this->bound[$param]);
    }

    #[\Override]
    public function execute(?array $params = null): bool
    {
        return $this->statement->execute($params);
    }

    #[\Override]
    public function fetch(
        int $mode = \PDO::FETCH_BOTH,
        int $cursorOrientation = \PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0,
    ): mixed {
        return self::normalizeRow($this->statement->fetch($mode, $cursorOrientation, $cursorOffset));
    }

    #[\Override]
    public function bindParam(
        int|string $param,
        mixed &$var,
        int $type = \PDO::PARAM_STR,
        ?int $maxLength = null,
        mixed $driverOptions = null,
    ): bool {
        return $this->statement->bindParam($param, $var, $type, (int) $maxLength, $driverOptions);
    }

    #[\Override]
    public function bindColumn(
        int|string $column,
        mixed &$var,
        int $type = \PDO::PARAM_STR,
        ?int $maxLength = null,
        mixed $driverOptions = null,
    ): bool {
        return $this->statement->bindColumn($column, $var, $type, (int) $maxLength, $driverOptions);
    }

    #[\Override]
    public function bindValue(int|string $param, mixed $value, int $type = \PDO::PARAM_STR): bool
    {
        return $this->statement->bindValue($param, $value, $type);
    }

    #[\Override]
    public function rowCount(): int
    {
        return $this->statement->rowCount();
    }

    #[\Override]
    public function fetchColumn(int $column = 0): mixed
    {
        return self::normalizeValue($this->statement->fetchColumn($column));
    }

    #[\Override]
    public function fetchAll(int $mode = \PDO::FETCH_BOTH, mixed ...$args): array
    {
        $rows = $this->statement->fetchAll($mode, ...$args);

        foreach ($rows as $key => $row) {
            $rows[$key] = self::normalizeRow($row);
        }

        return $rows;
    }

    #[\Override]
    public function fetchObject(?string $class = \stdClass::class, array $constructorArgs = []): object|false
    {
        return $this->statement->fetchObject($class, $constructorArgs);
    }

    #[\Override]
    public function errorCode(): ?string
    {
        return $this->statement->errorCode();
    }

    #[\Override]
    public function errorInfo(): array
    {
        return $this->statement->errorInfo();
    }

    #[\Override]
    public function setAttribute(int $attribute, mixed $value): bool
    {
        return $this->statement->setAttribute($attribute, $value);
    }

    #[\Override]
    public function getAttribute(int $name): mixed
    {
        return $this->statement->getAttribute($name);
    }

    #[\Override]
    public function columnCount(): int
    {
        return $this->statement->columnCount();
    }

    #[\Override]
    public function getColumnMeta(int $column): array|false
    {
        return $this->statement->getColumnMeta($column);
    }

    #[\Override]
    public function setFetchMode($mode, $className = null, ...$params)
    {
        return $className === null
            ? $this->statement->setFetchMode($mode)
            : $this->statement->setFetchMode($mode, $className, ...$params);
    }

    #[\Override]
    public function nextRowset(): bool
    {
        return $this->statement->nextRowset();
    }

    /**
     * pdo_oci crashes when a statement executes again after `closeCursor()`; the cursor is closed
     * by the next execution or when the statement is freed.
     */
    #[\Override]
    public function closeCursor(): bool
    {
        return true;
    }

    #[\Override]
    public function debugDumpParams(): ?bool
    {
        return $this->statement->debugDumpParams();
    }

    #[\Override]
    public function getIterator(): \Generator
    {
        foreach ($this->statement as $row) {
            yield self::normalizeRow($row);
        }
    }

    private static function normalizeRow(mixed $row): mixed
    {
        if (!\is_array($row)) {
            return self::normalizeValue($row);
        }

        foreach ($row as $key => $value) {
            $row[$key] = self::normalizeValue($value);
        }

        return $row;
    }

    private static function normalizeValue(mixed $value): mixed
    {
        // A LOB is a stream when the connection turns ATTR_STRINGIFY_FETCHES off.
        if (\is_resource($value)) {
            $content = \stream_get_contents($value);

            return $content === false ? null : $content;
        }

        // NLS_TIMESTAMP_FORMAT ends in `.FF`, which leaves a bare dot after a TIMESTAMP(0) value. Only a value
        // that is exactly such a timestamp is trimmed, a fetched LOB string included.
        return \is_string($value)
            && \strlen($value) === 20
            && \preg_match('/\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\./', $value) === 1
            ? \substr($value, 0, 19)
            : $value;
    }
}
