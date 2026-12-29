<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Feature\Firebird\Driver;

use Cycle\Database\Exception\StatementException;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Tests\Feature\Common\Driver\CursorTest as CommonClass;
use Cycle\Testing\Database\Attribute\OnlyDriver;
use Cycle\Testing\Database\Driver;
use Testo\Assert;
use Testo\Test;

#[OnlyDriver(Driver::Firebird)]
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
        Assert::same($open, [0, 10, 20, false]);
    }

    #[Test]
    public function testCursorDoesNotSeeRowsInsertedWhileOpen(): void
    {
        // Unsorted, so the later rows are read from the table after the insert.
        $total = 300;
        $this->database->table('sample_table')->insertMultiple(
            ['name', 'value'],
            \array_map(static fn(int $i): array => [\md5((string) $i), $i * 10], \range(0, $total - 1)),
        );

        $streamed = $this->database->transaction(function (): int {
            $streamed = 0;
            foreach ($this->database->cursor($this->database->select()->from('sample_table')) as $_) {
                $streamed++ === 0 and $this->database->table('sample_table')->insertOne(['name' => 'late', 'value' => 0]);
            }

            return $streamed;
        });

        Assert::same($streamed, $total);
        Assert::same($this->database->select()->from('sample_table')->count(), $total + 1);
    }

    #[Test]
    public function testCursorYieldsRowsBeforeAFetchError(): void
    {
        $this->database->table('sample_table')->insertMultiple(
            ['name', 'value'],
            \array_map(static fn(int $i): array => [\md5((string) $i), $i], \range(0, 299)),
        );
        $select = $this->database
            ->select(new Fragment('1 / ("value" - 250) "ratio"'))
            ->from('sample_table')
            ->orderBy('id');

        $streamed = $this->database->transaction(function () use ($select): int {
            $streamed = 0;
            try {
                foreach ($this->database->cursor($select) as $_) {
                    $streamed++;
                }
                Assert::fail('The division by zero is not thrown.');
            } catch (StatementException $e) {
                Assert::string($e->getMessage())->contains('Division by zero');
            }

            return $streamed;
        });

        Assert::int($streamed)->greaterThan(0)->lessThan(251);
    }

    #[Test]
    public function testTableChangesAfterACursorLeftEarly(): void
    {
        $this->fillRows(5);

        $this->database->transaction(function (): void {
            foreach ($this->database->cursor($this->database->select()->from('sample_table')) as $_) {
                break;
            }
        });

        $schema = $this->database->table('sample_table')->getSchema();
        $schema->string('extra', 16)->nullable(true);
        $schema->save();

        Assert::true($this->database->table('sample_table')->getSchema()->hasColumn('extra'));
    }
}
