<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Stub;

use Cycle\Database\Driver\PDOInterface;
use Cycle\Database\Driver\PDOStatementInterface;
use Cycle\Testing\Database\Mock\FakePDO;

/**
 * A scripted PDO that logs its statements and transaction calls in order, and can fail the next commit.
 */
final class TransactionLogPDO implements PDOInterface
{
    /** @var list<string> */
    public array $log = [];

    public ?\Throwable $failCommit = null;
    public ?\Throwable $failRollBack = null;

    public function __construct(
        public readonly FakePDO $fake = new FakePDO(),
    ) {}

    #[\Override]
    public function prepare(string $query, array $options = []): PDOStatementInterface
    {
        $this->log[] = $query;

        return $this->fake->prepare($query, $options);
    }

    #[\Override]
    public function beginTransaction(): bool
    {
        $this->log[] = 'BEGIN';

        return $this->fake->beginTransaction();
    }

    #[\Override]
    public function commit(): bool
    {
        $this->log[] = 'COMMIT';
        if ($this->failCommit !== null) {
            $e = $this->failCommit;
            $this->failCommit = null;
            # Firebird keeps the transaction a failed commit leaves.
            throw $e;
        }

        return $this->fake->commit();
    }

    #[\Override]
    public function rollBack(): bool
    {
        $this->log[] = 'ROLLBACK';
        if ($this->failRollBack !== null) {
            throw $this->failRollBack;
        }

        return $this->fake->rollBack();
    }

    #[\Override]
    public function inTransaction(): bool
    {
        return $this->fake->inTransaction();
    }

    #[\Override]
    public function exec(string $statement): int
    {
        $this->log[] = $statement;

        return $this->fake->exec($statement);
    }

    #[\Override]
    public function query($statement, $mode = \PDO::ATTR_DEFAULT_FETCH_MODE, ...$fetch_mode_args): PDOStatementInterface
    {
        $this->log[] = (string) $statement;

        return $this->fake->query($statement, $mode, ...$fetch_mode_args);
    }

    #[\Override]
    public function lastInsertId(?string $name = null): string|false
    {
        return $this->fake->lastInsertId($name);
    }

    #[\Override]
    public function setAttribute(int $attribute, mixed $value): bool
    {
        return $this->fake->setAttribute($attribute, $value);
    }

    #[\Override]
    public function getAttribute(int $attribute): mixed
    {
        return $this->fake->getAttribute($attribute);
    }

    #[\Override]
    public function errorCode(): ?string
    {
        return $this->fake->errorCode();
    }

    #[\Override]
    public function errorInfo(): array
    {
        return $this->fake->errorInfo();
    }

    #[\Override]
    public function quote(string $string, int $type = \PDO::PARAM_STR): string
    {
        return $this->fake->quote($string, $type);
    }
}
