<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle\Schema;

use Cycle\Database\Schema\AbstractIndex;

class OracleIndex extends AbstractIndex
{
    /**
     * @param list<array{INDEX_NAME: string, COLUMN_NAME: string, DESCEND: string, UNIQUENESS: string, COLUMN_EXPRESSION: string|null}> $schema
     *        Rows of one index in column order.
     */
    public static function createInstance(string $table, array $schema): self
    {
        $index = new self($table, $schema[0]['INDEX_NAME']);
        $index->type = $schema[0]['UNIQUENESS'] === 'UNIQUE' ? self::UNIQUE : self::NORMAL;

        foreach ($schema as $row) {
            $column = $row['COLUMN_NAME'];

            // A descending key is stored as a function-based index over the expression `"column"`.
            if ($row['DESCEND'] === 'DESC' && $row['COLUMN_EXPRESSION'] !== null) {
                $column = \str_replace('""', '"', \trim($row['COLUMN_EXPRESSION'], " \"\n\r\t"));
                $index->sort[$column] = 'DESC';
            }

            $index->columns[] = $column;
        }

        return $index;
    }
}
