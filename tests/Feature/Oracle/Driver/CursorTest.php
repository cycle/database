<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Oracle\Driver;

use Cycle\Database\Exception\StatementException;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Tests\Feature\Common\Driver\CursorTest as CommonClass;
use Cycle\Testing\Database\Attribute\OnlyDriver;
use Cycle\Testing\Database\Driver;
use Testo\Assert;
use Testo\Test;

#[OnlyDriver(Driver::Oracle)]
final class CursorTest extends CommonClass
{
    #[Test]
    public function testSameQueryRunsWhileCursorIsOpen(): void
    {
        $this->fillRows(3);

        $select = $this->database->select()->from('sample_table')->orderBy('id');

        [$streamed, $inner] = $this->database->transaction(function () use ($select): array {
            $streamed = [];
            $inner = [];
            foreach ($this->database->cursor($select) as $row) {
                $streamed[] = (int) $row['value'];
                $inner[] = \count($select->fetchAll());
            }

            return [$streamed, $inner];
        });

        Assert::same($streamed, [0, 10, 20]);
        Assert::same($inner, [3, 3, 3]);
    }

    #[Test]
    public function testCursorDoesNotSeeRowsInsertedWhileOpen(): void
    {
        // More rows than pdo_oci prefetches, and unsorted, so the later ones are read after the insert.
        $total = 300;
        $this->database->table('sample_table')->insertMultiple(
            ['name', 'value'],
            \array_map(static fn(int $i): array => [\md5((string) $i), $i * 10], \range(0, $total - 1)),
        );

        $streamed = $this->database->transaction(function (): int {
            $streamed = 0;
            foreach (
                $this->database->cursor(
                    $this->database->select()->from('sample_table'),
                ) as $_
            ) {
                $streamed++ === 0 and $this->database->table('sample_table')->insertOne(['name' => 'late', 'value' => 0]);
            }

            return $streamed;
        });

        Assert::same($streamed, $total);
        Assert::same($this->database->select()->from('sample_table')->count(), $total + 1);
    }

    #[Test]
    public function testCursorKeepsAnOpenResultOfTheSameQuery(): void
    {
        $this->fillRows(3);

        $select = $this->database->select('value')->from('sample_table')->orderBy('id');

        [$streamed, $open] = $this->database->transaction(function () use ($select): array {
            $result = $select->run();
            $open = [(int) $result->fetchColumn()];
            $streamed = [];
            foreach ($this->database->cursor($select) as $row) {
                $streamed[] = (int) $row['value'];
                $open[] = $result->fetchColumn();
            }

            return [$streamed, $open];
        });

        Assert::same($streamed, [0, 10, 20]);
        Assert::same($open, [0, '10', '20', false]);
    }

    #[Test]
    public function testCursorYieldsRowsBeforeAFetchError(): void
    {
        $this->database->table('sample_table')->insertMultiple(
            ['name', 'value'],
            \array_map(static fn(int $i): array => [\md5((string) $i), $i], \range(0, 299)),
        );
        $select = $this->database
            ->select(new Fragment('1 / (ROWNUM - 251) "ratio"'))
            ->from('sample_table');

        $streamed = $this->database->transaction(function () use ($select): int {
            $streamed = 0;
            try {
                foreach ($this->database->cursor($select) as $_) {
                    $streamed++;
                }
                Assert::fail('The division by zero is not thrown.');
            } catch (StatementException $e) {
                Assert::string($e->getMessage())->contains('ORA-01476');
            }

            return $streamed;
        });

        // Unsorted, so rows are computed as they are fetched: the error comes with the prefetch
        // batch that reaches row 251, after the earlier batches were yielded.
        Assert::int($streamed)->greaterThan(0)->lessThan(251);
    }
}
