<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle\Injection;

class CompileJsonDoesntContain extends OracleJsonExpression
{
    #[\Override]
    protected function compile(string $statement): string
    {
        return \sprintf('? NOT IN (SELECT "value" FROM %s)', $this->arrayValues($statement));
    }
}
