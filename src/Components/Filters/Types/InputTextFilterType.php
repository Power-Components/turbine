<?php

namespace PowerComponents\Turbine\Components\Filters\Types;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use PowerComponents\Turbine\Components\Filters\FilterBase;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Builders\InputText;
use PowerComponents\Turbine\Support\FilterBag;

final readonly class InputTextFilterType implements FilterType
{
    public function key(): string
    {
        return 'input_text';
    }

    public function normalizeDefault(mixed $defaultValue, ?array $currentRecord = null): array
    {
        if (is_array($defaultValue)) {
            return FilterBag::record(
                'input_text',
                $defaultValue['value'] ?? '',
                $defaultValue['operator'] ?? null,
            );
        }

        return FilterBag::record('input_text', $defaultValue);
    }

    public function isActive(mixed $value, mixed $op = null): bool
    {
        return filled($value);
    }

    public function acceptsArray(bool $isList): bool
    {
        return false;
    }

    public function builder(Context $component, FilterBase|array|null $definition = null): InputText
    {
        return new InputText($component, $definition);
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
        $this->builder($component, $definition)->builder($query, $sqlField, [
            'selected' => is_string($context['selected'] ?? null) ? $context['selected'] : 'contains',
            'value' => $value,
            'searchMorphs' => $context['searchMorphs'] ?? [],
        ]);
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
        return $this->builder($component, $definition)->collection($collection, $sqlField, [
            'selected' => is_string($context['selected'] ?? null) ? $context['selected'] : 'contains',
            'value' => $value,
        ]);
    }

    /**
     * @return array{selected: string, value: string}
     */
    public function powerSearchAtom(string $operator, string $value): array
    {
        return ['selected' => 'contains', 'value' => $value];
    }

    public function supportsPowerSearchComparison(): bool
    {
        return false;
    }
}
