<?php

namespace PowerComponents\Turbine\Components\Filters\Types;

use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model};
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use PowerComponents\Turbine\Components\Filters\FilterBase;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Builders\BuilderBase;

interface FilterType
{
    public function key(): string;

    /**
     * @param  array<array-key, mixed>|null  $currentRecord
     * @return array{type: string, value: mixed, op?: mixed}
     */
    public function normalizeDefault(mixed $defaultValue, ?array $currentRecord = null): array;

    public function isActive(mixed $value, mixed $op = null): bool;

    public function acceptsArray(bool $isList): bool;

    /**
     * @param  null|array<string, mixed>|FilterBase  $definition
     */
    public function builder(Context $component, FilterBase|array|null $definition = null): BuilderBase;

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  array<string, mixed>  $context
     */
    public function applyDatabase(
        Context $component,
        mixed $definition,
        EloquentBuilder|QueryBuilder $query,
        string $sqlField,
        mixed $value,
        array $context = [],
    ): void;

    /**
     * @param  Collection<int, mixed>  $collection
     * @param  array<string, mixed>  $context
     * @return Collection<int, mixed>
     */
    public function applyCollection(
        Context $component,
        mixed $definition,
        Collection $collection,
        string $sqlField,
        mixed $value,
        array $context = [],
    ): Collection;

    /**
     * @return array<array-key, mixed>|string|null
     */
    public function powerSearchAtom(string $operator, string $value): array|string|null;

    public function supportsPowerSearchComparison(): bool;
}
