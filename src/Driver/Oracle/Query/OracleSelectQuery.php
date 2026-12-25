<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle\Query;

use Cycle\Database\Driver\Oracle\Query\Traits\WhereJsonTrait;
use Cycle\Database\Query\SelectQuery;

class OracleSelectQuery extends SelectQuery
{
    use WhereJsonTrait;
}
