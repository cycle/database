<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Stub;

use Cycle\Database\Driver\PDOStatementInterface;

/**
 * A statement of {@see ReturningPDO}: it records its executions and fills the variables bound for output.
 */
final class ReturningPDOStatement implements PDOStatementInterface
{
    private array $values = [];
    private array $outputs = [];
    private array $rows = [];

    public function __construct(
        public readonly string $queryString,
        private readonly array $returned,
        private readonly \Closure $record,
    ) {}

    public function execute(?array $params = null): bool
    {
        $this->rows = ($this->record)($this->queryString, $this->values);
        $i = 0;
        foreach ($this->outputs as &$output) {
            $output = $this->returned[$i++] ?? null;
        }

        return true;
    }

    public function bindParam(int|string $param, mixed &$var, int $type = \PDO::PARAM_STR, ?int $maxLength = null, mixed $driverOptions = null): bool
    {
        if (($type & \PDO::PARAM_INPUT_OUTPUT) !== 0) {
            $this->outputs[$param] = &$var;
        } else {
            $this->values[$param] = $var;
        }

        return true;
    }

    public function bindValue(int|string $param, mixed $value, int $type = \PDO::PARAM_STR): bool
    {
        $this->values[$param] = $value;

        return true;
    }

    public function fetch(int $mode = \PDO::FETCH_BOTH, int $cursorOrientation = \PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $row = \array_shift($this->rows) ?? false;
        $row instanceof \Throwable and throw $row;

        return $row;
    }

    public function bindColumn(int|string $column, mixed &$var, int $type = \PDO::PARAM_STR, ?int $maxLength = null, mixed $driverOptions = null): bool
    {
        return true;
    }

    public function rowCount(): int
    {
        return 1;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = \array_shift($this->rows);

        return $row === null ? false : \array_values($row)[$column];
    }

    public function fetchAll(int $mode = \PDO::FETCH_BOTH, mixed ...$args): array
    {
        $rows = $this->rows;
        $this->rows = [];

        return $mode === \PDO::FETCH_NUM ? \array_map(\array_values(...), $rows) : $rows;
    }

    public function fetchObject(?string $class = \stdClass::class, array $constructorArgs = []): object|false
    {
        return false;
    }

    public function errorCode(): ?string
    {
        return null;
    }

    public function errorInfo(): array
    {
        return [];
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        return true;
    }

    public function getAttribute(int $name): mixed
    {
        return null;
    }

    public function columnCount(): int
    {
        return 0;
    }

    public function getColumnMeta(int $column): array|false
    {
        return false;
    }

    public function setFetchMode($mode, $className = null, ...$params)
    {
        return true;
    }

    public function nextRowset(): bool
    {
        return false;
    }

    public function closeCursor(): bool
    {
        return true;
    }

    public function debugDumpParams(): ?bool
    {
        return null;
    }

    public function getIterator(): \Iterator
    {
        return new \ArrayIterator($this->fetchAll());
    }
}
