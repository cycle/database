<?php

declare(strict_types=1);

namespace Cycle\Database\Tests\Unit\Driver\Oracle\Query;

use Cycle\Database\Database;
use Cycle\Database\Tests\Unit\Stub\FakeOracleDriver;
use Cycle\Testing\Database\Assert\SqlAssert;
use Testo\Test;

#[Test]
final class OracleWhereJsonTest
{
    private const ARRAY = 'JSON_TABLE({data}, \'$."tags"[*]\' COLUMNS ({value} VARCHAR2(4000) PATH \'$\'))';

    private ?FakeOracleDriver $driver = null;

    public function comparesAValueAsText(): void
    {
        $select = $this->db()->select()->from('t')
            ->whereJson('data->a', true)
            ->orWhereJson('data->b', false)
            ->orWhereJson('data->c', 5)
            ->orWhereJson('data->d', 1.5)
            ->orWhereJson('data->e', 'x')
            ->orWhereJson('data->f', null);

        SqlAssert::sameWithParameters(
            $select,
            'SELECT * FROM {t} WHERE JSON_VALUE({data}, \'$."a"\') = ? OR JSON_VALUE({data}, \'$."b"\') = ? '
            . 'OR JSON_VALUE({data}, \'$."c"\') = ? OR JSON_VALUE({data}, \'$."d"\') = ? '
            . 'OR JSON_VALUE({data}, \'$."e"\') = ? OR JSON_VALUE({data}, \'$."f"\') IS NULL',
            ['true', 'false', '5', '1.5', 'x'],
            $this->driver(),
        );
    }

    public function looksIntoAnArray(): void
    {
        $select = $this->db()->select()->from('t')
            ->whereJsonContains('data->tags', 7)
            ->orWhereJsonContains('data->tags', true)
            ->whereJsonDoesntContain('data->tags', 'x')
            ->orWhereJsonDoesntContain('data->tags', 2.5);

        SqlAssert::sameWithParameters(
            $select,
            'SELECT * FROM {t} WHERE ? IN (SELECT {value} FROM ' . self::ARRAY . ') '
            . 'OR ? IN (SELECT {value} FROM ' . self::ARRAY . ') '
            . 'AND ? NOT IN (SELECT {value} FROM ' . self::ARRAY . ') '
            . 'OR ? NOT IN (SELECT {value} FROM ' . self::ARRAY . ')',
            ['7', 'true', 'x', '2.5'],
            $this->driver(),
        );
    }

    public function checksKeysAndLength(): void
    {
        $select = $this->db()->select()->from('t')
            ->whereJsonContainsKey('data->a')
            ->orWhereJsonContainsKey('data->b')
            ->whereJsonDoesntContainKey('data->c')
            ->orWhereJsonDoesntContainKey('data->d')
            ->whereJsonLength('data->tags', 2, '>')
            ->orWhereJsonLength('data->tags', 0);

        SqlAssert::sameWithParameters(
            $select,
            'SELECT * FROM {t} WHERE JSON_EXISTS({data}, \'$."a"\') OR JSON_EXISTS({data}, \'$."b"\') '
            . 'AND NOT JSON_EXISTS({data}, \'$."c"\') OR NOT JSON_EXISTS({data}, \'$."d"\') '
            . 'AND (SELECT COUNT(*) FROM ' . self::ARRAY . ') > ? OR (SELECT COUNT(*) FROM ' . self::ARRAY . ') = ?',
            [2, 0],
            $this->driver(),
        );
    }

    public function updateAndDeleteTakeJsonConditions(): void
    {
        SqlAssert::sameWithParameters(
            $this->db()->update('t', ['a' => 1])->whereJson('data->a', true),
            'UPDATE {t} SET {a} = ? WHERE JSON_VALUE({data}, \'$."a"\') = ?',
            [1, 'true'],
            $this->driver(),
        );
        SqlAssert::sameWithParameters(
            $this->db()->delete('t')->whereJsonContainsKey('data->a'),
            'DELETE FROM {t} WHERE JSON_EXISTS({data}, \'$."a"\')',
            [],
            $this->driver(),
        );
    }

    private function driver(): FakeOracleDriver
    {
        return $this->driver ??= FakeOracleDriver::make();
    }

    private function db(): Database
    {
        return new Database('default', '', $this->driver());
    }
}
