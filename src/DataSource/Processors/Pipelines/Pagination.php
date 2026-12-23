<?php

namespace PowerComponents\Turbine\DataSource\Processors\Pipelines;

use Closure;
use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model};
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\{CursorPaginator, LengthAwarePaginator, Paginator};
use Laravel\Scout\Builder as ScoutBuilder;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Support\CountWithoutUnusedJoins;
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
                default => 'paginateSafe',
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
            return $query->$paginate($perPage, pageName: $pageName); // @phpstan-ignore-line
        }

        $count = $query->count(); // @phpstan-ignore-line

        $this->component->resetToFirstPage($pageName);

        $targetPerPage = $count ?: 10;
        if ($maxPerPage > 0 && $targetPerPage > $maxPerPage) {
            $targetPerPage = $maxPerPage;
        }

        return $query->$paginate($targetPerPage, pageName: $pageName); // @phpstan-ignore-line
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
        $qualified = $query instanceof EloquentBuilder
            ? $query->getModel()->qualifyColumn($key)
            : (is_string($base->from) ? $base->from.'.'.$key : $key);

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
