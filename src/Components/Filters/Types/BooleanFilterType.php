<?php

namespace PowerComponents\Turbine\Components\Filters\Types;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use PowerComponents\Turbine\Components\Filters\FilterBase;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Builders\Boolean;
use PowerComponents\Turbine\Support\{FilterBag, FilterValue};

final readonly class BooleanFilterType implements FilterType
{
    public function key(): string
    {
        return 'boolean';
    }

    public function normalizeDefault(mixed $defaultValue, ?array $currentRecord = null): array
    {
        return FilterBag::record('boolean', $defaultValue);
    }

    public function isActive(mixed $value, mixed $op = null): bool
    {
        return $value !== null && $value !== '' && $value !== 'all';
    }

    public function acceptsArray(bool $isList): bool
    {
        return $isList;
    }

    public function builder(Context $component, FilterBase|array|null $definition = null): Boolean
    {
        return new Boolean($component, $definition);
    }

    public function applyDatabase(
        Context $component,
        mixed $definition,
        EloquentBuilder|QueryBuilder $query,
        string $sqlField,
        mixed $value,
        array $context = [],
    ): void {
        /** @var FilterBase|array<string, mixed>|null $definition */
        $this->builder($component, $definition)->builder($query, $sqlField, FilterValue::map($value));
    }

    public function applyCollection(
        Context $component,
        mixed $definition,
        Collection $collection,
        string $sqlField,
        mixed $value,
        array $context = [],
    ): Collection {
        /** @var FilterBase|array<string, mixed>|null $definition */
        return $this->builder($component, $definition)->collection($collection, $sqlField, FilterValue::map($value));
    }

    public function powerSearchAtom(string $operator, string $value): ?string
    {
        return match (strtolower($value)) {
            'true', 'yes', '1', 'on' => 'true',
            'false', 'no', '0', 'off' => 'false',
            default => null,
        };
    }

    public function supportsPowerSearchComparison(): bool
    {
        return false;
    }
}
