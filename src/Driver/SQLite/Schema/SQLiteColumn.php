<?php

/**
 * This file is part of Cycle ORM package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\SQLite\Schema;

use Cycle\Database\Driver\DriverInterface;
use Cycle\Database\Schema\AbstractColumn;
use Cycle\Database\Schema\Attribute\ColumnAttribute;

class SQLiteColumn extends AbstractColumn
{
    /**
     * Default timestamp expression (driver specific).
     */
    public const DATETIME_NOW = 'CURRENT_TIMESTAMP';

    /**
     * Private state related values.
     */
    public const EXCLUDE_FROM_COMPARE = [
        'userType',
        'timezone',
        'size',
        'attributes',
    ];

    protected array $mapping = [
        //Primary sequences
        'primary'     => [
            'type'       => 'integer',
            'primaryKey' => true,
            'nullable'   => false,
        ],
        'bigPrimary'  => [
            'type'       => 'integer',
            'primaryKey' => true,
            'nullable'   => false,
        ],

        //Enum type (mapped via method)
        'enum'        => 'enum',

        //Logical types
        'boolean'     => ['type' => 'tinyint', 'size' => 1],

        //Integer types (size can always be changed with size method), longInteger has method alias
        //bigInteger
        'integer'     => 'integer',
        'tinyInteger' => 'tinyint',
        'smallInteger' => 'smallint',
        'bigInteger'  => 'bigint',

        //String with specified length (mapped via method)
        'string'      => ['type' => 'text', 'size' => 255],

        //Generic types
        'text'        => 'text',
        'tinyText'    => 'text',
        'mediumText'  => 'text',
        'longText'    => 'text',

        //Real types
        'double'      => 'double',
        'float'       => 'real',

        //Decimal type (mapped via method)
        'decimal'     => 'numeric',

        //Date and Time types
        'datetime'    => 'datetime',
        'date'        => 'date',
        'time'        => 'time',
        'timestamp'   => 'timestamp',

        //Binary types
        'binary'      => 'blob',
        'tinyBinary'  => 'blob',
        'longBinary'  => 'blob',

        //Additional types
        'json'        => 'text',
        'snowflake'   => 'bigint',
        'ulid'        => ['type' => 'varchar', 'size' => 26],
        'uuid'        => ['type' => 'varchar', 'size' => 36],
    ];
    protected array $reverseMapping = [
        'primary'     => [['type' => 'integer', 'primaryKey' => true]],
        'enum'        => ['enum'],
        'boolean'     => ['boolean', ['type' => 'tinyint', 'size' => 1]],
        'integer'     => ['int', 'integer', 'mediumint'],
        'tinyInteger' => ['tinyint'],
        'smallInteger' => ['smallint'],
        'bigInteger'  => ['bigint'],
        'text'        => ['text', 'string'],
        'double'      => ['double'],
        'float'       => ['real'],
        'decimal'     => ['numeric'],
        'datetime'    => ['datetime'],
        'date'        => ['date'],
        'time'        => ['time'],
        'timestamp'   => ['timestamp'],
        'binary'      => ['blob'],
        'string'      => ['varchar'],
    ];

    /**
     * Indication that column is primary key.
     */
    protected bool $primaryKey = false;

    #[ColumnAttribute(['numeric'])]
    protected int $precision = 0;

    #[ColumnAttribute(['numeric'])]
    protected int $scale = 0;

    /**
     * @psalm-param non-empty-string $table
     */
    public static function createInstance(
        string $table,
        array $schema,
        ?\DateTimeZone $timezone = null,
    ): self {
        $column = new self($table, $schema['name'], $timezone);

        $column->nullable = !$schema['notnull'];
        $column->type = \strtolower($schema['type']);

        if ((bool) $schema['pk'] && $column->type === 'integer') {
            $column->primaryKey = true;
        }

        /*
         * Normalizing default value.
         */
        $column->defaultValue = $schema['dflt_value'];

        if (
            \is_string($column->defaultValue)
            && \preg_match('/^[\'""].*?[\'"]$/', $column->defaultValue)
        ) {
            $column->defaultValue = \substr($column->defaultValue, 1, -1);
        }

        if (
            !\preg_match(
                '/^(?P<type>[a-z]+) *(?:\((?P<options>[^\)]+)\))?/',
                $schema['type'],
                $matches,
            )
        ) {
            //No type definition included
            return $column;
        }

        // reformatted type value
        $column->type = $matches['type'];

        //Fetching size options
        if (!empty($matches['options'])) {
            $options = \explode(',', $matches['options']);

            if (\count($options) > 1) {
                $column->precision = (int) $options[0];
                $column->scale = (int) $options[1];
            } else {
                $column->size = (int) $options[0];
            }
        }

        if ($column->type === 'enum') {
            /** @var non-empty-string|list<string> $definition */
            $definition = $schema['table'];
            /** @var non-empty-string $name */
            $name = $schema['name'];
            /** @var non-empty-string $identifier */
            $identifier = $schema['identifier'];

            $column->enumValues = self::parseEnumValues(
                \is_array($definition) ? \implode("\n", $definition) : $definition,
                $name,
                $identifier,
            );
        }

        return $column;
    }

    /**
     * DBMS specific reverse mapping must map database specific type into limited set of abstract
     * types.
     *
     * @psalm-return non-empty-string
     */
    public function getAbstractType(): string
    {
        if ($this->primaryKey && $this->type === 'integer') {
            return 'primary';
        }

        return parent::getAbstractType();
    }

    /**
     * @psalm-return non-empty-string
     */
    public function sqlStatement(DriverInterface $driver): string
    {
        $statement = parent::sqlStatement($driver);
        if ($this->getAbstractType() !== 'enum') {
            return $statement;
        }

        $enumValues = [];
        foreach ($this->enumValues as $value) {
            $enumValues[] = $driver->quote($value);
        }

        $quoted = $driver->identifier($this->name);

        return "$statement CHECK ({$quoted} IN (" . \implode(', ', $enumValues) . '))';
    }

    protected static function isEnum(AbstractColumn $column): bool
    {
        return false;
    }

    protected static function isJson(AbstractColumn $column): ?bool
    {
        // In SQLite, we cannot determine if a column has a JSON type.
        return $column->getAbstractType() === 'text' ? null : false;
    }

    protected function quoteEnum(DriverInterface $driver): string
    {
        return '';
    }

    /**
     * Reads the values of the `CHECK (<column> IN (...))` constraint of an enum column from
     * `sqlite_master.sql`.
     *
     * SQLite keeps that text as it was written, and SQLite builds such as DoltLite store their own
     * canonical form instead, so the parser does not rely on line breaks or spacing: the whole
     * definition is searched, and the values are read as SQL string literals.
     *
     * @return list<string>
     */
    private static function parseEnumValues(string $definition, string $name, string $identifier): array
    {
        $column = \sprintf('(?:%s|%s)', \preg_quote($identifier, '/'), \preg_quote($name, '/'));
        // Each `''` can only be read one way here; with an ambiguous literal or an optional comma
        // PCRE backtracks exponentially and hits its limit on longer lists.
        $literal = "'[^']*(?:''[^']*)*'";

        $pattern = "/{$column}\\s+enum\\b.*?CHECK\\s*\\(\\s*{$column}\\s*IN\\s*\\("
            . "\\s*({$literal}(?:\\s*,\\s*{$literal})*)?\\s*\\)\\s*\\)/is";
        if (!\preg_match($pattern, $definition, $matches) || !isset($matches[1])) {
            return [];
        }

        \preg_match_all("/'([^']*(?:''[^']*)*)'/", $matches[1], $values);

        return \array_map(static fn(string $value): string => \str_replace("''", "'", $value), $values[1]);
    }
}
