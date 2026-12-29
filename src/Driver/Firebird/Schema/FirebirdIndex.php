<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Firebird\Schema;

use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Exception\SchemaException;
use Cycle\Database\Schema\AbstractIndex;

/**
 * Firebird sorts a whole index one way: `CREATE DESCENDING INDEX`. An index whose columns are all
 * descending is made so; one mixing directions cannot be made.
 */
class FirebirdIndex extends AbstractIndex
{
    /**
     * @param list<array{name: string, unique: int|string|null, descending: int|string|null, column: string}> $schema
     *        Rows of one index in column order.
     */
    public static function createInstance(string $table, array $schema): self
    {
        $index = new self($table, $schema[0]['name']);
        $index->type = (int) $schema[0]['unique'] === 1 ? self::UNIQUE : self::NORMAL;
        $descending = (int) $schema[0]['descending'] === 1;

        foreach ($schema as $row) {
            $index->columns[] = $row['column'];
            $descending and $index->sort[$row['column']] = 'DESC';
        }

        return $index;
    }

    #[\Override]
    public function sqlStatement(DriverInterface $driver, bool $includeTable = true): string
    {
        $statement = [$this->isUnique() ? 'UNIQUE' : null, $this->isDescending() ? 'DESCENDING' : null, 'INDEX'];
        $statement[] = $driver->identifier($this->name);
        $includeTable and $statement[] = "ON {$driver->identifier($this->table)}";
        $statement[] = '(' . \implode(', ', \array_map($driver->identifier(...), $this->columns)) . ')';

        return \implode(' ', \array_filter($statement));
    }

    /**
     * Whether every column sorts descending; Firebird sorts a whole index one way.
     *
     * @throws SchemaException The columns are sorted in different directions.
     */
    public function isDescending(): bool
    {
        $directions = [];
        foreach ($this->columns as $column) {
            $directions[] = \strtoupper((string) ($this->sort[$column] ?? 'ASC')) === 'DESC';
        }

        $directions = \array_unique($directions);
        \count($directions) <= 1 or throw new SchemaException(
            "Firebird cannot sort the columns of index '{$this->name}' in different directions.",
        );

        return $directions === [true];
    }
}
