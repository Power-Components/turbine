<?php

namespace PowerComponents\Turbine\DataSource\Processors\Scout\Pipelines;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Builder as ScoutBuilder;
use Laravel\Scout\Engines\TypesenseEngine;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\Support\FilterBag;

final class Filters
{
    public function __construct(protected Context $component) {}

    /** @param  ScoutBuilder<Model>  $builder
     * @return ScoutBuilder<Model> */
    public function handle(ScoutBuilder $builder, Closure $next): ScoutBuilder
    {
        $filterDefinitions = collect($this->component->declaredFilters());
        $filters = $this->component->state()->filters;

        if ($filterDefinitions->isEmpty() || empty($filters)) {
            return $next($builder);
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

            $builder->where(FilterBag::sqlField($filter, $bagKey), $this->quoted($builder, $record['value'] ?? null));
        }

        return $next($builder);
    }

    /**
     * Typesense expects free text between backticks.
     *
     * @param  ScoutBuilder<Model>  $builder
     */
    private function quoted(ScoutBuilder $builder, mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->quoted($builder, $item), $value);
        }

        $engine = method_exists($builder->model, 'searchableUsing') ? $builder->model->searchableUsing() : null;

        if (! $engine instanceof TypesenseEngine || ! is_string($value) || preg_match('/^[\w.\-]+$/D', $value)) {
            return $value;
        }

        return '`'.str_replace('`', '', $value).'`';
    }
}
