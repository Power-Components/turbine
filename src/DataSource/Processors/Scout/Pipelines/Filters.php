<?php

namespace PowerComponents\Turbine\DataSource\Processors\Scout\Pipelines;

use Closure;
use Composer\InstalledVersions;
use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Builder as ScoutBuilder;
use Laravel\Scout\Engines\{MeilisearchEngine, TypesenseEngine};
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

            $field = FilterBag::sqlField($filter, $bagKey);

            // Scout 10 keeps one condition per field.
            if (! array_key_exists($field, $builder->wheres)) {
                $builder->where($field, $this->quoted($builder, $record['value'] ?? null));
            }
        }

        return $next($builder);
    }

    /**
     * The value as the filter syntax of the engine expects it.
     *
     * @param  ScoutBuilder<Model>  $builder
     */
    private function quoted(ScoutBuilder $builder, mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->quoted($builder, $item), $value);
        }

        $engine = method_exists($builder->model, 'searchableUsing') ? $builder->model->searchableUsing() : null;

        return match (true) {
            ! is_string($value) => $value,
            $engine instanceof TypesenseEngine && ! preg_match('/^[\w.\-]+$/D', $value) => '`'.str_replace('`', '', $value).'`',
            $engine instanceof MeilisearchEngine && ! self::scoutQuotesMeilisearch() => addcslashes($value, '"\\'),
            default => $value,
        };
    }

    private static function scoutQuotesMeilisearch(): bool
    {
        $version = (string) InstalledVersions::getVersion('laravel/scout');

        return version_compare($version, '11.8', '>=')
            || (version_compare($version, '10.23.1', '>=') && version_compare($version, '11', '<'));
    }
}
