<?php

namespace PowerComponents\Turbine\Components\Filters\Types;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use PowerComponents\Turbine\Components\Filters\FilterBase;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Builders\Number;
use PowerComponents\Turbine\Support\{FilterBag, FilterValue};

final readonly class NumberFilterType implements FilterType
{
    public function key(): string
    {
        return 'number';
    }

    public function normalizeDefault(mixed $defaultValue, ?array $currentRecord = null): array
    {
        /** @var array<string, mixed> $range */
        $range = is_array($currentRecord) && is_array($currentRecord['value'] ?? null)
            ? $currentRecord['value']
            : [];

        if (is_array($defaultValue)) {
            if (isset($defaultValue['start'])) {
                $range['start'] = $defaultValue['start'];
            }

            if (isset($defaultValue['end'])) {
                $range['end'] = $defaultValue['end'];
            }
        } else {
            $range['start'] = $defaultValue;
        }

        return FilterBag::record('number', $range);
    }

    public function isActive(mixed $value, mixed $op = null): bool
    {
        if (is_array($value)) {
            return filled($value['start'] ?? null) || filled($value['end'] ?? null);
        }

        return filled($value);
    }

    public function acceptsArray(bool $isList): bool
    {
        return true;
    }

    public function builder(Context $component, FilterBase|array|null $definition = null): Number
    {
        return new Number($component, $definition);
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
        $this->builder($component, $definition)->builder($query, $sqlField, FilterValue::numberRange($value));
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
        return $this->builder($component, $definition)->collection($collection, $sqlField, FilterValue::numberRange($value));
    }

    /**
     * @return array{start?: string, end?: string, startExclusive?: true, endExclusive?: true}|null
     */
    public function powerSearchAtom(string $operator, string $value): ?array
    {
        if (! is_numeric($value)) {
            return null;
        }

        return match ($operator) {
            '>' => ['start' => $value, 'startExclusive' => true],
            '>=' => ['start' => $value],
            '<' => ['end' => $value, 'endExclusive' => true],
            '<=' => ['end' => $value],
            default => ['start' => $value, 'end' => $value],
        };
    }

    public function supportsPowerSearchComparison(): bool
    {
        return true;
    }
}
