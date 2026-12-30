<?php

namespace PowerComponents\Turbine\DataSource\Processors\Pipelines;

use Closure;
use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model};
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\{CursorPaginator, LengthAwarePaginator, Paginator};
use Laravel\Scout\Builder as ScoutBuilder;
use Laravel\Scout\Contracts\{PaginatesEloquentModels, PaginatesEloquentModelsUsingDatabase};
use Laravel\Scout\Engines\Engine;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Support\{CountWithoutUnusedJoins, Sql};
use PowerComponents\Turbine\Support\FrozenCursorPaginator;

class Pagination
{
    public function __construct(protected Context $component) {}

    /** @return LengthAwarePaginator<int, mixed>|Paginator<int, mixed>|CursorPaginator<int, mixed> */
    public function handle(mixed $query, Closure $next): LengthAwarePaginator|Paginator|CursorPaginator
    {
        $setUp = $this->component->state()->setUp;
        $paginateRaw = $this->component->state()->paginateRaw;

        /** @var string $pageName */
        $pageName = data_get($setUp, 'footer.pageName', 'page');
        /** @var mixed $perPageFromSetup */
        $perPageFromSetup = data_get($setUp, 'footer.perPage');
        $perPage = is_numeric($perPageFromSetup) ? (int) $perPageFromSetup : 10;
        $maxConfig = config('turbine.max_per_page', 1000);
        $maxPerPage = is_numeric($maxConfig) ? (int) $maxConfig : 1000;
        if ($maxPerPage > 0 && $perPage > $maxPerPage) {
            $perPage = $maxPerPage;
        }
        /** @var string $recordCount */
        $recordCount = data_get($setUp, 'footer.recordCount');

        if ($query instanceof ScoutBuilder) {
            $paginate = match (true) {
                $recordCount == 'min' => 'simplePaginate',
                ($paginateRaw && $recordCount == 'min') => 'simplePaginateRaw', // @phpstan-ignore-line
                $paginateRaw => 'paginateRaw',
                default => 'paginate',
            };
        } else {
            $paginate = match (true) {
                $recordCount === 'min' => 'simplePaginate',
                default => 'paginate',
            };
        }

        if ($perPage > 0 && data_get($setUp, 'footer.cursorPagination') === true
            && ($query instanceof EloquentBuilder || $query instanceof QueryBuilder)) {
            $this->orderByKey($query);

            /** @var CursorPaginator<int, mixed> $cursorPaginator */
            $cursorPaginator = $query->cursorPaginate($perPage, cursorName: $pageName);

            return FrozenCursorPaginator::from($cursorPaginator);
        }

        if ($perPage > 0 && $paginate === 'paginate' && data_get($setUp, 'footer.countWithoutUnusedJoins') === true
            && ($query instanceof EloquentBuilder || $query instanceof QueryBuilder)
            && ($total = CountWithoutUnusedJoins::count($query)) !== null) {
            return $query->paginate($perPage, ['*'], $pageName, null, $total);
        }

        /** @var mixed $query */
        if ($perPage > 0) {
            return $this->paginate($query, $paginate, $perPage, $pageName);
        }

        $count = $query instanceof ScoutBuilder ? $this->countHits($query) : $query->count(); // @phpstan-ignore-line

        $this->component->resetToFirstPage($pageName);

        $targetPerPage = $count ?: 10;
        if ($maxPerPage > 0 && $targetPerPage > $maxPerPage) {
            $targetPerPage = $maxPerPage;
        }

        return $this->paginate($query, $paginate, $targetPerPage, $pageName);
    }

    /**
     * With `query()`, Scout's paginate() totals only the rows that callback keeps, while the engine still pages
     * over everything it found: the rows on the last pages can't be reached. Use the total of the engine there.
     *
     * @return LengthAwarePaginator<int, mixed>|Paginator<int, mixed>
     */
    private function paginate(mixed $query, string $method, int $perPage, string $pageName): LengthAwarePaginator|Paginator
    {
        /** @var Engine|null $engine */
        $engine = $method === 'paginate' && $query instanceof ScoutBuilder && $query->queryCallback
            ? $query->model->searchableUsing() // @phpstan-ignore-line
            : null;

        // These engines run `query()` in their own SQL, so their total is already right.
        if ($engine === null || $engine instanceof PaginatesEloquentModels || $engine instanceof PaginatesEloquentModelsUsingDatabase) {
            return $query->$method($perPage, pageName: $pageName); // @phpstan-ignore-line
        }

        /** @var ScoutBuilder<Model> $query */
        $page = Paginator::resolveCurrentPage($pageName);
        $results = $engine->paginate($query, $perPage, $page);
        $models = $engine->map($query, $query->applyAfterRawSearchCallback($results), $query->model);

        /** @var LengthAwarePaginator<int, mixed> $paginator */
        $paginator = new LengthAwarePaginator($models, $engine->getTotalCount($results), $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => $pageName,
        ]);

        return $paginator->appends('query', $query->query);
    }

    /**
     * Scout builders have no count(). The total comes from the engine, because the one of Scout's own
     * paginators leaves out what `query()` drops, and a page of that size would miss rows.
     *
     * @param  ScoutBuilder<Model>  $query
     */
    private function countHits(ScoutBuilder $query): int
    {
        /** @var Engine $engine */
        $engine = $query->model->searchableUsing(); // @phpstan-ignore-line
        $results = $engine->paginate($query, 1, 1);

        return $results instanceof LengthAwarePaginator ? $results->total() : $engine->getTotalCount($results);
    }

    /**
     * A cursor needs a unique, stable order: append the primary key unless the sort already ends on it.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    private function orderByKey(EloquentBuilder|QueryBuilder $query): void
    {
        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query;
        $key = $this->component->state()->primaryKey;
        $table = Sql::tableName($query);
        $qualified = $table === null || str_contains($key, '.') ? $key : $table.'.'.$key;

        /** @var list<array<string, mixed>> $orders */
        $orders = $base->orders ?? [];
        $last = end($orders);

        if (is_array($last) && in_array($last['column'] ?? null, [$key, $qualified], true)) {
            return;
        }

        $direction = is_array($last) && ($last['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

        $query->orderBy($qualified, $direction);
    }
}
