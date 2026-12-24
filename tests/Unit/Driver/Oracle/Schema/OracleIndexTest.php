<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Oracle\Schema;

use Cycle\Database\Driver\Oracle\Schema\OracleIndex;
use Testo\Assert;
use Testo\Test;

#[Test]
final class OracleIndexTest
{
    public function readsColumnsAndUniqueness(): void
    {
        $index = OracleIndex::createInstance('t', [
            self::row('ix', 'a', 'ASC', 'UNIQUE'),
            self::row('ix', 'b', 'ASC', 'UNIQUE'),
        ]);

        Assert::same($index->getName(), 'ix');
        Assert::true($index->isUnique());
        Assert::same($index->getColumns(), ['a', 'b']);
        Assert::same($index->getSort(), []);
    }

    public function readsADescendingKeyFromItsExpression(): void
    {
        $index = OracleIndex::createInstance('t', [
            self::row('ix', 'a', 'ASC', 'NONUNIQUE'),
            self::row('ix', 'SYS_NC00003$', 'DESC', 'NONUNIQUE', "\"we\"\"ird\" \n"),
            self::row('ix', 'SYS_NC00004$', 'DESC', 'NONUNIQUE', null),
        ]);

        Assert::false($index->isUnique());
        Assert::same($index->getColumns(), ['a', 'we"ird', 'SYS_NC00004$']);
        Assert::same($index->getSort(), ['we"ird' => 'DESC']);
    }

    private static function row(string $name, string $column, string $descend, string $uniqueness, ?string $expression = null): array
    {
        return [
            'INDEX_NAME' => $name,
            'COLUMN_NAME' => $column,
            'DESCEND' => $descend,
            'UNIQUENESS' => $uniqueness,
            'COLUMN_EXPRESSION' => $expression,
        ];
    }
}
