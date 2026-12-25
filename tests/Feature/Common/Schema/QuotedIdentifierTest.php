<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Common\Schema;

use Cycle\Database\Exception\HandlerException;
use Cycle\Testing\Database\DatabaseTestCase;
use Cycle\Testing\Database\Driver;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

class QuotedIdentifierTest extends DatabaseTestCase
{
    public static function quotedNameProvider(): iterable
    {
        yield 'double quote' => ['q"x'];
        yield 'backtick' => ['b`x'];
        yield 'opening bracket' => ['l[x'];
        yield 'closing bracket' => ['r]x'];
        yield 'brackets' => ['lr[x]'];
    }

    #[Test]
    #[DataProvider('quotedNameProvider')]
    public function testTableAndColumnNamedWithQuotes(string $name): void
    {
        if ($this->driver === Driver::Oracle && \str_contains($name, '"')) {
            // Oracle forbids a double quote in any identifier, quoted or not (ORA-25716).
            Expect::exception(HandlerException::class);
        }

        $schema = $this->schema('t_' . $name);
        $schema->primary('id');
        $schema->string($name);
        $schema->save();

        Assert::true($this->database->hasTable('t_' . $name));
        Assert::true($this->schema('t_' . $name)->hasColumn($name));

        $table = $this->database->table('t_' . $name);
        $table->insertOne([$name => 'first']);
        $table->insertOne([$name => 'second']);

        Assert::same(
            $table->select($name)->where($name, 'second')->fetchAll(),
            [[$name => 'second']],
        );
    }
}
