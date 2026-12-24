<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle\Query;

use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Driver\Oracle\OracleDriver;
use Cycle\Database\Exception\BuilderException;
use Cycle\Database\Injection\FragmentInterface;
use Cycle\Database\Query\InsertQuery;
use Cycle\Database\Query\QueryInterface;
use Cycle\Database\Query\QueryParameters;
use Cycle\Database\Query\ReturningInterface;

/**
 * pdo_oci has no last insert id: the generated key comes back through `RETURNING … INTO`.
 */
class OracleInsertQuery extends InsertQuery implements ReturningInterface
{
    /** @var OracleDriver|null */
    protected ?DriverInterface $driver = null;

    /** @var list<FragmentInterface|non-empty-string> */
    protected array $returningColumns = [];

    #[\Override]
    public function withDriver(DriverInterface $driver, ?string $prefix = null): QueryInterface
    {
        $driver instanceof OracleDriver or throw new BuilderException(
            'Oracle InsertQuery can be used only with Oracle driver',
        );

        return parent::withDriver($driver, $prefix);
    }

    /**
     * Set returning columns. If not set, the driver returns the primary key of a single-row insert.
     */
    #[\Override]
    public function returning(string|FragmentInterface ...$columns): self
    {
        $columns === [] and throw new BuilderException('RETURNING clause should contain at least 1 column.');
        $this->onConflict === null or throw new BuilderException('Oracle does not support RETURNING in an upsert.');

        $this->returningColumns = \array_values($columns);

        return $this;
    }

    #[\Override]
    public function run(): mixed
    {
        $params = new QueryParameters();
        $queryString = $this->sqlStatement($params);
        $return = $this->getReturning();

        if ($return === []) {
            $this->driver->execute($queryString, $params->getParameters());

            return null;
        }

        $values = $this->driver->executeReturning($queryString, $params->getParameters(), \count($return));

        if ($this->returningColumns === []) {
            return \is_numeric($values[0]) ? (int) $values[0] : $values[0];
        }

        if (\count($values) === 1) {
            return $values[0];
        }

        $result = [];
        foreach ($this->returningColumns as $i => $column) {
            // An expression has no name to key its value by.
            $result[$column instanceof FragmentInterface ? $i : $column] = $values[$i];
        }

        return $result;
    }

    #[\Override]
    public function getTokens(): array
    {
        return parent::getTokens() + ['return' => $this->getReturning()];
    }

    /**
     * @return list<FragmentInterface|non-empty-string>
     */
    private function getReturning(): array
    {
        // Oracle returns into variables from a single-row insert only.
        if ($this->onConflict !== null || \count($this->values) > 1) {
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
            return $this->driver?->getPrimaryKey($this->prefix, $this->table);
        } catch (\Throwable) {
            return null;
        }
    }
}
