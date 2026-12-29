<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Firebird\Connection;

use Cycle\Database\Tests\Feature\Common\Connection\ConnectionExceptionTest as CommonClass;

final class ConnectionExceptionTest extends CommonClass
{
    /**
     * @see \Cycle\Database\Driver\Firebird\FirebirdDriver::mapException()
     */
    public function reconnectableExceptionsProvider(): iterable
    {
        return [
            [new \Exception('SQLSTATE[08006] [335544721] Unable to complete network request to host "127.0.0.1".')],
            [new \Exception('SQLSTATE[08006]: <<Unknown error>>: -902 Error reading data from the connection.')],
            [new \Exception('SQLSTATE[HY000]: General error: [335544741] connection lost to database')],
        ];
    }
}
