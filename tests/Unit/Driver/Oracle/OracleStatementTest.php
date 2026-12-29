<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Oracle;

use Cycle\Database\Driver\Oracle\OracleStatement;
use Cycle\Testing\Database\Mock\FakePDO;
use Testo\Assert;
use Testo\Test;

#[Test]
final class OracleStatementTest
{
    public function trimsTheBareDotOfATimestamp(): void
    {
        $statement = $this->statement([
            ['a' => 'clob text', 'b' => '2024-01-02 03:04:05.', 'c' => '2024-01-02 03:04:05.123', 'd' => 'abc.', 'e' => null, 'f' => 7],
            ['a' => '', 'b' => '12345678901234567890', 'c' => '024-01-02 03:04:05.', 'd' => '2024-01-02 03-04:05.', 'e' => '2024/01/02 03:04:05.', 'f' => 1.5],
        ]);

        Assert::same($statement->fetch(\PDO::FETCH_ASSOC), [
            'a' => 'clob text', 'b' => '2024-01-02 03:04:05', 'c' => '2024-01-02 03:04:05.123', 'd' => 'abc.', 'e' => null, 'f' => 7,
        ]);
        Assert::same($statement->fetch(\PDO::FETCH_ASSOC), [
            'a' => '', 'b' => '12345678901234567890', 'c' => '024-01-02 03:04:05.', 'd' => '2024-01-02 03-04:05.', 'e' => '2024/01/02 03:04:05.', 'f' => 1.5,
        ]);
        Assert::false($statement->fetch());
    }

    public function readsAStreamWhenFetchesAreNotStringified(): void
    {
        $statement = $this->statement([['a' => self::stream('2024-01-02 03:04:05.'), 'b' => self::stream('')], ['a' => self::stream('lob')]]);

        Assert::same($statement->fetch(\PDO::FETCH_ASSOC), ['a' => '2024-01-02 03:04:05.', 'b' => '']);
        Assert::same($statement->fetch(\PDO::FETCH_COLUMN), 'lob');
    }

    public function keepsA20ByteValueThatOnlyHasTheSeparators(): void
    {
        $statement = $this->statement([['a' => 'abcd-efghijkl:mnopq.', 'b' => "2024-01-02 03:04:0\x00.", 'c' => '2024-01-02T03:04:05.']]);

        Assert::same($statement->fetch(\PDO::FETCH_ASSOC), ['a' => 'abcd-efghijkl:mnopq.', 'b' => "2024-01-02 03:04:0\x00.", 'c' => '2024-01-02T03:04:05.']);
    }

    public function fetchAllAndColumnAndIterationNormalizeToo(): void
    {
        Assert::same($this->statement([['a' => 'x'], ['a' => '2024-01-02 03:04:05.']])->fetchAll(\PDO::FETCH_ASSOC), [
            ['a' => 'x'],
            ['a' => '2024-01-02 03:04:05'],
        ]);
        Assert::same($this->statement([['a' => '2024-01-02 03:04:05.']])->fetchColumn(), '2024-01-02 03:04:05');
        Assert::same(\iterator_to_array($this->statement([['a' => 'z'], ['a' => '2024-01-02 03:04:05.']])), [['a' => 'z'], ['a' => '2024-01-02 03:04:05']]);
        Assert::same($this->statement([['a' => 1]])->fetch(\PDO::FETCH_COLUMN), 1);
        Assert::same($this->statement([['a' => '2024-01-02 03:04:05.']])->fetch(\PDO::FETCH_COLUMN), '2024-01-02 03:04:05');
    }

    public function bindsStringsAndOutputs(): void
    {
        $statement = $this->statement([]);

        Assert::true($statement->bindString(1, 'abc'));
        Assert::true($statement->bindString(2, ''));
        Assert::true($statement->bindOutput(3));
        Assert::same($statement->boundValue(1), 'abc');
        Assert::same($statement->boundValue(2), '');
        Assert::same($statement->boundValue(3), '');
        Assert::null($statement->boundValue(4));
    }

    public function copiesAnOutputString(): void
    {
        $statement = $this->statement([]);
        $statement->bindOutput(1);
        // The pdo_oci of PHP 8.2 and 8.3 leaves the filled string typed as interned, like a literal.
        (fn() => $this->bound[1] = 'abc')->call($statement);

        Assert::same($statement->boundValue(1), 'abc');
        Assert::false(self::isInterned($statement->boundValue(1)));
    }

    public function bindsAStringWithItsLengthOfAtLeastOne(): void
    {
        $inner = \Mockery::mock(\Cycle\Database\Driver\PDOStatementInterface::class);
        $inner->shouldReceive('bindParam')->with(1, '', \PDO::PARAM_STR, 1)->once()->andReturn(true);
        $inner->shouldReceive('bindParam')->with(2, 'жж', \PDO::PARAM_STR, 4)->once()->andReturn(true);
        $inner->shouldReceive('bindParam')->with(3, '', \PDO::PARAM_STR | \PDO::PARAM_INPUT_OUTPUT, 4000)->once()->andReturn(true);
        $statement = new OracleStatement($inner);

        Assert::true($statement->bindString(1, ''));
        Assert::true($statement->bindString(2, 'жж'));
        Assert::true($statement->bindOutput(3));
    }

    public function passesTheFetchModeOn(): void
    {
        $inner = \Mockery::mock(\Cycle\Database\Driver\PDOStatementInterface::class);
        $inner->shouldReceive('setFetchMode')->with(\PDO::FETCH_ASSOC)->once()->andReturn(true);
        $inner->shouldReceive('setFetchMode')->with(\PDO::FETCH_CLASS, \stdClass::class, 'arg')->once()->andReturn(true);
        $statement = new OracleStatement($inner);

        Assert::true($statement->setFetchMode(\PDO::FETCH_ASSOC));
        Assert::true($statement->setFetchMode(\PDO::FETCH_CLASS, \stdClass::class, 'arg'));
    }

    public function closingTheCursorKeepsTheStatementUsable(): void
    {
        $statement = $this->statement([['a' => 1], ['a' => 2]]);

        Assert::true($statement->closeCursor());
        Assert::same($statement->fetch(\PDO::FETCH_ASSOC), ['a' => 1]);
    }

    public function delegatesTheRest(): void
    {
        $statement = $this->statement([['a' => 1, 'b' => 2]]);
        $var = null;

        Assert::same($statement->queryString, 'SELECT 1');
        Assert::true($statement->bindValue(1, 'x'));
        Assert::true($statement->bindParam(2, $var));
        Assert::true($statement->bindColumn(1, $var));
        Assert::same($statement->columnCount(), 2);
        Assert::same($statement->rowCount(), 1);
        Assert::false($statement->getColumnMeta(0));
        Assert::true($statement->setFetchMode(\PDO::FETCH_ASSOC));
        Assert::true($statement->setFetchMode(\PDO::FETCH_CLASS, \stdClass::class));
        Assert::true($statement->setAttribute(1, 2));
        Assert::null($statement->getAttribute(1));
        Assert::null($statement->errorCode());
        Assert::same($statement->errorInfo(), ['00000', null, null]);
        Assert::false($statement->nextRowset());
        Assert::null($statement->debugDumpParams());
        Assert::same((array) $statement->fetchObject(), ['a' => 1, 'b' => 2]);
    }

    public function statementWithoutAQueryStringHasAnEmptyOne(): void
    {
        $inner = \Mockery::mock(\Cycle\Database\Driver\PDOStatementInterface::class);

        Assert::same((new OracleStatement($inner))->queryString, '');
    }

    /**
     * @return resource
     */
    private static function stream(string $content)
    {
        $stream = \fopen('php://memory', 'r+');
        \fwrite($stream, $content);
        \rewind($stream);

        return $stream;
    }

    private static function isInterned(string $value): bool
    {
        \ob_start();
        \debug_zval_dump($value);

        return \str_contains((string) \ob_get_clean(), ' interned');
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function statement(array $rows): OracleStatement
    {
        $pdo = (new FakePDO())->willReturn($rows);
        $inner = $pdo->prepare('SELECT 1');
        $inner->execute();

        return new OracleStatement($inner);
    }
}
