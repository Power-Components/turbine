<?php

namespace PowerComponents\Turbine\DataSource\Processors\Collection\Pipelines;

use Closure;
use Illuminate\Support\Collection;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Support\InputOperators;
use PowerComponents\Turbine\Plugins\FilterBuilder\FilterBuilderHandler;
use PowerComponents\Turbine\Support\{FilterBag, FilterTypes, PowerSearch};

/** @internal */
final class Filters
{
    use InputOperators;

    public function __construct(protected Context $component) {}

    /**
     * @param  Collection<int, mixed>  $collection
     * @return Collection<int, mixed>
     */
    public function handle(Collection $collection, Closure $next): Collection
    {
        $collection = PowerSearch::for($this->component)->applyCollection($this->component, $collection);
        $filterBuilder = new FilterBuilderHandler($this->component);
        $filters = $this->component->state()->filters;

        if (blank($filters)) {
            return $next(
                $filterBuilder->isActive() ? $filterBuilder->applyCollection($collection) : $collection
            );
        }

        $definitions = collect($this->component->declaredFilters());
        $results = $collection;

        foreach ($filters as $bagKey => $record) {
            if (! FilterBag::isRecord($record)) {
                continue;
            }

            $bagKey = (string) $bagKey;
            $definition = $definitions->first(
                fn ($filter) => FilterBag::matchesDefinition($filter, $bagKey)
            );

            if (! $definition) {
                continue;
            }

            $record = FilterBag::forDefinition($definition, $record);

            if (! FilterBag::isActive($record)) {
                continue;
            }

            $sqlField = FilterBag::sqlField($definition, $bagKey);
            $filterType = $record['type'];
            $value = $record['value'] ?? null;

            $type = FilterTypes::for($filterType);

            if ($type === null) {
                continue;
            }

            $context = $filterType === 'input_text'
                ? [
                    'selected' => $this->validateInputTextOptions($filters, $bagKey, $this->resolveConfiguredOperators($definition)),
                ]
                : [];

            $results = $type->applyCollection($this->component, $definition, $results, $sqlField, $value, $context);
        }

        if ($filterBuilder->isActive()) {
            $results = $filterBuilder->applyCollection($results);
        }

        return $next($results);
    }
}
