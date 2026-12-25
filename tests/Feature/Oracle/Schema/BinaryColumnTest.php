<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Schema;

use Cycle\Database\Exception\StatementException;
use Cycle\Database\Injection\Parameter;
use Cycle\Testing\Database\DatabaseTestCase;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;

/**
 * pdo_oci writes a LOB only through `RETURNING … INTO`; the driver binds binary values as hex text
 * that Oracle converts to BLOB.
 */
#[Test]
final class BinaryColumnTest extends DatabaseTestCase
{
    public function lobParameterKeepsBinaryBytes(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'data' => 'binary, nullable']);
        $bytes = "\x00\xFF\x80binary\x00" . \random_bytes(16000);

        $this->database->table('table')->insertOne(['data' => new Parameter($bytes, \PDO::PARAM_LOB)]);

        Assert::same($this->database->select('data')->from('table')->fetchAll()[0]['data'], $bytes);
    }

    public function lobParameterTakesAStream(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'data' => 'binary, nullable']);
        $stream = \fopen('php://memory', 'r+');
        \fwrite($stream, "\x01\x02\x03");
        \rewind($stream);

        $this->database->table('table')->insertOne(['data' => new Parameter($stream, \PDO::PARAM_LOB)]);

        Assert::same($this->database->select('data')->from('table')->fetchAll()[0]['data'], "\x01\x02\x03");
    }

    public function nullLobParameterInsertsNull(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'data' => 'binary, nullable']);

        $this->database->table('table')->insertOne(['data' => new Parameter(null, \PDO::PARAM_LOB)]);

        Assert::null($this->database->select('data')->from('table')->fetchAll()[0]['data']);
    }

    public function valueOverTheBindLimitIsRejected(): void
    {
        $this->makeTable('table', ['id' => 'primary', 'data' => 'binary, nullable']);

        Expect::exception(StatementException::class)->withMessageContaining('Oracle driver binds at most 16383 bytes of binary data, 16384 given.');

        $this->database->table('table')->insertOne(['data' => new Parameter(\str_repeat('x', 16384), \PDO::PARAM_LOB)]);
    }
}
