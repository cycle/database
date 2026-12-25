<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Driver;

use Cycle\Database\Driver\Oracle\OracleDriver;
use Cycle\Database\Exception\StatementException\ConstrainException;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

#[Test]
final class DriverTest extends DatabaseTestCase
{
    public function reportsItsType(): void
    {
        Assert::instanceOf($this->database->getDriver(), OracleDriver::class);
        Assert::same($this->database->getDriver()->getType(), 'Oracle');
    }

    public function sessionUsesTheConfiguredTimezoneAndFormats(): void
    {
        $row = $this->database->query(
            'SELECT SESSIONTIMEZONE AS "tz", TO_CHAR(TIMESTAMP \'2024-01-02 03:04:05\') AS "ts", 0.5 AS "half" FROM DUAL',
        )->fetch();

        Assert::same($row['tz'], 'UTC');
        Assert::same($row['ts'], '2024-01-02 03:04:05.000000000');
        Assert::same((float) $row['half'], 0.5);
    }

    public function bindsDatesInTheSessionFormat(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'at' => 'datetime']);
        $at = new \DateTimeImmutable('2024-01-02 03:04:05', new \DateTimeZone('Europe/Moscow'));

        $this->database->table('table')->insertOne(['at' => $at]);

        Assert::same($this->database->select('at')->from('table')->fetchAll(), [['at' => '2024-01-02 00:04:05']]);
        Assert::same($this->database->select()->from('table')->where('at', $at)->count(), 1);
    }

    public function mapsAConstraintViolation(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'name' => 'string']);

        Expect::exception(ConstrainException::class);

        $this->database->table('table')->insertOne(['id' => 1, 'name' => 'a']);
        $this->database->table('table')->insertOne(['id' => 1, 'name' => 'b']);
    }

    /**
     * Every prepared statement holds a cursor; the cache stays under the default OPEN_CURSORS of 300.
     */
    public function distinctQueriesDoNotRunOutOfCursors(): void
    {
        $driver = $this->database->getDriver();
        for ($i = 0; $i < 400; ++$i) {
            Assert::same($driver->query("SELECT {$i} AS \"n\" FROM DUAL")->fetchColumn(), (string) $i);
        }
    }
}
