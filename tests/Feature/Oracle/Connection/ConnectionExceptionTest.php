<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Connection;

use Cycle\Database\Tests\Feature\Common\Connection\ConnectionExceptionTest as CommonClass;

final class ConnectionExceptionTest extends CommonClass
{
    /**
     * @see \Cycle\Database\Driver\Oracle\OracleDriver::mapException()
     */
    public function reconnectableExceptionsProvider(): iterable
    {
        return [
            [new \Exception('SQLSTATE[HY000]: General error: 3113 OCIStmtExecute: ORA-03113: end-of-file on communication channel')],
            [new \Exception('SQLSTATE[HY000]: General error: 3114 OCIStmtExecute: ORA-03114: not connected to ORACLE')],
            [new \Exception('SQLSTATE[HY000]: OCISessionBegin: ORA-12541: Cannot connect. No listener at host 127.0.0.1 port 1521.')],
        ];
    }
}
