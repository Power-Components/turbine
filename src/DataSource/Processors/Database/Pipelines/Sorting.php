<?php

namespace PowerComponents\Turbine\DataSource\Processors\Database\Pipelines;

use Closure;
use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model};
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Support\Sql;

/** @internal */
class Sorting
{
    public function __construct(protected Context $component) {}

    public function handle(mixed $query, Closure $next): mixed
    {
        if (! ($query instanceof EloquentBuilder || $query instanceof MorphToMany || $query instanceof QueryBuilder)) {
            return $next($query);
        }

        $state = $this->component->state();

        if (filled($state->sortField)) {
            if ($state->multiSort) {
                // sortArray is mass-assignable; reject any key that is not a
                // declared column instead of forwarding it to ORDER BY.
                $valid = collect($state->sortArray)
                    ->keys()
                    ->every(fn (string $field) => $this->component->isValidSortField($field));

                if ($valid) {
                    $this->applyMultipleSort($query);
                }
            } else {
                if ($this->component->isValidSortField($state->sortField)) {
                    $this->applySingleSort($query, $state->sortField, $state->sortDirection);
                }
            }
        }

        if (! $query instanceof QueryBuilder) {
            $this->breakTiesByKey($query, $state->sortDirection);
        }

        return $next($query);
    }

    /**
     * Rows that tie on every sorted column come back in any order the database likes, so a page can
     * repeat rows of the previous one and skip others. Ordering by the model key last makes each row's
     * place unique. Left out for DISTINCT, GROUP BY and UNION queries, where the key may not be selected.
     *
     * @param  EloquentBuilder<Model>|MorphToMany<Model, Model>  $query
     */
    private function breakTiesByKey(EloquentBuilder|MorphToMany $query, string $direction): void
    {
        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query->getQuery()->getQuery();
        $keyName = $query->getModel()->getKeyName();

        if (blank($base->orders) || ! is_string($keyName) || $keyName === '' || ! is_string($base->from)
            || $base->distinct !== false || filled($base->groups) || filled($base->unions)) {
            return;
        }

        $segments = preg_split('/\s+as\s+/i', trim($base->from)) ?: [];
        $table = (string) end($segments);

        if ($table === '') {
            return;
        }

        $key = $table.'.'.$keyName;

        $alreadySorted = collect($base->orders)->contains(
            fn (array $order) => in_array($order['column'] ?? null, [$key, $keyName], true)
        );

        if (! $alreadySorted) {
            /** @var 'asc'|'desc' $direction */
            $direction = Sql::sanitizeSortDirection($direction);

            $query->orderBy($key, $direction);
        }
    }

    /** @param  EloquentBuilder<Model>|MorphToMany<Model, Model>|QueryBuilder  $query */
    private function applySingleSort(EloquentBuilder|MorphToMany|QueryBuilder $query, string $sortField, string $direction): void
    {
        // A sort callback may interpolate the direction into a raw ORDER BY
        // (e.g. orderByRaw), so it must be restricted to "asc"/"desc" here.
        $direction = Sql::sanitizeSortDirection($direction);

        $sortCallback = $this->component->getSortCallback($sortField);

        if ($sortCallback !== null) {
            $sortCallback($query, $direction);

            return;
        }

        /** @var 'asc'|'desc' $direction */
        $query->orderBy($this->component->resolveSortField($sortField), $direction);
    }

    /** @param  EloquentBuilder<Model>|MorphToMany<Model, Model>|QueryBuilder  $results */
    private function applyMultipleSort(EloquentBuilder|MorphToMany|QueryBuilder $results): void
    {
        foreach ($this->component->state()->sortArray as $sortField => $direction) {
            $direction = Sql::sanitizeSortDirection($direction);

            $sortCallback = $this->component->getSortCallback($sortField);

            if ($sortCallback !== null) {
                $sortCallback($results, $direction);

                continue;
            }

            /** @var 'asc'|'desc' $direction */
            $results->orderBy($this->component->resolveSortField($sortField), $direction);
        }
    }
}
