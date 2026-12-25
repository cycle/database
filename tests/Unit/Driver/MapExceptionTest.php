<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver;

use Cycle\Database\Driver\Driver;
use Cycle\Database\Driver\MySQL\MySQLDriver;
use Cycle\Database\Driver\Oracle\OracleDriver;
use Cycle\Database\Driver\Postgres\PostgresDriver;
use Cycle\Database\Driver\SQLite\SQLiteDriver;
use Cycle\Database\Driver\SQLServer\SQLServerDriver;
use Cycle\Database\Exception\StatementException;
use Testo\Assert;
use Testo\Common\Attribute\AssertMethod;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * Every exception below is a verbatim capture from the server it names: the messages carry the
 * user data the server echoes back, which is what makes classifying on them unsafe.
 */
#[Test]
final class MapExceptionTest
{
    public function postgresProvider(): iterable
    {
        yield 'check violation, uuid holding 0800' => [
            '23514',
            "SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation \"pd_destruction_log\" violates check constraint \"pd_destruction_log_reason_check\"\nDETAIL:  Failing row contains (f5a31835-fae5-43eb-8efa-cce00b90800a, whim).",
            StatementException\ConstrainException::class,
        ];
        yield 'unique violation, key holding "connection"' => [
            '23505',
            "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_email_key\"\nDETAIL:  Key (email)=(no.connection@example.com) already exists.",
            StatementException\ConstrainException::class,
        ];
        yield 'exclusion violation is class 23 but not a number' => [
            '23P01',
            "SQLSTATE[23P01]: Exclusion violation: 7 ERROR:  conflicting key value violates exclusion constraint \"t_r_excl\"\nDETAIL:  Key (r)=([5,15)) conflicts with existing key (r)=([1,10)).",
            StatementException\ConstrainException::class,
        ];
        yield 'not null violation' => [
            '23502',
            'SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column "value" of relation "test" violates not-null constraint',
            StatementException\ConstrainException::class,
        ];
        yield 'admin shutdown' => [
            '57P01',
            'SQLSTATE[57P01]: Admin shutdown: 7 FATAL:  terminating connection due to administrator command',
            StatementException\ConnectionException::class,
        ];
        yield 'too many connections' => [
            '53300',
            'SQLSTATE[53300]: Too many connections: 7 FATAL:  sorry, too many clients already',
            StatementException\ConnectionException::class,
        ];
        yield 'database dropped under the session' => [
            '57P04',
            'SQLSTATE[57P04]: Database dropped: 7 FATAL:  terminating connection because the database it was connected to was dropped',
            StatementException\ConnectionException::class,
        ];
        yield 'query canceled leaves the session usable' => [
            '57014',
            'SQLSTATE[57014]: Query canceled: 7 ERROR:  canceling statement due to statement timeout',
            StatementException::class,
        ];
        yield 'undefined table whose name contains "connections"' => [
            '42P01',
            'SQLSTATE[42P01]: Undefined table: 7 ERROR:  relation "no_such_connections_table" does not exist',
            StatementException::class,
        ];
        yield 'invalid uuid syntax, value holding 0800' => [
            '22P02',
            'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type uuid: "f5a31835-0800-nope"',
            StatementException::class,
        ];

        // Connection failures: libpq reports these before a statement exists, so the SQLSTATE lives
        // in errorInfo while getCode() holds libpq's own connection status.
        yield 'connection refused' => [
            '08006',
            'SQLSTATE[08006] [7] connection to server at "127.0.0.1", port 15499 failed: Connection refused',
            StatementException\ConnectionException::class,
            7,
        ];
        yield 'backend terminated under an open session' => [
            'HY000',
            "SQLSTATE[HY000]: General error: 7 FATAL:  terminating connection due to administrator command\nserver closed the connection unexpectedly",
            StatementException\ConnectionException::class,
        ];
        yield 'socket already gone' => [
            'HY000',
            'SQLSTATE[HY000]: General error: 7 no connection to the server',
            StatementException\ConnectionException::class,
        ];
        yield 'eof detected' => [
            'HY000',
            'SQLSTATE[HY000]: General error: 7 EOF detected',
            StatementException\ConnectionException::class,
        ];
    }

    public function sqlServerProvider(): iterable
    {
        yield 'primary key violation printing the duplicate uuid' => [
            '23000',
            "SQLSTATE[23000]: [Microsoft][ODBC Driver 18 for SQL Server][SQL Server]Violation of PRIMARY KEY constraint 'PK__t268__3213E83F'. Cannot insert duplicate key in object 'dbo.t268'. The duplicate key value is (f5a31835-fae5-43eb-8efa-cce00b90800a).",
            StatementException\ConstrainException::class,
        ];
        yield 'check violation naming a table called connections' => [
            '23000',
            "SQLSTATE[23000]: [Microsoft][ODBC Driver 18 for SQL Server][SQL Server]The INSERT statement conflicted with the CHECK constraint \"CK__connections__state\". The conflict occurred in database \"master\", table \"dbo.connections\", column 'state'.",
            StatementException\ConstrainException::class,
        ];
        yield 'invalid object name containing "connections"' => [
            '42S02',
            "SQLSTATE[42S02]: [Microsoft][ODBC Driver 18 for SQL Server][SQL Server]Invalid object name 'no_such_connections_table'.",
            StatementException::class,
        ];
        // Raised with MARS off while another result set is still open. A reconnect would drop that
        // result set and let the retry succeed, hiding the misuse.
        yield 'connection busy with another result set is client misuse, not a lost link' => [
            'HY000',
            'SQLSTATE[HY000]: [Microsoft][ODBC Driver 18 for SQL Server]Connection is busy with results for another command',
            StatementException::class,
            null,
            0,
        ];

        // The ODBC driver translates its own strings; the SQLSTATE is the only part that does not move.
        yield 'connection refused, localized' => [
            '08001',
            'SQLSTATE[08001]: [Microsoft][ODBC Driver 18 for SQL Server]Поставщик TCP: Подключение не установлено, т.к. конечный компьютер отверг запрос на подключение.',
            StatementException\ConnectionException::class,
        ];
        yield 'link dropped, localized' => [
            '08S01',
            'SQLSTATE[08S01]: [Microsoft][ODBC Driver 18 for SQL Server]Поставщик TCP: Удаленный хост принудительно разорвал существующее подключение.',
            StatementException\ConnectionException::class,
        ];
    }

    public function oracleProvider(): iterable
    {
        yield 'unique violation printing the duplicate key' => [
            'HY000',
            "SQLSTATE[HY000]: General error: 1 OCIStmtExecute: ORA-00001: unique constraint (SPIRAL.SYS_C0012769) violated on table SPIRAL.p columns (id)\nORA-03301: (ORA-00001 details) row with column values (id:1) already exists\nHelp: https://docs.oracle.com/error-help/db/ora-00001/\n (/tmp/pear/temp/pdo_oci/oci_driver.c:338)",
            StatementException\ConstrainException::class,
            null,
            1,
        ];
        yield 'not null violation on a column called connection' => [
            'HY000',
            "SQLSTATE[HY000]: General error: 1400 OCIStmtExecute: ORA-01400: cannot insert NULL into (\"SPIRAL\".\"p\".\"connection\")\nHelp: https://docs.oracle.com/error-help/db/ora-01400/\n (/tmp/pear/temp/pdo_oci/oci_driver.c:338)",
            StatementException\ConstrainException::class,
            null,
            1400,
        ];
        yield 'check violation' => [
            'HY000',
            "SQLSTATE[HY000]: General error: 2290 OCIStmtExecute: ORA-02290: check constraint (SPIRAL.SYS_C0012768) violated\nHelp: https://docs.oracle.com/error-help/db/ora-02290/\n (/tmp/pear/temp/pdo_oci/oci_driver.c:338)",
            StatementException\ConstrainException::class,
            null,
            2290,
        ];
        yield 'parent key not found' => [
            'HY000',
            "SQLSTATE[HY000]: General error: 2291 OCIStmtExecute: ORA-02291: integrity constraint (SPIRAL.SYS_C0012770) violated - parent key not found\nHelp: https://docs.oracle.com/error-help/db/ora-02291/\n (/tmp/pear/temp/pdo_oci/oci_driver.c:338)",
            StatementException\ConstrainException::class,
            null,
            2291,
        ];
        yield 'value too large is a data error, not a violation' => [
            'HY000',
            "SQLSTATE[HY000]: General error: 12899 OCIStmtExecute: ORA-12899: value too large for column \"SPIRAL\".\"p\".\"connection\" (actual: 14, maximum: 10)\nHelp: https://docs.oracle.com/error-help/db/ora-12899/\n (/tmp/pear/temp/pdo_oci/oci_driver.c:338)",
            StatementException::class,
            null,
            12899,
        ];
        yield 'missing table whose name contains "connections"' => [
            'HY000',
            "SQLSTATE[HY000]: General error: 942 OCIStmtExecute: ORA-00942: table or view \"SPIRAL\".\"no_such_connections\" does not exist\nHelp: https://docs.oracle.com/error-help/db/ora-00942/\n (/tmp/pear/temp/pdo_oci/oci_statement.c:165)",
            StatementException::class,
            null,
            942,
        ];
        yield 'too many open cursors is not a lost connection' => [
            'HY000',
            "SQLSTATE[HY000]: General error: 1000 OCIStmtExecute: ORA-01000: maximum open cursors for session exceeded\nHelp: https://docs.oracle.com/error-help/db/ora-01000/\n (/tmp/pear/temp/pdo_oci/oci_statement.c:165)",
            StatementException::class,
            null,
            1000,
        ];
        // A connection-time failure has no errorInfo: the ORA number is in the code and the message.
        yield 'no listener' => [
            'HY000',
            "SQLSTATE[HY000]: pdo_oci_handle_factory: ORA-12541: Cannot connect. No listener at host 127.0.0.1 port 11599.\nHelp: https://docs.oracle.com/error-help/db/ora-12541/\n (/tmp/pear/temp/pdo_oci/oci_driver.c:774)",
            StatementException\ConnectionException::class,
            12541,
        ];
        yield 'wrong password is not a connection to retry' => [
            'HY000',
            "SQLSTATE[HY000]: OCISessionBegin: ORA-01017: invalid credential or not authorized; logon denied\nHelp: https://docs.oracle.com/error-help/db/ora-01017/\n (/tmp/pear/temp/pdo_oci/oci_driver.c:833)",
            StatementException::class,
            1017,
        ];
        yield 'end of file on the communication channel' => [
            'HY000',
            "SQLSTATE[HY000]: General error: 3113 OCIStmtExecute: ORA-03113: end-of-file on communication channel\nHelp: https://docs.oracle.com/error-help/db/ora-03113/",
            StatementException\ConnectionException::class,
            null,
            3113,
        ];
    }

    public function mySQLProvider(): iterable
    {
        yield 'duplicate entry printing a uuid holding 0800' => [
            '23000',
            "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'f5a31835-fae5-43eb-8efa-cce00b90800a' for key 't268.PRIMARY'",
            StatementException\ConstrainException::class,
            null,
            1062,
        ];
        yield 'check constraint violated' => [
            'HY000',
            "SQLSTATE[HY000]: General error: 3819 Check constraint 'c_pos' is violated.",
            StatementException\ConstrainException::class,
            null,
            3819,
        ];
        yield 'required column left out of the statement' => [
            'HY000',
            "SQLSTATE[HY000]: General error: 1364 Field 'nn' doesn't have a default value",
            StatementException\ConstrainException::class,
            null,
            1364,
        ];
        yield 'duplicate check constraint name is a DDL error, not a violation' => [
            'HY000',
            "SQLSTATE[HY000]: General error: 3822 Duplicate check constraint name 'c_pos'.",
            StatementException::class,
            null,
            3822,
        ];
        // mysql puts its own errors under HY000 too, so the state alone cannot license the needles.
        yield 'DDL error naming a constraint called connections' => [
            'HY000',
            "SQLSTATE[HY000]: General error: 3822 Duplicate check constraint name 'connections'.",
            StatementException::class,
            null,
            3822,
        ];
        yield 'coercion failure naming a column called connection_id' => [
            'HY000',
            "SQLSTATE[HY000]: General error: 1366 Incorrect integer value: 'zz' for column 'connection_id' at row 1",
            StatementException::class,
            null,
            1366,
        ];
        yield 'unbuffered result still open is client misuse, not a lost socket' => [
            'HY000',
            'SQLSTATE[HY000]: General error: 2014 Cannot execute queries while other unbuffered queries are active.',
            StatementException::class,
            null,
            2014,
        ];
        yield 'unbound parameters are client misuse, not a lost socket' => [
            'HY000',
            'SQLSTATE[HY000]: General error: 2031 No data supplied for parameters in prepared statement',
            StatementException::class,
            null,
            2031,
        ];
        yield 'idle connection closed by the server' => [
            'HY000',
            'SQLSTATE[HY000]: General error: 4031 The client was disconnected by the server because of inactivity. See wait_timeout and interactive_timeout for configuring this behavior.',
            StatementException\ConnectionException::class,
            null,
            4031,
        ];
        yield 'incorrect integer value is a coercion failure, not a violation' => [
            'HY000',
            "SQLSTATE[HY000]: General error: 1366 Incorrect integer value: 'zz' for column 'id' at row 1",
            StatementException::class,
            null,
            1366,
        ];
        yield 'table not found, name contains "connections"' => [
            '42S02',
            "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'spiral.no_such_connections_table' doesn't exist",
            StatementException::class,
            null,
            1146,
        ];
        yield 'access denied' => [
            'HY000',
            "SQLSTATE[HY000] [1045] Access denied for user 'root'@'172.18.0.1' (using password: YES)",
            StatementException::class,
            1045,
            1045,
        ];
        yield 'packet over max_allowed_packet drops the connection' => [
            '08S01',
            "SQLSTATE[08S01]: Communication link failure: 1153 Got a packet bigger than 'max_allowed_packet' bytes",
            StatementException\ConnectionException::class,
            null,
            1153,
        ];
        yield 'server has gone away' => [
            'HY000',
            'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
            StatementException\ConnectionException::class,
            null,
            2006,
        ];
        yield 'connection refused, localized' => [
            'HY000',
            'SQLSTATE[HY000] [2002] Подключение не установлено, т.к. конечный компьютер отверг запрос на подключение',
            StatementException\ConnectionException::class,
            2002,
            2002,
        ];
    }

    public function sqLiteProvider(): iterable
    {
        yield 'unique constraint' => [
            '23000',
            'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: t268.id',
            StatementException\ConstrainException::class,
            null,
            19,
        ];
        yield 'no such table containing "connections"' => [
            'HY000',
            'SQLSTATE[HY000]: General error: 1 no such table: no_such_connections_table',
            StatementException::class,
            null,
            1,
        ];
    }

    /**
     * Synthetic exceptions on the edges of the mysql classification: the CR_* code range, the
     * server errno ranges, and states that only look like a SQLSTATE.
     */
    public function mySQLEdgeProvider(): iterable
    {
        yield 'code 2000 is below the CR_* range' => [
            'HY000',
            'SQLSTATE[HY000] [2000] Unknown MySQL error',
            StatementException::class,
            2000,
            2000,
        ];
        yield 'code 2100 is above the CR_* range' => [
            'HY000',
            'SQLSTATE[HY000] [2100] Unknown client error',
            StatementException::class,
            2100,
            2100,
        ];
        yield 'needles are matched case-insensitively' => [
            'HY000',
            'SQLSTATE[HY000]: General error: Broken Pipe',
            StatementException\ConnectionException::class,
        ];
        yield 'connection needle alone' => [
            'HY000',
            'SQLSTATE[HY000]: General error: lost connection',
            StatementException\ConnectionException::class,
        ];
        yield 'packets needle alone' => [
            'HY000',
            'SQLSTATE[HY000]: General error: got packets out of order',
            StatementException\ConnectionException::class,
        ];
        yield 'inactivity needle alone, without an errno' => [
            'HY000',
            'SQLSTATE[HY000]: General error: the client was disconnected by the server because of inactivity',
            StatementException\ConnectionException::class,
        ];
        yield 'errno below the server range' => [
            'HY000',
            'SQLSTATE[HY000]: General error: 500 lost connection',
            StatementException\ConnectionException::class,
            null,
            500,
        ];
        yield 'errno 1000 opens the server range' => [
            'HY000',
            'SQLSTATE[HY000]: General error: 1000 lost connection',
            StatementException::class,
            null,
            1000,
        ];
        yield 'errno 2000 opens the client range' => [
            'HY000',
            'SQLSTATE[HY000]: General error: 2000 lost connection',
            StatementException\ConnectionException::class,
            null,
            2000,
        ];
        yield 'errno inside the client range' => [
            'HY000',
            'SQLSTATE[HY000]: General error: 2500 lost connection',
            StatementException\ConnectionException::class,
            null,
            2500,
        ];
        yield 'errno 3000 reopens the server range' => [
            'HY000',
            'SQLSTATE[HY000]: General error: 3000 lost connection',
            StatementException::class,
            null,
            3000,
        ];
        yield 'state with a leading extra character is no SQLSTATE' => [
            'X08006',
            'General error: lost connection',
            StatementException\ConnectionException::class,
            0,
            0,
        ];
        yield 'state with a trailing extra character is no SQLSTATE' => [
            '08006X',
            'General error: query failed',
            StatementException::class,
            0,
            0,
        ];
    }

    #[DataProvider('postgresProvider')]
    public function testPostgres(
        string $sqlState,
        string $message,
        string $expected,
        int|string|null $code = null,
        ?int $driverCode = null,
    ): void {
        $this->assertMapsTo(PostgresDriver::class, $sqlState, $message, $expected, $code, $driverCode);
    }

    #[DataProvider('sqlServerProvider')]
    public function testSQLServer(
        string $sqlState,
        string $message,
        string $expected,
        int|string|null $code = null,
        ?int $driverCode = null,
    ): void {
        $this->assertMapsTo(SQLServerDriver::class, $sqlState, $message, $expected, $code, $driverCode);
    }

    /**
     * Synthetic exceptions on the edges of the Oracle classification: the number in errorInfo wins, and
     * the message is read only when errorInfo has no positive integer.
     */
    public function oracleEdgeProvider(): iterable
    {
        yield 'errorInfo number wins over the message' => [
            'HY000',
            'SQLSTATE[HY000]: General error: ORA-03113: end-of-file on communication channel',
            StatementException\ConstrainException::class,
            null,
            1,
        ];
        yield 'zero errorInfo number falls back to the message' => [
            'HY000',
            'SQLSTATE[HY000]: General error: ORA-00001: unique constraint (SPIRAL.SYS_C1) violated',
            StatementException\ConstrainException::class,
            null,
            0,
        ];
        yield 'neither a number nor an ORA code' => [
            'HY000',
            'SQLSTATE[HY000]: General error: ORA-1: short',
            StatementException::class,
        ];
    }

    public function testOracleReadsAStringNumberFromTheMessage(): void
    {
        $exception = new \PDOException('SQLSTATE[HY000]: General error: ORA-03113: end-of-file on communication channel');
        $exception->errorInfo = ['HY000', '1', $exception->getMessage()];

        Assert::same($this->map(OracleDriver::class, $exception)::class, StatementException\ConnectionException::class);
    }

    public function testOracleReadsAnyExceptionMessage(): void
    {
        $mapped = $this->map(OracleDriver::class, new \RuntimeException('ORA-03114: not connected to ORACLE'));

        Assert::same($mapped::class, StatementException\ConnectionException::class);
        Assert::same($this->map(OracleDriver::class, new \RuntimeException('no code'))::class, StatementException::class);
    }

    #[DataProvider('oracleEdgeProvider')]
    public function testOracleEdges(
        string $sqlState,
        string $message,
        string $expected,
        int|string|null $code = null,
        ?int $driverCode = null,
    ): void {
        $this->assertMapsTo(OracleDriver::class, $sqlState, $message, $expected, $code, $driverCode);
    }

    #[DataProvider('oracleProvider')]
    public function testOracle(
        string $sqlState,
        string $message,
        string $expected,
        int|string|null $code = null,
        ?int $driverCode = null,
    ): void {
        $this->assertMapsTo(OracleDriver::class, $sqlState, $message, $expected, $code, $driverCode);
    }

    #[DataProvider('mySQLProvider')]
    public function testMySQL(
        string $sqlState,
        string $message,
        string $expected,
        int|string|null $code = null,
        ?int $driverCode = null,
    ): void {
        $this->assertMapsTo(MySQLDriver::class, $sqlState, $message, $expected, $code, $driverCode);
    }

    #[DataProvider('sqLiteProvider')]
    public function testSQLite(
        string $sqlState,
        string $message,
        string $expected,
        int|string|null $code = null,
        ?int $driverCode = null,
    ): void {
        $this->assertMapsTo(SQLiteDriver::class, $sqlState, $message, $expected, $code, $driverCode);
    }

    #[DataProvider('mySQLEdgeProvider')]
    public function testMySQLEdges(
        string $sqlState,
        string $message,
        string $expected,
        int|string|null $code = null,
        ?int $driverCode = null,
    ): void {
        $this->assertMapsTo(MySQLDriver::class, $sqlState, $message, $expected, $code, $driverCode);
    }

    public function testSqlStateInErrorInfoWinsOverAMessageWithoutOne(): void
    {
        $exception = new \PDOException('ERROR:  duplicate key value violates unique constraint "users_email_key"');
        $exception->errorInfo = ['23505', 7, $exception->getMessage()];
        $this->setCode($exception, 7);

        Assert::same($this->map(PostgresDriver::class, $exception)::class, StatementException\ConstrainException::class);
    }

    public function testSqlStateIsReadOnlyFromTheMessagePrefix(): void
    {
        $exception = new \PDOException('ERROR:  wrapped failure SQLSTATE[23505] in the middle');

        Assert::same($this->map(PostgresDriver::class, $exception)::class, StatementException::class);
    }

    public function testSqlStateIsReadFromTheMessageWhenErrorInfoIsMissing(): void
    {
        $exception = new \PDOException('SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key');

        Assert::instanceOf($this->map(PostgresDriver::class, $exception), StatementException\ConstrainException::class);
    }

    public function testSqlStateReadFromTheMessageStillBlocksTheMySQLNeedles(): void
    {
        // No errorInfo, so there is no errno to gate on; the state in the prefix has to.
        $exception = new \PDOException(
            "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'spiral.no_such_connections_table' doesn't exist",
        );

        Assert::same($this->map(MySQLDriver::class, $exception)::class, StatementException::class);
    }

    public function testExceptionWithoutAnySqlStateFallsBackToTheMessage(): void
    {
        Assert::instanceOf($this->map(PostgresDriver::class, new \RuntimeException('Broken pipe')), StatementException\ConnectionException::class);

        Assert::false($this->map(PostgresDriver::class, new \RuntimeException('Something else entirely')) instanceof StatementException\ConnectionException);
    }

    /**
     * @param class-string<Driver> $driver
     * @param class-string<StatementException> $expected
     */
    #[AssertMethod]
    private function assertMapsTo(
        string $driver,
        string $sqlState,
        string $message,
        string $expected,
        int|string|null $code,
        ?int $driverCode,
    ): void {
        $exception = new \PDOException($message);
        $exception->errorInfo = [$sqlState, $driverCode, $message];
        $this->setCode($exception, $code ?? $sqlState);

        $mapped = $this->map($driver, $exception);

        Assert::instanceOf($mapped, $expected);
        // ConstrainException and ConnectionException both extend StatementException, so an
        // assertInstanceOf against the base class alone would pass for either of them.
        Assert::same($mapped::class, $expected);
    }

    /**
     * @param class-string<Driver> $driver
     */
    private function map(string $driver, \Throwable $exception): StatementException
    {
        $method = new \ReflectionMethod($driver, 'mapException');

        return $method->invoke(
            (new \ReflectionClass($driver))->newInstanceWithoutConstructor(),
            $exception,
            'SELECT 1',
        );
    }

    /**
     * PDO stores the SQLSTATE string in the untyped `code` property, which the int-typed
     * constructor parameter cannot receive.
     */
    private function setCode(\PDOException $exception, int|string $code): void
    {
        (new \ReflectionProperty(\Exception::class, 'code'))->setValue($exception, $code);
    }
}
