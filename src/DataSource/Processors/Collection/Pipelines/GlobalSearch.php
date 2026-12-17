<?php

namespace PowerComponents\Turbine\DataSource\Processors\Collection\Pipelines;

use Closure;
use Illuminate\Support\{Collection, Str};
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\Support\{ColumnDefinition, PowerSearch};

/** @internal */
final class GlobalSearch
{
    public function __construct(protected Context $component) {}

    /**
     * @param  Collection<int, mixed>  $collection
     * @return Collection<int, mixed>
     */
    public function handle(Collection $collection, Closure $next): Collection
    {
        $term = PowerSearch::for($this->component)->text;

        if (blank($term)) {
            return $next($collection);
        }

        $searchableColumns = collect(ColumnDefinition::fromList($this->component->declaredColumns()))
            ->filter(fn (ColumnDefinition $column): bool => $column->searchable);

        if ($searchableColumns->isEmpty()) {
            return $next($collection);
        }

        $results = $collection->filter(function ($row) use ($searchableColumns, $term) {
            $row = (object) $row;

            return $searchableColumns->contains(function (ColumnDefinition $column) use ($row, $term) {
                $field = $column->dataFieldOrField();
                /** @var string $value */
                $value = data_get($row, $field);

                /** @var string $search */
                $search = trim(strtolower(htmlspecialchars($term, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

                $search = $this->getBeforeSearchMethod($field, $search);

                return Str::contains(strtolower($value), strtolower(strval($search)));
            });
        });

        return $next($results);
    }

    protected function getBeforeSearchMethod(string $field, ?string $search): ?string
    {
        return $this->component->applyBeforeSearch($field, $search);
    }
}
