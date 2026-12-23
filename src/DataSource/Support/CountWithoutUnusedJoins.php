<?php

namespace PowerComponents\Turbine\DataSource\Support;

use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model};
use Illuminate\Database\Query\{Builder as QueryBuilder, JoinClause};

/**
 * Counts a paginated query without the joins that no where clause needs.
 *
 * A datasource often joins to-one tables only to display or sort by their columns. Counting
 * through those joins makes the database look up every row of each joined table. This
 * keeps a join in the count only when a where clause references it (directly, or through
 * another join that stays), when its ON clause filters rows, or when it is not an inner or
 * left join. Opt-in: dropping a join is only safe when it neither filters nor multiplies rows,
 * which the developer knows and the query does not say.
 */
final class CountWithoutUnusedJoins
{
    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @return int|null null when the query must keep its regular count
     */
    public static function count(EloquentBuilder|QueryBuilder $query): ?int
    {
        // toBase() applies Eloquent global scopes, so they stay in the count.
        $base = $query instanceof EloquentBuilder ? $query->toBase() : clone $query;

        /** @var list<JoinClause> $joins */
        $joins = $base->joins ?? [];

        if ($joins === [] || $base->distinct !== false || $base->groups || $base->havings || $base->unions) {
            return null;
        }

        $onText = [];
        foreach ($joins as $i => $join) {
            $text = self::conditionText($join->wheres);

            if (! is_string($join->table) || $text === null) {
                return null;
            }

            $onText[$i] = $text;
        }

        // The where clauses as SQL, without the select list, joins and order (none of them filter rows).
        $whereSql = $base->cloneWithout(['columns', 'joins', 'orders', 'limit', 'offset'])->toSql();

        $needed = [];
        foreach ($joins as $i => $join) {
            if (! in_array($join->type, ['inner', 'left'], true) || ! self::isPlainKeyJoin($join) || self::references($whereSql, self::alias($join))) {
                $needed[$i] = true;
            }
        }

        // A join that stays keeps the joins its ON clause depends on.
        do {
            $added = false;
            foreach (array_keys($needed) as $i) {
                foreach ($joins as $j => $other) {
                    if (! isset($needed[$j]) && $j !== $i && self::references($onText[$i], self::alias($other))) {
                        $needed[$j] = $added = true;
                    }
                }
            }
        } while ($added);

        if (count($needed) === count($joins)) {
            return null;
        }

        $kept = array_values(array_filter($joins, fn ($i) => isset($needed[$i]), ARRAY_FILTER_USE_KEY));

        $slim = $base->cloneWithout(['orders', 'limit', 'offset'])->cloneWithoutBindings(['order']);
        $slim->joins = $kept;
        $slim->bindings['join'] = array_merge([], ...array_map(fn (JoinClause $join) => $join->getBindings(), $kept));

        return $slim->count();
    }

    /** `join('brands as b', ...)` is referenced as `b`. */
    private static function alias(JoinClause $join): string
    {
        /** @var string $table */
        $table = $join->table;
        $parts = preg_split('/\s+as\s+/i', trim($table)) ?: [$table];

        return trim((string) end($parts));
    }

    /** Only `a.x = b.y` comparisons: such a join neither filters by a value nor depends on bindings. */
    private static function isPlainKeyJoin(JoinClause $join): bool
    {
        foreach ($join->wheres as $where) {
            if (($where['type'] ?? null) !== 'Column' || ($where['operator'] ?? null) !== '=' || ($where['boolean'] ?? 'and') !== 'and') {
                return false;
            }
        }

        return $join->wheres !== [];
    }

    /**
     * The column names and raw SQL of a join's conditions, to see which other joins it uses.
     *
     * @param  array<int, array<string, mixed>>  $wheres
     */
    private static function conditionText(array $wheres): ?string
    {
        $text = '';

        foreach ($wheres as $where) {
            $type = $where['type'] ?? null;

            if ($type === 'Nested') {
                $query = $where['query'] ?? null;
                $nested = $query instanceof QueryBuilder ? self::conditionText($query->wheres) : null;

                if ($nested === null) {
                    return null;
                }

                $text .= ' '.$nested;

                continue;
            }

            if (! in_array($type, ['Column', 'Basic', 'In', 'NotIn', 'Null', 'NotNull', 'raw', 'between'], true)) {
                return null; // subqueries and the like: leave the count alone
            }

            foreach (['first', 'second', 'column', 'sql'] as $key) {
                if (isset($where[$key]) && is_string($where[$key])) {
                    $text .= ' '.$where[$key];
                }
            }
        }

        return $text;
    }

    /** Whether `$sql` names `$alias.` as a table prefix, quoted (`x`, "x", [x]) or not. */
    private static function references(string $sql, string $alias): bool
    {
        return preg_match('/(?<![\w$])[`"\[]?'.preg_quote($alias, '/').'[`"\]]?\./i', $sql) === 1;
    }
}
