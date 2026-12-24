<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Stub;

use Cycle\Database\Config\Oracle\TcpConnectionConfig;
use Cycle\Database\Config\OracleDriverConfig;
use Cycle\Database\Driver\Oracle\OracleDriver;
use Cycle\Database\Driver\PDOInterface;
use Cycle\Testing\Database\Mock\FakePDO;

/**
 * An Oracle driver over a scripted PDO: it configures the session on the fake instead of a server.
 */
final class FakeOracleDriver extends OracleDriver
{
    public PDOInterface $fake;
    private bool $sessionConfigured = false;

    public static function make(array $options = [], string $timezone = 'UTC', bool $queryCache = true): self
    {
        $driver = self::create(new OracleDriverConfig(
            connection: new TcpConnectionConfig('FREEPDB1'),
            timezone: $timezone,
            queryCache: $queryCache,
            options: $options,
        ));
        $driver->fake = new FakePDO();

        return $driver;
    }

    public function withPdo(PDOInterface $pdo): self
    {
        $this->fake = $pdo;

        return $this;
    }

    public function fakePdo(): FakePDO
    {
        \assert($this->fake instanceof FakePDO);

        return $this->fake;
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
        $this->getPDO();
    }

    #[\Override]
    protected function getPDO(): PDOInterface
    {
        if (!$this->sessionConfigured) {
            $this->sessionConfigured = true;
            $this->configureSession($this->fake);
        }

        return $this->fake;
    }
}
