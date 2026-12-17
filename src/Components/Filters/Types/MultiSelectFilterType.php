<?php

namespace PowerComponents\Turbine\Components\Filters\Types;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use PowerComponents\Turbine\Components\Filters\FilterBase;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Builders\MultiSelect;
use PowerComponents\Turbine\Support\{FilterBag, FilterValue};

final readonly class MultiSelectFilterType implements FilterType
{
    public function key(): string
    {
        return 'multi_select';
    }

    public function normalizeDefault(mixed $defaultValue, ?array $currentRecord = null): array
    {
        $values = is_array($defaultValue) ? $defaultValue : [$defaultValue];

        return FilterBag::record('multi_select', $values);
    }

    public function isActive(mixed $value, mixed $op = null): bool
    {
        if (is_array($value)) {
            return filled(array_filter($value, fn ($item) => filled($item)));
        }

        return filled($value);
    }

    public function acceptsArray(bool $isList): bool
    {
        return true;
    }

    public function builder(Context $component, FilterBase|array|null $definition = null): MultiSelect
    {
        return new MultiSelect($component, $definition);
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
        $this->builder($component, $definition)->builder($query, $sqlField, FilterValue::items($value));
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
        return $this->builder($component, $definition)->collection($collection, $sqlField, FilterValue::items($value));
    }

    /**
     * @return list<string>
     */
    public function powerSearchAtom(string $operator, string $value): array
    {
        return [$value];
    }

    public function supportsPowerSearchComparison(): bool
    {
        return false;
    }
}
