<?php

namespace PowerComponents\Turbine\DataSource\Processors\Collection\Pipelines;

use Closure;
use Illuminate\Support\Collection;
use PowerComponents\Turbine\Contracts\Context;

/** @internal */
final class Sorting
{
    public function __construct(protected Context $component) {}

    /**
     * @param  Collection<int, mixed>  $collection
     * @return Collection<int, mixed>
     */
    public function handle(Collection $collection, Closure $next): Collection
    {
        $state = $this->component->state();

        if (blank($state->sortField)) {
            return $next($collection);
        }

        if ($state->multiSort) {
            return $next($this->applyMultipleSort($collection));
        }

        return $next($this->applySingleSort($collection, $state->sortField, $state->sortDirection));
    }

    /** @param  Collection<int, mixed>  $collection
     * @return Collection<int, mixed> */
    private function applySingleSort(Collection $collection, string $sortField, string $direction): Collection
    {
        $sortCallback = $this->component->getSortCallback($sortField);

        if ($sortCallback !== null) {
            return $sortCallback($collection, $direction);
        }

        if (! $this->component->isValidSortField($sortField)) {
            return $collection;
        }

        $isDescending = $direction === 'desc';

        return $collection->sortBy($sortField, SORT_REGULAR, $isDescending);
    }

    /** @param  Collection<int, mixed>  $collection
     * @return Collection<int, mixed> */
    /** @param  Collection<int, mixed>  $collection
     * @return Collection<int, mixed> */
    private function applyMultipleSort(Collection $collection): Collection
    {
        /** @var array<int, array{string, 'asc'|'desc'}> $sortArray */
        $sortArray = [];
        $callbackFields = [];

        foreach ($this->component->state()->sortArray as $sortField => $sortDirection) {
            /** @var 'asc'|'desc' $sortDirection */
            $sortCallback = $this->component->getSortCallback($sortField);

            if ($sortCallback !== null) {
                $callbackFields[] = ['field' => $sortField, 'direction' => $sortDirection, 'callback' => $sortCallback];

                continue;
            }

            if (! $this->component->isValidSortField($sortField)) {
                continue;
            }

            $sortArray[] = [$sortField, $sortDirection];
        }

        // Apply standard sorting first
        if (filled($sortArray)) {
            $collection = $collection->sortBy($sortArray);
        }

        // Apply callback sorting
        foreach ($callbackFields as $callbackField) {
            $collection = $callbackField['callback']($collection, $callbackField['direction']);
        }

        return $collection;
    }
}
