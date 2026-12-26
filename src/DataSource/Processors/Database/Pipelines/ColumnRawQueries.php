<?php

namespace PowerComponents\Turbine\DataSource\Processors\Database\Pipelines;

use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Support\Sql;
use PowerComponents\Turbine\Support\ColumnDefinition;

/** @internal */
class ColumnRawQueries
{
    public function __construct(protected Context $component) {}

    public function handle(mixed $query, Closure $next): mixed
    {
        if (! ($query instanceof EloquentBuilder || $query instanceof MorphToMany || $query instanceof QueryBuilder)) {
            return $next($query);
        }

        if (! $this->component->hasResolvedColumns()) {
            return $next($query);
        }

        $this->apply($query, grouped: false);

        return $next($query);
    }

    public function apply(mixed $query, bool $grouped): void
    {
        foreach (ColumnDefinition::fromList($this->component->declaredColumns()) as $column) {
            foreach ($column->rawQueries as $rawQueryConfig) {
                $method = data_get($rawQueryConfig, 'method', 'whereRaw');

                if (is_string($method) && str_starts_with($method, 'orWhere') === $grouped) {
                    $this->executeRawQuery($query, $rawQueryConfig);
                }
            }
        }
    }

    /** @param  array<string, mixed>  $rawQueryConfig */
    private function executeRawQuery(mixed $query, array $rawQueryConfig): void
    {
        $isEnabled = data_get($rawQueryConfig, 'enabled', true);

        if ($isEnabled instanceof Closure && ! $isEnabled($this->component)) {
            return;
        }

        if (! $isEnabled) {
            return;
        }

        /** @var string|Closure|null $sql */
        $sql = data_get($rawQueryConfig, 'sql');
        /** @var array<int|string, mixed> $bindings */
        $bindings = data_get($rawQueryConfig, 'bindings', []);
        $method = data_get($rawQueryConfig, 'method', 'whereRaw');

        $resolvedSql = $this->resolvePlaceholders($sql, true);
        $resolvedBindings = $this->resolveBindings($bindings);

        if ($resolvedSql) {
            // The SQL may hold an OR of its own.
            if ($method === 'whereRaw') {
                $resolvedSql = "({$resolvedSql})";
            }

            $query->{$method}($resolvedSql, $resolvedBindings);
        }
    }

    private function resolvePlaceholders(string|Closure|null $sql, bool $rawContext = false): ?string
    {
        if (is_null($sql)) {
            return null;
        }

        if ($sql instanceof Closure) {
            $sql = $sql();
        }

        return preg_replace_callback('/\{([\w.]+)\}/', function (array $matches) use ($rawContext): string {
            $property = trim($matches[1]);

            if ($property === 'sortDirection') {
                return Sql::sanitizeSortDirection($this->component->state()->sortDirection);
            }

            if ($rawContext) {
                return $matches[0];
            }

            /** @var string $value */
            $value = data_get($this->component, $property, '');

            return $value;
        }, $sql);
    }

    /**
     * @param  array<int|string, mixed>  $bindings
     * @return array<int|string, mixed>
     */
    private function resolveBindings(array $bindings): array
    {
        return array_map(function ($param) {
            if ($param instanceof Closure) {
                return $param($this->component);
            }

            if (is_string($param)) {
                return $this->resolvePlaceholders($param);
            }

            return $param;
        }, $bindings);
    }
}
