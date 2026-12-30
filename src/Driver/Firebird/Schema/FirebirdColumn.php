<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Firebird\Schema;

use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\FragmentInterface;
use Cycle\Database\Schema\AbstractColumn;
use Cycle\Database\Schema\Attribute\ColumnAttribute;

/**
 * Text and binary data are BLOBs of the `TEXT` and `BINARY` subtypes, and an enum is a `VARCHAR` with a
 * `CHECK (… IN (…))` constraint. A timestamp has a fixed precision of 1/10000 s, so it takes no size.
 */
class FirebirdColumn extends AbstractColumn
{
    public const DATETIME_NOW = 'CURRENT_TIMESTAMP';
    public const EXCLUDE_FROM_COMPARE = ['timezone', 'userType', 'attributes', 'enumConstraint'];

    /**
     * `RDB$FIELDS.RDB$FIELD_TYPE` codes of the types that need no subtype or scale to tell them apart.
     */
    private const TYPES = [
        10 => 'float',
        12 => 'date',
        13 => 'time',
        14 => 'char',
        23 => 'boolean',
        24 => 'decfloat',
        25 => 'decfloat',
        27 => 'double precision',
        28 => 'time with time zone',
        29 => 'timestamp with time zone',
        35 => 'timestamp',
        37 => 'varchar',
    ];

    /**
     * Integer type codes; with a subtype or a scale they hold a `NUMERIC` or `DECIMAL`.
     */
    private const INTEGER_TYPES = [7 => 'smallint', 8 => 'integer', 16 => 'bigint', 26 => 'int128'];

    /**
     * The types `ALTER COLUMN … TYPE` turns into a real type: `INTEGER` and `BIGINT` do not fit a `FLOAT`,
     * nor `BIGINT` a `DOUBLE PRECISION`.
     */
    private const REAL_SOURCES = [
        'float' => ['smallint'],
        'double precision' => ['smallint', 'integer', 'float'],
    ];

    private const DEFAULT_PRECISION = 18;
    private const BLOB = 261;
    private const TEXT = 'blob sub_type text';
    private const BINARY = 'blob sub_type binary';

    protected array $mapping = [
        //Primary sequences
        'primary'      => ['type' => 'integer', 'identity' => true, 'nullable' => false],
        'smallPrimary' => ['type' => 'smallint', 'identity' => true, 'nullable' => false],
        'bigPrimary'   => ['type' => 'bigint', 'identity' => true, 'nullable' => false],

        //Enum type (mapped via method)
        'enum'         => 'enum',

        //Logical types
        'boolean'      => 'boolean',

        //Integer types (size can always be changed with size method), longInteger has method alias
        //bigInteger
        'integer'      => 'integer',
        'tinyInteger'  => 'smallint',
        'smallInteger' => 'smallint',
        'bigInteger'   => 'bigint',

        //String with specified length (mapped via method)
        'string'       => ['type' => 'varchar', 'size' => 255],

        //Generic types
        'text'         => self::TEXT,
        'tinyText'     => self::TEXT,
        'mediumText'   => self::TEXT,
        'longText'     => self::TEXT,

        //Real types
        'double'       => 'double precision',
        'float'        => 'float',

        //Decimal type (mapped via method)
        'decimal'      => 'decimal',

        //Date and Time types
        'datetime'     => 'timestamp',
        'date'         => 'date',
        'time'         => 'time',
        'timestamp'    => 'timestamp',

        //Binary types
        'binary'       => self::BINARY,
        'tinyBinary'   => self::BINARY,
        'longBinary'   => self::BINARY,

        //Additional types
        'json'         => self::TEXT,
        'snowflake'    => 'bigint',
        'ulid'         => ['type' => 'varchar', 'size' => 26],
        'uuid'         => ['type' => 'varchar', 'size' => 36],
    ];
    protected array $reverseMapping = [
        'primary'      => [['type' => 'integer', 'identity' => true]],
        'smallPrimary' => [['type' => 'smallint', 'identity' => true]],
        'bigPrimary'   => [['type' => 'bigint', 'identity' => true]],
        'enum'         => ['enum'],
        'boolean'      => ['boolean'],
        'smallInteger' => ['smallint'],
        'integer'      => ['integer'],
        'bigInteger'   => ['bigint', 'int128'],
        'decimal'      => ['decimal', 'numeric', 'decfloat'],
        'string'       => ['varchar', 'char'],
        'text'         => [self::TEXT],
        'double'       => ['double precision'],
        'float'        => ['float'],
        'datetime'     => ['timestamp', 'timestamp with time zone'],
        'date'         => ['date'],
        'time'         => ['time', 'time with time zone'],
        'binary'       => [self::BINARY],
    ];

    #[ColumnAttribute(['varchar', 'char'])]
    protected int $size = 0;

    #[ColumnAttribute(['decimal', 'numeric'])]
    protected int $precision = 0;

    #[ColumnAttribute(['decimal', 'numeric'])]
    protected int $scale = 0;

    #[ColumnAttribute]
    protected string $comment = '';

    /**
     * Generated by an identity: `GENERATED BY DEFAULT AS IDENTITY`.
     */
    protected bool $identity = false;

    protected string $enumConstraint = '';

    /**
     * @param array{
     *     name: string,
     *     type: int|numeric-string,
     *     subType: int|numeric-string|null,
     *     length: int|numeric-string|null,
     *     precision: int|numeric-string|null,
     *     scale: int|numeric-string|null,
     *     notNull: int|numeric-string|null,
     *     default: string|null,
     *     identity: int|numeric-string|null,
     *     comment: string|null,
     * } $schema A row of `RDB$RELATION_FIELDS` joined with its `RDB$FIELDS` domain.
     * @param list<array{name: string, source: string}> $checks CHECK constraints of the table.
     */
    public static function createInstance(
        string $table,
        array $schema,
        DriverInterface $driver,
        array $checks = [],
    ): self {
        $column = new self($table, $schema['name'], $driver->getTimezone());

        $code = (int) $schema['type'];
        $subType = (int) $schema['subType'];
        $scale = -$schema['scale'];

        $column->type = match (true) {
            $code === self::BLOB => $subType === 1 ? self::TEXT : self::BINARY,
            isset(self::INTEGER_TYPES[$code]) && ($subType !== 0 || $scale !== 0) => $subType === 1 ? 'numeric' : 'decimal',
            isset(self::INTEGER_TYPES[$code]) => self::INTEGER_TYPES[$code],
            default => self::TYPES[$code] ?? 'unknown',
        };

        $column->nullable = (int) $schema['notNull'] === 0;
        $column->identity = $schema['identity'] !== null;
        $column->comment = (string) $schema['comment'];

        if ($column->type === 'decimal' || $column->type === 'numeric') {
            $column->precision = (int) $schema['precision'];
            $column->scale = $scale;
        } elseif ($column->type === 'varchar' || $column->type === 'char') {
            $column->size = (int) $schema['length'];
        }

        if (!$column->identity) {
            $column->defaultValue = $column->normalizeDefault($schema['default']);
        }

        foreach ($checks as $check) {
            $values = self::parseEnum($driver->identifier($column->getName()), $check['source']);
            if ($values !== null) {
                $column->enumConstraint = $check['name'];
                $column->enumValues = $values;
                break;
            }
        }

        return $column;
    }

    #[\Override]
    public function getComment(): string
    {
        return $this->comment;
    }

    /**
     * The statement setting the comment; an empty comment removes it.
     *
     * @return non-empty-string
     */
    public function commentStatement(DriverInterface $driver): string
    {
        return \sprintf(
            'COMMENT ON COLUMN %s.%s IS %s',
            $driver->identifier($this->table),
            $driver->identifier($this->getName()),
            $this->comment === '' ? 'NULL' : $driver->quote($this->comment),
        );
    }

    #[\Override]
    public function getConstraints(): array
    {
        return $this->enumConstraint === '' ? [] : [$this->enumConstraint];
    }

    #[\Override]
    public function getAbstractType(): string
    {
        return $this->enumValues !== [] ? 'enum' : parent::getAbstractType();
    }

    #[\Override]
    public function enum(mixed $values): AbstractColumn
    {
        $this->enumValues = \array_map('strval', \is_array($values) ? $values : \func_get_args());
        \sort($this->enumValues);

        $this->type = 'varchar';
        $this->size = 0;
        foreach ($this->enumValues as $value) {
            $this->size = \max($this->size, \mb_strlen($value));
        }

        return $this;
    }

    /**
     * The precision is accepted and dropped: a Firebird timestamp has one precision only.
     */
    #[\Override]
    public function datetime(int $size = 0, mixed ...$attributes): self
    {
        parent::datetime($size, ...$attributes);
        $this->size = 0;

        return $this;
    }

    #[\Override]
    public function sqlStatement(DriverInterface $driver, bool $withEnum = true): string
    {
        $statement = [$driver->identifier($this->getName()), $this->typeStatement()];

        if ($this->identity) {
            $statement[] = 'GENERATED BY DEFAULT AS IDENTITY';
        } elseif ($this->hasDefaultValue()) {
            $statement[] = "DEFAULT {$this->quoteDefault($driver)}";
        }

        $this->nullable or $statement[] = 'NOT NULL';

        if ($withEnum && $this->getAbstractType() === 'enum') {
            $statement[] = $this->enumStatement($driver);
        }

        return \implode(' ', $statement);
    }

    /**
     * Clauses for `ALTER TABLE … ALTER COLUMN …` and the enum constraint to add afterwards.
     *
     * @return array{alter: list<non-empty-string>, add: list<non-empty-string>}
     */
    public function alterOperations(DriverInterface $driver, self $initial): array
    {
        $name = $driver->identifier($this->getName());
        $alter = [];

        if ($this->hasTypeChange($initial)) {
            $alter[] = "ALTER COLUMN {$name} TYPE {$this->typeStatement()}";
        }

        if (!$this->compareDefault($initial)) {
            $alter[] = $this->hasDefaultValue()
                ? "ALTER COLUMN {$name} SET DEFAULT {$this->quoteDefault($driver)}"
                : "ALTER COLUMN {$name} DROP DEFAULT";
        }

        if ($this->nullable !== $initial->nullable) {
            $alter[] = $this->nullable ? "ALTER COLUMN {$name} DROP NOT NULL" : "ALTER COLUMN {$name} SET NOT NULL";
        }

        $add = [];
        if ($this->getAbstractType() === 'enum') {
            $add[] = $this->enumStatement($driver);
        }

        return ['alter' => $alter, 'add' => $add];
    }

    /**
     * Whether the type itself changes: its name, size, precision or scale.
     */
    public function hasTypeChange(self $initial): bool
    {
        return [$this->type, $this->size, $this->precision, $this->scale]
            !== [$initial->type, $initial->size, $initial->precision, $initial->scale];
    }

    /**
     * Whether the column becomes generated by an identity, or stops being one.
     */
    public function hasIdentityChange(self $initial): bool
    {
        return $this->identity !== $initial->identity;
    }

    /**
     * Whether the column is a BLOB, which takes no index.
     */
    public function isBlob(): bool
    {
        return $this->type === self::TEXT || $this->type === self::BINARY;
    }

    /**
     * Whether the type change needs a new column. `ALTER COLUMN … TYPE` converts only where the stored value
     * does not shrink: a wider integer or string, a real type that holds every value of the old one, and a
     * decimal whose storage and integer digits do not shrink and whose scale does not grow (a smaller scale
     * rounds, as a copy would).
     *
     * Firebird checks a decimal against its storage, not its declared precision, and the altered type is
     * applied to the stored rows when they are read: a larger scale would make a row that holds more digits
     * than declared unreadable.
     */
    public function requiresRebuild(self $initial): bool
    {
        $integers = \array_flip(['smallint', 'integer', 'bigint']);
        $decimals = ['decimal', 'numeric'];

        return match (true) {
            isset($integers[$this->type], $integers[$initial->type])
                => $integers[$this->type] < $integers[$initial->type],
            \in_array($this->type, $decimals, true) && \in_array($initial->type, $decimals, true)
                => !$this->holdsDecimal($initial),
            $this->type === $initial->type => $this->size < $initial->size,
            default => !\in_array($initial->type, self::REAL_SOURCES[$this->type] ?? [], true),
        };
    }

    #[\Override]
    protected static function isJson(AbstractColumn $column): ?bool
    {
        // A JSON column is a plain text BLOB: it cannot be told apart from a text one.
        return $column->getAbstractType() === 'text' ? null : false;
    }

    #[\Override]
    protected function quoteDefault(DriverInterface $driver): string
    {
        $default = $this->getDefaultValue();

        if ($default instanceof \DateTimeInterface) {
            return $driver->quote(
                \DateTimeImmutable::createFromInterface($default)
                    ->setTimezone($driver->getTimezone())
                    ->format('Y-m-d H:i:s'),
            );
        }

        return parent::quoteDefault($driver);
    }

    /**
     * The type code of the integer a decimal is stored in; a precision of 4 or less is a `SMALLINT` for a
     * `NUMERIC` but an `INTEGER` for a `DECIMAL`.
     */
    private static function decimalStorage(string $type, int $precision): int
    {
        $storage = match (true) {
            $precision > 18 => 'int128',
            $precision > 9 => 'bigint',
            $precision > 4 || $type === 'decimal' => 'integer',
            default => 'smallint',
        };

        // The type codes grow with the width.
        return \array_flip(self::INTEGER_TYPES)[$storage];
    }

    /**
     * @return list<string>|null Values of a `CHECK ("column" IN ('a', 'b'))` condition, or `null` for another one.
     */
    private static function parseEnum(string $column, string $source): ?array
    {
        $pattern = '/^\s*CHECK\s*\(\s*' . \preg_quote($column, '/') . "\\s+IN\\s*\\((.*)\\)\\s*\\)\\s*$/is";
        if (\preg_match($pattern, $source, $matches) !== 1) {
            return null;
        }

        if (\preg_match_all("/'((?:[^']|'')*)'/", $matches[1], $values) === 0) {
            return null;
        }

        $values = \array_map(static fn(string $value): string => \str_replace("''", "'", $value), $values[1]);
        \sort($values);

        return $values;
    }

    private function holdsDecimal(self $initial): bool
    {
        $precision = $this->precision ?: self::DEFAULT_PRECISION;
        $initialPrecision = $initial->precision ?: self::DEFAULT_PRECISION;

        return self::decimalStorage($this->type, $precision) >= self::decimalStorage($initial->type, $initialPrecision)
            && $precision - $this->scale >= $initialPrecision - $initial->scale
            && $this->scale <= $initial->scale;
    }

    private function typeStatement(): string
    {
        return match (true) {
            $this->type === 'decimal' || $this->type === 'numeric'
                => \sprintf('%s(%d, %d)', \strtoupper($this->type), $this->precision ?: self::DEFAULT_PRECISION, $this->scale),
            $this->type === 'varchar' || $this->type === 'char' => \sprintf('%s(%d)', \strtoupper($this->type), $this->size ?: 255),
            default => \strtoupper($this->type),
        };
    }

    private function compareDefault(self $initial): bool
    {
        $current = $this->getDefaultValue();
        $previous = $initial->getDefaultValue();

        $current instanceof FragmentInterface and $current = $current->__toString();
        $previous instanceof FragmentInterface and $previous = $previous->__toString();
        $current instanceof \DateTimeInterface and $current = $current->format('Y-m-d H:i:s');
        $previous instanceof \DateTimeInterface and $previous = $previous->format('Y-m-d H:i:s');

        // Loose, as AbstractColumn::compare() does: the declared default may be an int, the read one a string.
        return $current == $previous;
    }

    private function enumConstraint(): string
    {
        if ($this->enumConstraint === '') {
            $this->enumConstraint = \substr(\sprintf('%s_%s_enum_%s', $this->table, $this->getName(), \uniqid()), -63);
        }

        return $this->enumConstraint;
    }

    private function enumStatement(DriverInterface $driver): string
    {
        $values = \implode(', ', \array_map(static fn(string $value): string => $driver->quote($value), $this->enumValues));

        return \sprintf(
            'CONSTRAINT %s CHECK (%s IN (%s))',
            $driver->identifier($this->enumConstraint()),
            $driver->identifier($this->getName()),
            $values,
        );
    }

    /**
     * Turn `RDB$DEFAULT_SOURCE`, the default clause as written, into a value.
     */
    private function normalizeDefault(?string $default): mixed
    {
        $default = \trim((string) \preg_replace('/^\s*DEFAULT\s+/i', '', (string) $default));

        $upper = \strtoupper($default);

        if ($default === '' || $upper === 'NULL') {
            return null;
        }

        // `'NOW'` is the literal Firebird turns into the current time when a row takes the default, but only in a
        // date or time column: in a string one it is the text.
        if (
            \in_array($upper, [self::DATETIME_NOW, 'LOCALTIMESTAMP'], true)
            || ($upper === "'NOW'" && \in_array($this->getAbstractType(), ['datetime', 'date', 'time'], true))
        ) {
            return self::DATETIME_NOW;
        }

        if (\preg_match("/^'((?:[^']|'')*)'$/", $default, $matches) === 1) {
            return \str_replace("''", "'", $matches[1]);
        }

        if (\is_numeric($default)) {
            return $default;
        }

        if ($upper === 'TRUE' || $upper === 'FALSE') {
            return $upper === 'TRUE';
        }

        return new Fragment($default);
    }
}
