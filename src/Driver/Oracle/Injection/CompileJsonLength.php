<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle\Injection;

class CompileJsonLength extends OracleJsonExpression
{
    public function __construct(
        string $statement,
        int $length,
        protected string $operator,
    ) {
        parent::__construct($statement, $length);
    }

    #[\Override]
    protected function compile(string $statement): string
    {
        return \sprintf('(SELECT COUNT(*) FROM %s) %s ?', $this->arrayValues($statement), $this->operator);
    }
}
