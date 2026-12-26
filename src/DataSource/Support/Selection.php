<?php

namespace PowerComponents\Turbine\DataSource\Support;

use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model};
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use LogicException;
use PowerComponents\Turbine\DataSource\{DataTransformer, ProcessDataSource};
use PowerComponents\Turbine\Support\Actions\ActionsResolver;
use PowerComponents\Turbine\Support\State\ArrayGridContext;
use PowerComponents\Turbine\Turbine;

/** @internal */
final class Selection
{
    /**
     * The selected rows among the ones the grid can show, so a key from the request never reaches any other row.
     *
     * @param  list<mixed>  $keys
     * @return EloquentBuilder<Model>|QueryBuilder
     */
    public static function query(ArrayGridContext $context, array $keys, bool $except): EloquentBuilder|QueryBuilder
    {
        $datasource = ProcessDataSource::make($context)->resolveDatasource();

        if ($datasource instanceof Relation) {
            $datasource = $datasource->getQuery();
        }

        if (! $datasource instanceof EloquentBuilder && ! $datasource instanceof QueryBuilder) {
            throw new LogicException('selectedQuery() needs a grid whose datasource() is a query.');
        }

        /** @var EloquentBuilder<Model>|QueryBuilder $query */
        $query = $context->transformQuery(Turbine::applyColumnRawQueries($context, Turbine::applySoftDeletes($context, Turbine::applyFilters($context, $datasource))));
        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query;

        // Laravel leaves HAVING out of a delete, and a condition only reaches the first part of a UNION:
        // both would act on rows the user did not select.
        if ($base->havings || $base->unions) {
            throw new LogicException('selectedQuery() does not support a query with HAVING or UNION.');
        }

        // As one group, so an orWhere() of the grid does not let rows around the conditions below.
        if ($base->wheres !== []) {
            $group = $base->forNestedWhere();
            $group->wheres = $base->wheres;
            $base->wheres = [['type' => 'Nested', 'query' => $group, 'boolean' => 'and']];
        }

        $table = Sql::tableName($query);
        $key = $context->state()->primaryKey;
        $column = $table === null || str_contains($key, '.') ? $key : $table.'.'.$key;

        // Strings, because MySQL finds almost every text key equal to the number 0.
        $keys = array_map(strval(...), array_filter($keys, fn (mixed $item): bool => is_int($item) || is_string($item)));

        $base->reorder()->whereIn($column, $keys, not: $except);

        if ($context->hasActionRules()) {
            $blocked = self::blockedKeys($context, $query, $column);
            /** @var Collection<int, mixed> $integers */
            $integers = collect($blocked);

            // Integers are inlined: databases cap the number of bound parameters.
            array_filter($blocked, is_string(...)) === []
                ? $base->whereIntegerNotInRaw($column, $integers)
                : $base->whereNotIn($column, $blocked);
        }

        return $query;
    }

    /**
     * Rows whose checkbox a rule hides or disables. The rules are PHP, so every selected row is read.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @return list<int|string>
     */
    private static function blockedKeys(ArrayGridContext $context, EloquentBuilder|QueryBuilder $query, string $column): array
    {
        $transformer = new DataTransformer($context);
        $resolver = new ActionsResolver($context);
        $blocked = [];

        foreach ((clone $query)->orderBy($column)->lazy() as $row) {
            $key = data_get($row, $context->state()->primaryKey);

            // The rules get the row as the page shows it.
            /** @var object $shown */
            $shown = $transformer->transformForExport([$row])->first();

            if ((is_int($key) || is_string($key)) && $resolver->canSelect($shown) === false) {
                $blocked[] = $key;
            }
        }

        return $blocked;
    }
}
