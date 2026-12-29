<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Stub;

use Cycle\Database\Driver\PDOInterface;
use Cycle\Database\Driver\PDOStatementInterface;

/**
 * A PDO that answers a statement by the first route whose needle its SQL contains, and logs what the driver did:
 * the executed statements with the bound values and types, transactions, and attributes in the order they were set.
 */
final class RoutedPDO implements PDOInterface
{
    /** @var list<array{sql: string, params: array<array-key, array{mixed, int}>}> */
    public array $executed = [];

    /** @var list<string> BEGIN, COMMIT, ROLLBACK and every exec() statement, in order. */
    public array $log = [];

    /** @var list<array{int, mixed}> */
    public array $attributesSet = [];

    /** @var list<RoutedPDOStatement> Every prepared statement, cached or not. */
    public array $prepared = [];

    /** @var list<array{string, list<array<array-key, mixed>|\Throwable>|\Throwable|\Closure}> */
    private array $routes = [];

    /** @var array<int, mixed> */
    private array $attributes = [];

    private bool $inTransaction = false;

    /**
     * @param list<array<array-key, mixed>|\Throwable>|\Throwable|\Closure(array<array-key, array{mixed, int}>): list<array<array-key, mixed>> $rows
     *        Rows, an error to throw, or a function of the bound values that gives the rows. An error among
     *        the rows is thrown by the fetch that reaches it.
     */
    public function on(string $needle, array|\Throwable|\Closure $rows): self
    {
        $this->routes[] = [$needle, $rows];

        return $this;
    }

    /**
     * @return list<string>
     */
    public function queries(): array
    {
        return \array_column($this->executed, 'sql');
    }

    /**
     * @param array<array-key, array{mixed, int}> $bound
     * @return list<array<array-key, mixed>|\Throwable>
     *
     * @internal Called by {@see RoutedPDOStatement::execute()}.
     */
    public function run(string $sql, array $bound): array
    {
        $this->executed[] = ['sql' => $sql, 'params' => $bound];

        foreach ($this->routes as [$needle, $rows]) {
            if (\str_contains($sql, $needle)) {
                $rows instanceof \Throwable and throw $rows;

                return $rows instanceof \Closure ? $rows($bound) : $rows;
            }
        }

        return [];
    }

    #[\Override]
    public function prepare(string $query, array $options = []): PDOStatementInterface
    {
        return $this->prepared[] = new RoutedPDOStatement($query, $this);
    }

    #[\Override]
    public function query($statement, $mode = \PDO::ATTR_DEFAULT_FETCH_MODE, ...$fetch_mode_args): PDOStatementInterface
    {
        $prepared = $this->prepare((string) $statement);
        $prepared->execute();

        return $prepared;
    }

    #[\Override]
    public function exec(string $statement): int
    {
        $this->log[] = $statement;

        return 0;
    }

    #[\Override]
    public function beginTransaction(): bool
    {
        $this->log[] = 'BEGIN';
        $this->inTransaction = true;

        return true;
    }

    #[\Override]
    public function commit(): bool
    {
        $this->log[] = 'COMMIT';
        $this->inTransaction = false;

        return true;
    }

    #[\Override]
    public function rollBack(): bool
    {
        $this->log[] = 'ROLLBACK';
        $this->inTransaction = false;

        return true;
    }

    #[\Override]
    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    #[\Override]
    public function lastInsertId(?string $name = null): string|false
    {
        return false;
    }

    #[\Override]
    public function setAttribute(int $attribute, mixed $value): bool
    {
        $this->attributesSet[] = [$attribute, $value];
        $this->attributes[$attribute] = $value;

        return true;
    }

    #[\Override]
    public function getAttribute(int $attribute): mixed
    {
        return $this->attributes[$attribute] ?? null;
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
    public function quote(string $string, int $type = \PDO::PARAM_STR): string
    {
        return "'" . \str_replace("'", "''", $string) . "'";
    }
}
