<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Config\Oracle;

use Cycle\Database\Config\ProvidesSourceString;

class TcpConnectionConfig extends ConnectionConfig implements ProvidesSourceString
{
    /**
     * @var positive-int
     */
    public int $port;

    /**
     * @param non-empty-string $service The service name of the database, e.g. `FREEPDB1` or `XEPDB1`.
     * @param non-empty-string $host
     * @param numeric-string|positive-int $port
     * @param non-empty-string $charset The client character set, e.g. `AL32UTF8`.
     * @param non-empty-string|null $user
     * @param non-empty-string|null $password
     */
    public function __construct(
        public string $service,
        public string $host = 'localhost',
        int|string $port = 1521,
        public string $charset = 'AL32UTF8',
        ?string $user = null,
        ?string $password = null,
        array $options = [],
    ) {
        $this->port = (int) $port;

        parent::__construct($user, $password, $options);
    }

    #[\Override]
    public function getSourceString(): string
    {
        return $this->service;
    }

    /**
     * Returns the Oracle-specific PDO DataSourceName in the Easy Connect form:
     * <code>
     *  oci:dbname=//localhost:1521/FREEPDB1;charset=AL32UTF8
     * </code>
     *
     * {@inheritDoc}
     */
    #[\Override]
    public function getDsn(): string
    {
        $config = [
            'dbname' => \sprintf('//%s:%d/%s', $this->host, $this->port, $this->service),
            'charset' => $this->charset,
        ];

        return \sprintf('%s:%s', $this->getName(), $this->dsn($config));
    }
}
