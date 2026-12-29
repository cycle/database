<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Firebird\Schema;

use Cycle\Database\Schema\AbstractForeignKey;

/**
 * Firebird reports the default `NO ACTION` rule as `RESTRICT`.
 */
class FirebirdForeignKey extends AbstractForeignKey
{
    /**
     * @param array{
     *     name: string,
     *     updateRule: string,
     *     deleteRule: string,
     *     columns: list<string>,
     *     foreignTable: string,
     *     foreignColumns: list<string>,
     * } $schema
     */
    public static function createInstance(string $table, string $tablePrefix, array $schema): self
    {
        $foreign = new self($table, $tablePrefix, $schema['name']);

        $foreign->columns = $schema['columns'];
        $foreign->foreignTable = $schema['foreignTable'];
        $foreign->foreignKeys = $schema['foreignColumns'];
        $foreign->deleteRule = self::normalizeRule($schema['deleteRule']);
        $foreign->updateRule = self::normalizeRule($schema['updateRule']);

        return $foreign;
    }

    private static function normalizeRule(string $rule): string
    {
        $rule = \strtoupper($rule);

        return $rule === 'RESTRICT' ? self::NO_ACTION : $rule;
    }
}
