<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Config\Firebird;

use Cycle\Database\Config\ProvidesSourceString;

class TcpConnectionConfig extends ConnectionConfig implements ProvidesSourceString
{
    /**
     * @var positive-int
     */
    public int $port;

    /**
     * @param non-empty-string $database The database file path on the server, or its alias from `databases.conf`.
     * @param non-empty-string $host
     * @param numeric-string|positive-int $port
     * @param non-empty-string $charset The connection character set.
     * @param non-empty-string|null $role
     * @param non-empty-string|null $user
     * @param non-empty-string|null $password
     */
    public function __construct(
        public string $database,
        public string $host = 'localhost',
        int|string $port = 3050,
        public string $charset = 'UTF8',
        public ?string $role = null,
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
        return $this->database;
    }

    /**
     * Returns the Firebird-specific PDO DataSourceName:
     * <code>
     *  firebird:dbname=localhost/3050:/var/lib/firebird/data/app.fdb;charset=UTF8
     * </code>
     *
     * {@inheritDoc}
     */
    #[\Override]
    public function getDsn(): string
    {
        $config = [
            'dbname' => \sprintf('%s/%d:%s', $this->host, $this->port, $this->database),
            'charset' => $this->charset,
            'role' => $this->role,
        ];

        return \sprintf('%s:%s', $this->getName(), $this->dsn($config));
    }
}
