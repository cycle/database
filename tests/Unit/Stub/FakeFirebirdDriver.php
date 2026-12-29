<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Stub;

use Cycle\Database\Config\Firebird\TcpConnectionConfig;
use Cycle\Database\Config\FirebirdDriverConfig;
use Cycle\Database\Driver\Firebird\FirebirdDriver;
use Cycle\Database\Driver\PDOInterface;
use Cycle\Testing\Database\Mock\FakePDO;

/**
 * A Firebird driver over a scripted PDO instead of a server.
 */
final class FakeFirebirdDriver extends FirebirdDriver
{
    public PDOInterface $fake;

    /** Make the next savepoint release fail. */
    public bool $failSavepointRelease = false;

    /** Primary keys by full table name, in place of introspection; `null` asks the server. */
    public ?array $primaryKeyMap = null;

    /** @var list<array{string, string}> The prefix and table of every primary key lookup. */
    public array $primaryKeyLookups = [];

    private bool $connected = false;

    public static function make(
        string $timezone = 'UTC',
        bool $queryCache = true,
        array $options = [],
        bool $readonly = false,
    ): self {
        $driver = self::create(new FirebirdDriverConfig(
            connection: new TcpConnectionConfig('/data/app.fdb'),
            timezone: $timezone,
            queryCache: $queryCache,
            readonly: $readonly,
            options: $options,
        ));
        $driver->fake = new FakePDO();

        return $driver;
    }

    /**
     * A driver over a {@see RoutedPDO}, which answers by the SQL instead of in order.
     */
    public static function routed(bool $queryCache = true, bool $readonly = false): self
    {
        $driver = self::make(queryCache: $queryCache, readonly: $readonly);
        $driver->fake = new RoutedPDO();

        return $driver;
    }

    public function fakePdo(): FakePDO
    {
        \assert($this->fake instanceof FakePDO);

        return $this->fake;
    }

    public function routedPdo(): RoutedPDO
    {
        \assert($this->fake instanceof RoutedPDO);

        return $this->fake;
    }

    /**
     * @return list<RoutedPDOStatement>
     */
    public function cached(): array
    {
        /** @var list<RoutedPDOStatement> */
        return \array_values($this->queryCache);
    }

    /**
     * @return list<string>
     */
    public function queries(): array
    {
        return $this->fakePdo()->queries();
    }

    public function cachedStatements(): int
    {
        return \count($this->queryCache);
    }

    #[\Override]
    public function connect(): void
    {
        $this->connected = true;
    }

    #[\Override]
    public function isConnected(): bool
    {
        return $this->connected;
    }

    #[\Override]
    public function disconnect(): void
    {
        parent::disconnect();
        $this->connected = false;
    }

    #[\Override]
    public function getPrimaryKey(string $prefix, string $table): ?string
    {
        if ($this->primaryKeyMap === null) {
            return parent::getPrimaryKey($prefix, $table);
        }

        $this->primaryKeyLookups[] = [$prefix, $table];

        return $this->primaryKeyMap[$prefix . $table] ?? null;
    }

    #[\Override]
    protected function releaseSavepoint(int $level): void
    {
        $this->failSavepointRelease and throw new \RuntimeException('release failed');

        parent::releaseSavepoint($level);
    }

    #[\Override]
    protected function getPDO(): PDOInterface
    {
        $this->connected = true;

        return $this->fake;
    }
}
