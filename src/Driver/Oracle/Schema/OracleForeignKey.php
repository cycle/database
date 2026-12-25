<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle\Schema;

use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Schema\AbstractForeignKey;

/**
 * Oracle has no `ON UPDATE` and knows only `CASCADE` and `SET NULL` for `ON DELETE`. Any other rule is
 * kept as the default `NO ACTION`, the way the database reports it.
 */
class OracleForeignKey extends AbstractForeignKey
{
    private const SET_NULL = 'SET NULL';

    /**
     * @param array{
     *     CONSTRAINT_NAME: string,
     *     DELETE_RULE: string,
     *     COLUMNS: list<string>,
     *     R_TABLE_NAME: string,
     *     R_COLUMNS: list<string>,
     * } $schema
     */
    public static function createInstance(string $table, string $tablePrefix, array $schema): self
    {
        $foreign = new self($table, $tablePrefix, $schema['CONSTRAINT_NAME']);

        $foreign->columns = $schema['COLUMNS'];
        $foreign->foreignTable = $schema['R_TABLE_NAME'];
        $foreign->foreignKeys = $schema['R_COLUMNS'];
        $foreign->deleteRule = self::normalizeRule($schema['DELETE_RULE']);

        return $foreign;
    }

    #[\Override]
    public function onDelete(string $rule = self::NO_ACTION): self
    {
        $this->deleteRule = self::normalizeRule($rule);

        return $this;
    }

    #[\Override]
    public function onUpdate(string $rule = self::NO_ACTION): self
    {
        return $this;
    }

    #[\Override]
    public function sqlStatement(DriverInterface $driver): string
    {
        $statement = [
            'CONSTRAINT',
            $driver->identifier($this->name),
            'FOREIGN KEY',
            '(' . $this->packColumns($driver, $this->columns) . ')',
            'REFERENCES ' . $driver->identifier($this->foreignTable),
            '(' . $this->packColumns($driver, $this->foreignKeys) . ')',
        ];

        $this->deleteRule === self::NO_ACTION or $statement[] = "ON DELETE {$this->deleteRule}";

        return \implode(' ', $statement);
    }

    private static function normalizeRule(string $rule): string
    {
        $rule = \strtoupper($rule);

        return $rule === self::CASCADE || $rule === self::SET_NULL ? $rule : self::NO_ACTION;
    }
}
