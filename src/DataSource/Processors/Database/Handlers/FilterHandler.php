<?php

namespace PowerComponents\Turbine\DataSource\Processors\Database\Handlers;

use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model};
use Illuminate\Database\Query\Builder as QueryBuilder;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Support\InputOperators;
use PowerComponents\Turbine\Support\{FilterBag, FilterTypes};

/** @internal */
class FilterHandler
{
    use InputOperators;

    public function __construct(
        private readonly Context $component
    ) {}

    /** @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @return EloquentBuilder<Model>|QueryBuilder */
    public function apply(EloquentBuilder|QueryBuilder $query): EloquentBuilder|QueryBuilder
    {
        $filterDefinitions = collect($this->component->declaredFilters());
        $filters = $this->component->state()->filters;

        if ($filterDefinitions->isEmpty() || empty($filters)) {
            return $query;
        }

        foreach ($filters as $bagKey => $record) {
            if (! FilterBag::isRecord($record)) {
                continue;
            }

            $bagKey = (string) $bagKey;

            $filter = $filterDefinitions->first(
                fn ($definition) => FilterBag::matchesDefinition($definition, $bagKey)
            );

            if ($filter === null) {
                continue;
            }

            $record = FilterBag::forDefinition($filter, $record);

            if (! FilterBag::isActive($record)) {
                continue;
            }

            $sqlField = FilterBag::sqlField($filter, $bagKey);
            $filterType = $record['type'];
            $value = $record['value'] ?? null;

            $query->where(function ($query) use ($filterType, $sqlField, $value, $filter, $filters, $bagKey) {
                $type = FilterTypes::for($filterType);

                if ($type === null) {
                    return;
                }

                $context = $filterType === 'input_text'
                    ? [
                        'selected' => $this->validateInputTextOptions($filters, $bagKey, $this->resolveConfiguredOperators($filter)),
                        'searchMorphs' => $this->component->searchMorphs(),
                    ]
                    : [];

                $type->applyDatabase($this->component, $filter, $query, $sqlField, $value, $context);
            });
        }

        return $query;
    }
}
