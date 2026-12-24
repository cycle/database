<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Oracle;

use Cycle\Database\Driver\CachingCompilerInterface;
use Cycle\Database\Driver\Compiler;
use Cycle\Database\Driver\Oracle\Injection\CompileJson;
use Cycle\Database\Driver\Quoter;
use Cycle\Database\Exception\CompilerException;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\FragmentInterface;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Injection\ParameterInterface;
use Cycle\Database\Query\ConflictAction;
use Cycle\Database\Query\QueryParameters;

/**
 * Oracle 12.2+ dialect.
 */
class OracleCompiler extends Compiler implements CachingCompilerInterface
{
    protected const TABLE_ALIAS = ' ';
    private const MERGE_TARGET_ALIAS = 'target';
    private const MERGE_SOURCE_ALIAS = 'source';

    /**
     * Parameters go in the order the clause renders them: offset first, then limit.
     *
     * @psalm-return non-empty-string
     */
    #[\Override]
    public function hashLimit(QueryParameters $params, array $tokens): string
    {
        if ($tokens['offset'] !== null) {
            $params->push(new Parameter($tokens['offset']));
        }

        if ($tokens['limit'] !== null) {
            $params->push(new Parameter($tokens['limit']));
        }

        return \sprintf('_%d_%d', $tokens['limit'] === null, $tokens['offset'] === null);
    }

    /**
     * A SELECT without a table reads from `DUAL`.
     *
     * Oracle before 23ai rejects `FOR UPDATE` together with a row limit (ORA-02014). A limited single-table
     * select is locked through its row ids instead: `WHERE ROWID IN (<limited select of ROWID>) FOR UPDATE`.
     */
    #[\Override]
    protected function selectQuery(QueryParameters $params, Quoter $q, array $tokens): string
    {
        if ($tokens['from'] === []) {
            $tokens['from'] = [new Fragment('DUAL')];
        }

        if (!$tokens['forUpdate'] || ($tokens['limit'] === null && $tokens['offset'] === null)) {
            return parent::selectQuery($params, $q, $tokens);
        }

        $plain = \count($tokens['from']) === 1 && \is_string($tokens['from'][0])
            && $tokens['join'] === [] && $tokens['groupBy'] === [] && $tokens['having'] === []
            && $tokens['distinct'] === false
            && $tokens['union'] === [] && $tokens['intersect'] === [] && $tokens['except'] === [];

        if (!$plain) {
            return parent::selectQuery($params, $q, $tokens);
        }

        // The table goes first to register its alias, as in Compiler::selectQuery().
        $table = $this->name($params, $q, $tokens['from'][0], true);
        $columns = $this->columns($params, $q, $tokens['columns']);
        $rowIds = parent::selectQuery($params, $q, [
            'columns' => [new Fragment('ROWID')],
            'forUpdate' => false,
        ] + $tokens);

        return \sprintf(
            "SELECT %s\nFROM %s\nWHERE ROWID IN (%s)%s\nFOR UPDATE",
            $columns,
            $table,
            $rowIds,
            $this->optional("\nORDER BY", $this->orderBy($params, $q, $tokens['orderBy'])),
        );
    }

    /**
     * @link https://docs.oracle.com/en/database/oracle/oracle-database/19/sqlrf/SELECT.html#GUID-CFA006CA-6FF1-4972-821E-6996142A51C6__BABHFGAA
     */
    #[\Override]
    protected function limit(QueryParameters $params, Quoter $q, ?int $limit = null, ?int $offset = null): string
    {
        $statement = [];

        if ($offset !== null) {
            $statement[] = 'OFFSET ? ROWS';
            $params->push(new Parameter($offset));
        }

        if ($limit !== null) {
            $statement[] = 'FETCH NEXT ? ROWS ONLY';
            $params->push(new Parameter($limit));
        }

        return \implode(' ', $statement);
    }

    /**
     * Oracle before 21c knows `EXCEPT` as `MINUS`.
     */
    #[\Override]
    protected function excepts(QueryParameters $params, Quoter $q, array $excepts): string
    {
        return (string) \preg_replace('/^EXCEPT /m', 'MINUS ', parent::excepts($params, $q, $excepts));
    }

    #[\Override]
    protected function compileJsonOrderBy(string $path): FragmentInterface
    {
        return new CompileJson($path);
    }

    /**
     * Several rows are inserted with `INSERT … SELECT … FROM DUAL UNION ALL …`, which every
     * supported version accepts. Generated keys come back through `RETURNING … INTO ?` for a single
     * row only: Oracle does not return into variables from a multi-row insert.
     */
    #[\Override]
    protected function insertQuery(QueryParameters $params, Quoter $q, array $tokens): string
    {
        $table = $this->name($params, $q, $tokens['table'], true);
        $return = $tokens['return'] ?? [];

        if ($tokens['columns'] === []) {
            // There is no `DEFAULT VALUES` in Oracle: name the returned column, or the only one.
            $column = \is_string($return[0] ?? null) ? $this->quoteIdentifier($return[0]) : null;
            $query = $column === null
                ? \sprintf('INSERT INTO %s VALUES (DEFAULT)', $table)
                : \sprintf('INSERT INTO %s (%s) VALUES (DEFAULT)', $table, $column);

            return $this->returningInto($params, $q, $query, $return);
        }

        $columns = $this->columns($params, $q, $tokens['columns']);

        if (\count($tokens['values']) === 1) {
            $query = \sprintf(
                'INSERT INTO %s (%s) VALUES %s',
                $table,
                $columns,
                $this->value($params, $q, $tokens['values'][0]),
            );

            return $this->returningInto($params, $q, $query, $return);
        }

        return \sprintf(
            "INSERT INTO %s (%s)\n%s",
            $table,
            $columns,
            $this->selectRows($params, $q, $tokens['values']),
        );
    }

    /**
     * Compile UPSERT as a MERGE statement over the rows selected from `DUAL`.
     *
     * @psalm-return non-empty-string
     */
    #[\Override]
    protected function upsertQuery(QueryParameters $params, Quoter $q, array $tokens): string
    {
        $onConflict = $this->requireOnConflict($tokens);

        $tokens['columns'] === [] and throw new CompilerException('Upsert query must define at least one column.');

        $conflictColumns = $onConflict->getTarget();
        $conflictColumns === [] and throw new CompilerException('Upsert query must define a conflict target.');

        $target = $this->quoteIdentifier(self::MERGE_TARGET_ALIAS);
        $source = $this->quoteIdentifier(self::MERGE_SOURCE_ALIAS);

        $merge = \sprintf(
            'MERGE INTO %s %s USING (%s) %s ON (%s)',
            $this->name($params, $q, $tokens['table'], true),
            $target,
            $this->selectRows($params, $q, $tokens['values'], $tokens['columns']),
            $source,
            \implode(' AND ', \array_map(
                function (string $column) use ($params, $q, $target, $source): string {
                    $name = $this->name($params, $q, $column);
                    return \sprintf('%s.%s = %s.%s', $target, $name, $source, $name);
                },
                $conflictColumns,
            )),
        );

        if ($onConflict->getAction() !== ConflictAction::Nothing) {
            $merge .= ' WHEN MATCHED THEN UPDATE SET ' . $this->upsertUpdateClause(
                $params,
                $q,
                $tokens['columns'],
                $conflictColumns,
                $onConflict->getUpdate(),
                self::MERGE_SOURCE_ALIAS,
                self::MERGE_TARGET_ALIAS,
            );
        }

        return $merge . \sprintf(
            ' WHEN NOT MATCHED THEN INSERT (%s) VALUES (%s)',
            $this->columns($params, $q, $tokens['columns']),
            \implode(', ', \array_map(
                fn(string $column): string => $source . '.' . $this->name($params, $q, $column),
                $tokens['columns'],
            )),
        );
    }

    /**
     * Render rows as `SELECT ?, ? FROM DUAL UNION ALL SELECT …`, naming the columns when given.
     *
     * @param list<mixed> $rows
     * @param list<non-empty-string> $columns
     */
    private function selectRows(QueryParameters $params, Quoter $q, array $rows, array $columns = []): string
    {
        $selects = [];
        foreach ($rows as $row) {
            $values = $row instanceof ParameterInterface && $row->isArray() ? $row->getValue() : [$row];

            $items = [];
            foreach (\array_values($values) as $i => $value) {
                $item = $this->value($params, $q, $value);
                isset($columns[$i]) and $item .= ' ' . $this->name($params, $q, $columns[$i]);
                $items[] = $item;
            }

            $selects[] = 'SELECT ' . \implode(', ', $items) . ' FROM DUAL';
        }

        return \implode("\nUNION ALL ", $selects);
    }

    /**
     * Append `RETURNING … INTO ?, …`; {@see OracleDriver::executeReturning()} binds the outputs.
     *
     * @param list<FragmentInterface|non-empty-string|null> $return
     */
    private function returningInto(QueryParameters $params, Quoter $q, string $query, array $return): string
    {
        $return = \array_values(\array_filter($return, static fn(mixed $column): bool => $column !== null));
        if ($return === []) {
            return $query;
        }

        return \sprintf(
            '%s RETURNING %s INTO %s',
            $query,
            \implode(', ', \array_map(
                fn(string|FragmentInterface $column): string => $column instanceof FragmentInterface
                    ? $this->fragment($params, $q, $column)
                    : $this->quoteIdentifier($column),
                $return,
            )),
            \implode(', ', \array_fill(0, \count($return), '?')),
        );
    }
}
