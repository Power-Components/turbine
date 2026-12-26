<?php

namespace PowerComponents\Turbine\DataSource\Processors\Database\Pipelines;

use Closure;
use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model};
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Support\Sql;

/**
 * datasource() and transformQuery() choose the rows of the grid; search and filters only narrow them.
 * Each side ends as one group, so a loose orWhere() in transformQuery() does not let rows around the other.
 *
 * @internal
 */
class TransformQuery
{
    public function __construct(protected Context $component) {}

    public function handle(mixed $query, Closure $next): mixed
    {
        if (! $this->isQuery($query)) {
            return $next($this->component->transformQuery($query));
        }

        $base = Sql::baseQuery($query);
        $wheres = $base->wheres;
        $bindings = $base->getRawBindings()['where'];

        $query = $this->component->transformQuery($query);

        if (! $this->isQuery($query)) {
            return $next($query);
        }

        // Another query, such as one that reads from the first: its conditions are all its own.
        if (Sql::baseQuery($query) !== $base) {
            Sql::groupWheres($query);

            return $next($query);
        }

        $own = isset($wheres[0]['datasource']) ? 1 : 0;
        $ownBindings = $own === 1 ? count($wheres[0]['query']->getRawBindings()['where']) : 0;

        $added = $base->forNestedWhere();
        $added->mergeWheres(array_slice($base->wheres, count($wheres)), array_slice($base->getRawBindings()['where'], count($bindings)));

        $rows = $base->forNestedWhere();
        $rows->mergeWheres(array_slice($wheres, 0, $own), array_slice($bindings, 0, $ownBindings));
        $rows->addNestedWhereQuery($added, str_replace(' not', '', $added->wheres[0]['boolean'] ?? 'and'));

        $filters = $base->forNestedWhere();
        $filters->mergeWheres(array_slice($wheres, $own), array_slice($bindings, $ownBindings));

        $base->wheres = [];
        $base->setBindings([])->addNestedWhereQuery($rows)->addNestedWhereQuery($filters);

        return $next($query);
    }

    /** @phpstan-assert-if-true EloquentBuilder<Model>|QueryBuilder|Relation<Model, Model, mixed> $query */
    private function isQuery(mixed $query): bool
    {
        return $query instanceof EloquentBuilder || $query instanceof QueryBuilder || $query instanceof Relation;
    }
}
