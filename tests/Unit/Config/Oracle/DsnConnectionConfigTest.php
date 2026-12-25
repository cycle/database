<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Config\Oracle;

use Cycle\Database\Config\Oracle\DsnConnectionConfig;
use Testo\Assert;
use Testo\Test;

#[Test]
final class DsnConnectionConfigTest
{
    public function testSetState(): void
    {
        $config = new DsnConnectionConfig(
            dsn: 'dbname=//localhost:1521/FREEPDB1;charset=AL32UTF8',
            user: 'user',
            password: 'password',
            options: ['option-1' => 'option-2'],
        );

        $exported = \var_export($config, true);

        /** @var DsnConnectionConfig $recoveredConfig */
        eval('$recoveredConfig = ' . $exported . ';');

        Assert::same($recoveredConfig->getDsn(), 'oci:dbname=//localhost:1521/FREEPDB1;charset=AL32UTF8');
        Assert::same($recoveredConfig->getSourceString(), '//localhost:1521/FREEPDB1');
        Assert::same($recoveredConfig->getUsername(), 'user');
        Assert::same($recoveredConfig->getPassword(), 'password');
        Assert::same($recoveredConfig->getOptions()['option-1'], 'option-2');
        Assert::true($recoveredConfig->getOptions()[\PDO::ATTR_STRINGIFY_FETCHES]);
    }
}
