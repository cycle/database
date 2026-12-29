<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Firebird\Query;

use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Driver\Firebird\FirebirdDriver;
use Cycle\Database\Exception\BuilderException;
use Cycle\Database\Exception\ReadonlyConnectionException;
use Cycle\Database\Injection\FragmentInterface;
use Cycle\Database\Query\InsertQuery;
use Cycle\Database\Query\QueryInterface;
use Cycle\Database\Query\QueryParameters;
use Cycle\Database\Query\ReturningInterface;
use Cycle\Database\StatementInterface;

/**
 * pdo_firebird has no last insert id: the generated key comes back through `RETURNING`.
 *
 * Firebird inserts one row per statement (see {@see \Cycle\Database\Driver\Firebird\FirebirdCompiler}): the
 * rows of a multi-row insert run one by one, in a transaction of their own, and the result is the one of the
 * first row.
 */
class FirebirdInsertQuery extends InsertQuery implements ReturningInterface
{
    /** @var FirebirdDriver|null */
    protected ?DriverInterface $driver = null;

    /** @var list<FragmentInterface|non-empty-string> */
    protected array $returningColumns = [];

    #[\Override]
    public function withDriver(DriverInterface $driver, ?string $prefix = null): QueryInterface
    {
        $driver instanceof FirebirdDriver or throw new BuilderException(
            'Firebird InsertQuery can be used only with Firebird driver',
        );

        return parent::withDriver($driver, $prefix);
    }

    /**
     * Set returning columns. If not set, the driver returns the primary key.
     */
    #[\Override]
    public function returning(string|FragmentInterface ...$columns): self
    {
        $columns === [] and throw new BuilderException('RETURNING clause should contain at least 1 column.');
        $this->onConflict === null or throw new BuilderException('Firebird does not support RETURNING in an upsert.');

        $this->returningColumns = $columns;

        return $this;
    }

    #[\Override]
    public function run(): mixed
    {
        $this->driver->isReadonly() and throw ReadonlyConnectionException::onWriteStatementExecution();

        if (\count($this->values) <= 1) {
            return $this->runRow($this);
        }

        $level = $this->driver->getTransactionLevel();
        $this->driver->beginTransaction();
        try {
            $result = null;
            foreach ($this->values as $i => $row) {
                $query = clone $this;
                $query->values = [$row];
                $value = $this->runRow($query);
                $i === 0 and $result = $value;
            }

            $this->driver->commitTransaction();
        } catch (\Throwable $e) {
            // Only the transaction or savepoint opened here: a failed commit has already left it.
            try {
                $this->driver->getTransactionLevel() > $level and $this->driver->rollbackTransaction();
            } catch (\Throwable) {
                // The first error tells why.
            }

            throw $e;
        }

        return $result;
    }

    #[\Override]
    public function getTokens(): array
    {
        return parent::getTokens() + ['return' => $this->getReturning()];
    }

    private function runRow(self $query): mixed
    {
        $params = new QueryParameters();
        $queryString = $query->sqlStatement($params);
        $return = $query->getReturning();

        if ($return === []) {
            $this->driver->execute($queryString, $params->getParameters());

            return null;
        }

        $result = $this->driver->query($queryString, $params->getParameters());

        try {
            // pdo_firebird gives an integer key as an int and a string key as it is.
            if ($this->returningColumns === [] || \count($this->returningColumns) === 1) {
                return $result->fetchColumn();
            }

            return $result->fetch(StatementInterface::FETCH_ASSOC);
        } finally {
            $result->close();
        }
    }

    /**
     * @return list<FragmentInterface|non-empty-string>
     */
    private function getReturning(): array
    {
        if ($this->onConflict !== null) {
            return [];
        }

        if ($this->returningColumns !== []) {
            return $this->returningColumns;
        }

        $primaryKey = $this->getPrimaryKey();

        return $primaryKey === null ? [] : [$primaryKey];
    }

    private function getPrimaryKey(): ?string
    {
        try {
            return $this->driver->getPrimaryKey($this->prefix ?? '', $this->table);
        } catch (\Throwable) {
            return null;
        }
    }
}
