<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle\Injection;

use Cycle\Database\Injection\JsonExpression;

abstract class OracleJsonExpression extends JsonExpression
{
    /**
     * The SQL/JSON path literal of the statement, e.g. `'$."settings"."theme"'`, with a suffix such as
     * `[*]` appended to the path.
     */
    protected function pathLiteral(string $statement, string $suffix = ''): string
    {
        $path = $this->getPath($statement);

        // getPath() renders `, '<path>'`
        return $path === ''
            ? $this->quoteStringLiteral('$' . $suffix)
            : \substr($path, 2, -1) . $suffix . "'";
    }

    /**
     * Rows of the array at the path, one `"value"` column each, for a subquery.
     */
    protected function arrayValues(string $statement): string
    {
        return \sprintf(
            'JSON_TABLE(%s, %s COLUMNS ("value" VARCHAR2(4000) PATH \'$\'))',
            $this->getField($statement),
            $this->pathLiteral($statement, '[*]'),
        );
    }
}
