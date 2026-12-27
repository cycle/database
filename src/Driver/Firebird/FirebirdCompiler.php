<?php

/**
 * This file is part of Cycle Database package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Cycle\Database\Driver\Firebird;

use Cycle\Database\Driver\Compiler;
use Cycle\Database\Driver\Quoter;
use Cycle\Database\Exception\CompilerException;
use Cycle\Database\Injection\Fragment;
use Cycle\Database\Injection\FragmentInterface;
use Cycle\Database\Injection\Parameter;
use Cycle\Database\Injection\ParameterInterface;
use Cycle\Database\Query\ConflictAction;
use Cycle\Database\Query\QueryParameters;

/**
 * Firebird 5+ dialect.
 *
 * Firebird cannot tell the type of a parameter in a select list (`SELECT ?` fails with "Data type
 * unknown"), so there is no multi-row `INSERT … SELECT … UNION ALL`: an insert or upsert of several rows
 * is a statement per row, which {@see Query\FirebirdInsertQuery} runs one by one.
 *
 * The compiler does not implement {@see \Cycle\Database\Driver\CachingCompilerInterface}: an upsert binds
 * a value more than once, in an order the cache does not know.
 */
class FirebirdCompiler extends Compiler
{
    private const MERGE_TARGET_ALIAS = 'target';

    /**
     * A SELECT without a table reads from `RDB$DATABASE`. `FOR UPDATE` alone only names a cursor:
     * `WITH LOCK` locks the rows.
     */
    #[\Override]
    protected function selectQuery(QueryParameters $params, Quoter $q, array $tokens): string
    {
        if ($tokens['from'] === []) {
            $tokens['from'] = [new Fragment('RDB$DATABASE')];
        }

        $query = parent::selectQuery($params, $q, $tokens);

        return $tokens['forUpdate'] ? $query . ' WITH LOCK' : $query;
    }

    /**
     * @link https://firebirdsql.org/file/documentation/html/en/refdocs/fblangref50/firebird-50-language-reference.html#fblangref50-dml-select-offsetfetch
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
     * One statement per row, separated by `;`: {@see Query\FirebirdInsertQuery} runs each row on its own.
     */
    #[\Override]
    protected function insertQuery(QueryParameters $params, Quoter $q, array $tokens): string
    {
        $table = $this->name($params, $q, $tokens['table'], true);

        if ($tokens['columns'] === []) {
            return $this->appendReturning($params, $q, \sprintf('INSERT INTO %s DEFAULT VALUES', $table), $tokens);
        }

        $columns = $this->columns($params, $q, $tokens['columns']);

        $statements = [];
        foreach ($tokens['values'] as $row) {
            $statements[] = $this->appendReturning(
                $params,
                $q,
                \sprintf('INSERT INTO %s (%s) VALUES %s', $table, $columns, $this->value($params, $q, $row)),
                $tokens,
            );
        }

        return \implode(";\n", $statements);
    }

    /**
     * An upsert is a `MERGE` per row from `RDB$DATABASE`, with the values bound where they are used: in the
     * search condition, in the update and in the insert. A parameter takes its type from the column it is
     * compared with or assigned to, which `MERGE … USING (SELECT ? …)` would not give it.
     *
     * @psalm-return non-empty-string
     */
    #[\Override]
    protected function upsertQuery(QueryParameters $params, Quoter $q, array $tokens): string
    {
        $tokens['columns'] === [] and throw new CompilerException('Upsert query must define at least one column.');

        $statements = [];
        foreach ($tokens['values'] as $row) {
            // InsertQuery::values() stores every row as a list parameter.
            \assert($row instanceof ParameterInterface);

            /** @var array<non-empty-string, mixed> $values */
            $values = \array_combine($tokens['columns'], (array) $row->getValue());
            $statements[] = $this->mergeRow($params, $q, $tokens, $values);
        }

        return \implode(";\n", $statements);
    }

    #[\Override]
    protected function compileJsonOrderBy(string $path): FragmentInterface
    {
        throw new CompilerException('Firebird driver does not support JSON paths.');
    }

    /**
     * @param array<non-empty-string, mixed> $values The row by column.
     * @psalm-return non-empty-string
     */
    private function mergeRow(QueryParameters $params, Quoter $q, array $tokens, array $values): string
    {
        $onConflict = $this->requireOnConflict($tokens);
        $target = $this->quoteIdentifier(self::MERGE_TARGET_ALIAS);
        $conflictColumns = $onConflict->getTarget();

        $condition = [];
        foreach ($conflictColumns as $column) {
            \array_key_exists($column, $values) or throw new CompilerException(
                \sprintf('Upsert conflict column `%s` is not among the inserted columns.', $column),
            );
            $condition[] = \sprintf('%s.%s = %s', $target, $this->name($params, $q, $column), $this->value($params, $q, $values[$column]));
        }

        $merge = \sprintf(
            'MERGE INTO %s %s USING RDB$DATABASE ON (%s)',
            $this->name($params, $q, $tokens['table'], true),
            $target,
            \implode(' AND ', $condition),
        );

        if ($onConflict->getAction() !== ConflictAction::Nothing) {
            $merge .= ' WHEN MATCHED THEN UPDATE SET '
                . $this->mergeAssignments($params, $q, $onConflict->getUpdate(), $conflictColumns, $values);
        }

        $inserted = [];
        foreach ($values as $value) {
            $inserted[] = $this->value($params, $q, $value);
        }

        return $merge . \sprintf(
            ' WHEN NOT MATCHED THEN INSERT (%s) VALUES (%s)',
            $this->columns($params, $q, \array_keys($values)),
            \implode(', ', $inserted),
        );
    }

    /**
     * @param list<string>|array<string, mixed>|null $update Null updates every column but the conflict target,
     *        a list the given columns from the row, a map each column with its expression.
     * @param list<string> $conflictColumns
     * @param array<non-empty-string, mixed> $values
     */
    private function mergeAssignments(
        QueryParameters $params,
        Quoter $q,
        ?array $update,
        array $conflictColumns,
        array $values,
    ): string {
        // Every column but the conflict target, or the target alone when it is all there is.
        $update ??= \array_values(\array_diff(\array_keys($values), $conflictColumns)) ?: $conflictColumns;

        $update === [] and throw new CompilerException('Upsert query must update at least one column.');

        $assignments = [];
        if (\array_is_list($update)) {
            foreach ($update as $column) {
                \array_key_exists($column, $values) or throw new CompilerException(
                    \sprintf('Upsert update column `%s` is not among the inserted columns.', $column),
                );
                $assignments[] = \sprintf('%s = %s', $this->name($params, $q, $column), $this->value($params, $q, $values[$column]));
            }

            return \implode(', ', $assignments);
        }

        foreach ($update as $column => $value) {
            $assignments[] = \sprintf('%s = %s', $this->name($params, $q, $column), $this->value($params, $q, $value));
        }

        return \implode(', ', $assignments);
    }
}
