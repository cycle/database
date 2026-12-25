<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Stub;

use Cycle\Database\Driver\PDOInterface;
use Cycle\Database\Driver\PDOStatementInterface;

/**
 * A PDO whose statements write the given values into the output variables bound by reference, the way
 * pdo_oci fills the targets of `RETURNING … INTO`.
 */
final class ReturningPDO implements PDOInterface
{
    /** @var list<array{sql: string, params: array}> */
    public array $executed = [];

    /**
     * @param list<mixed> $returned Values for the output parameters, in order.
     * @param list<list<array<string, mixed>|\Throwable>> $results Rows of the statements, one list per execution;
     *        a throwable in place of a row is thrown by the fetch that reaches it.
     */
    public function __construct(
        private readonly array $returned,
        public array $results = [],
    ) {}

    public function prepare(string $query, array $options = []): PDOStatementInterface
    {
        $pdo = $this;

        return new ReturningPDOStatement($query, $this->returned, static function (string $sql, array $params) use ($pdo): array {
            $pdo->executed[] = ['sql' => $sql, 'params' => $params];

            return \array_shift($pdo->results) ?? [];
        });
    }

    public function beginTransaction(): bool
    {
        return true;
    }

    public function commit(): bool
    {
        return true;
    }

    public function rollBack(): bool
    {
        return true;
    }

    public function inTransaction(): bool
    {
        return false;
    }

    public function exec(string $statement): int|false
    {
        return 0;
    }

    public function query($statement, $mode = \PDO::ATTR_DEFAULT_FETCH_MODE, ...$fetch_mode_args): PDOStatementInterface|false
    {
        return false;
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return false;
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        return true;
    }

    public function getAttribute(int $attribute): mixed
    {
        return null;
    }

    public function errorCode(): ?string
    {
        return null;
    }

    public function errorInfo(): array
    {
        return [];
    }

    public function quote(string $string, int $type = \PDO::PARAM_STR): string|false
    {
        return "'" . $string . "'";
    }
}
