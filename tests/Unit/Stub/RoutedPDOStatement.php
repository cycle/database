<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Stub;

use Cycle\Database\Driver\PDOStatementInterface;
use Cycle\Testing\Database\Mock\FakePDOStatement;

/**
 * A statement of {@see RoutedPDO}: keeps the type of every bound value and counts its closed cursors.
 */
final class RoutedPDOStatement implements PDOStatementInterface
{
    public int $closed = 0;

    /** @var array<array-key, array{mixed, int}> */
    private array $bound = [];

    private FakePDOStatement $rows;

    /** Thrown by the fetch after the last row. */
    private ?\Throwable $failure = null;

    public function __construct(
        public readonly string $queryString,
        private readonly RoutedPDO $pdo,
    ) {
        $this->rows = new FakePDOStatement($queryString, static fn(): array => []);
    }

    #[\Override]
    public function getIterator(): \Iterator
    {
        return $this->rows->getIterator();
    }

    #[\Override]
    public function execute(?array $params = null): bool
    {
        $rows = $this->pdo->run($this->queryString, $this->bound);
        $this->failure = null;
        foreach ($rows as $index => $row) {
            if ($row instanceof \Throwable) {
                $this->failure = $row;
                $rows = \array_slice($rows, 0, $index);
                break;
            }
        }
        $this->rows = new FakePDOStatement($this->queryString, static fn(): array => $rows);

        return $this->rows->execute();
    }

    #[\Override]
    public function fetch(
        int $mode = \PDO::FETCH_BOTH,
        int $cursorOrientation = \PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0,
    ): mixed {
        $row = $this->rows->fetch($mode, $cursorOrientation, $cursorOffset);
        $row === false && $this->failure !== null and throw $this->failure;

        return $row;
    }

    #[\Override]
    public function bindParam(
        int|string $param,
        mixed &$var,
        int $type = \PDO::PARAM_STR,
        ?int $maxLength = null,
        mixed $driverOptions = null,
    ): bool {
        $this->bound[$param] = [$var, $type];

        return true;
    }

    #[\Override]
    public function bindColumn(
        int|string $column,
        mixed &$var,
        int $type = \PDO::PARAM_STR,
        ?int $maxLength = null,
        mixed $driverOptions = null,
    ): bool {
        return true;
    }

    #[\Override]
    public function bindValue(int|string $param, mixed $value, int $type = \PDO::PARAM_STR): bool
    {
        $this->bound[$param] = [$value, $type];

        return true;
    }

    #[\Override]
    public function rowCount(): int
    {
        return 0;
    }

    #[\Override]
    public function fetchColumn(int $column = 0): mixed
    {
        return $this->rows->fetchColumn($column);
    }

    #[\Override]
    public function fetchAll(int $mode = \PDO::FETCH_BOTH, mixed ...$args): array
    {
        return $this->rows->fetchAll($mode, ...$args);
    }

    #[\Override]
    public function fetchObject(?string $class = \stdClass::class, array $constructorArgs = []): object|false
    {
        return $this->rows->fetchObject($class, $constructorArgs);
    }

    #[\Override]
    public function errorCode(): ?string
    {
        return null;
    }

    #[\Override]
    public function errorInfo(): array
    {
        return ['00000', null, null];
    }

    #[\Override]
    public function setAttribute(int $attribute, mixed $value): bool
    {
        return true;
    }

    #[\Override]
    public function getAttribute(int $name): mixed
    {
        return null;
    }

    #[\Override]
    public function columnCount(): int
    {
        return $this->rows->columnCount();
    }

    #[\Override]
    public function getColumnMeta(int $column): array|false
    {
        return false;
    }

    /**
     * @param mixed $mode
     * @param mixed $className
     * @param mixed ...$params
     * @return true
     */
    #[\Override]
    public function setFetchMode($mode, $className = null, ...$params)
    {
        return true;
    }

    #[\Override]
    public function nextRowset(): bool
    {
        return false;
    }

    #[\Override]
    public function closeCursor(): bool
    {
        ++$this->closed;

        return $this->rows->closeCursor();
    }

    #[\Override]
    public function debugDumpParams(): ?bool
    {
        return null;
    }
}
