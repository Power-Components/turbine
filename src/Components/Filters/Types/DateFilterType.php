<?php

namespace PowerComponents\Turbine\Components\Filters\Types;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\{Carbon, Collection};
use PowerComponents\Turbine\Components\Filters\FilterBase;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Builders\{BuilderBase, DatePicker};
use PowerComponents\Turbine\Support\{FilterBag, FilterValue};
use Throwable;

readonly class DateFilterType implements FilterType
{
    private const string DATE_MIN = '0000-01-01 00:00:00';

    private const string DATE_MAX = '9999-12-31 23:59:59';

    public function key(): string
    {
        return 'date';
    }

    public function normalizeDefault(mixed $defaultValue, ?array $currentRecord = null): array
    {
        $type = $this->key();

        if (is_array($defaultValue)) {
            return FilterBag::record($type, [
                'start' => $defaultValue['start'] ?? '',
                'end' => $defaultValue['end'] ?? '',
                'formatted' => $defaultValue['formatted'] ?? '',
            ]);
        }

        return FilterBag::record($type, $defaultValue);
    }

    public function isActive(mixed $value, mixed $op = null): bool
    {
        if (is_array($value)) {
            return filled($value['formatted'] ?? null)
                || filled($value['start'] ?? null)
                || filled($value['end'] ?? null);
        }

        return filled($value);
    }

    public function acceptsArray(bool $isList): bool
    {
        return true;
    }

    public function builder(Context $component, FilterBase|array|null $definition = null): BuilderBase
    {
        return new DatePicker($component, $definition);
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
        $this->builder($component, $definition)->builder($query, $sqlField, FilterValue::dateRange($value));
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
        return $this->builder($component, $definition)->collection($collection, $sqlField, FilterValue::dateRange($value));
    }

    public function powerSearchAtom(string $operator, string $value): array|string|null
    {
        $start = self::parseMoment($value, startOfDay: true);
        $end = self::parseMoment($value, startOfDay: false);

        if ($start === null || $end === null) {
            return null;
        }

        $shift = fn (string $moment, int $seconds): string => Carbon::parse($moment)->addSeconds($seconds)->format('Y-m-d H:i:s');

        return match ($operator) {
            '>' => ['start' => $shift($end, 1), 'end' => self::DATE_MAX],
            '>=' => ['start' => $start, 'end' => self::DATE_MAX],
            '<' => ['start' => self::DATE_MIN, 'end' => $shift($start, -1)],
            '<=' => ['start' => self::DATE_MIN, 'end' => $end],
            default => ['start' => $start, 'end' => $end],
        };
    }

    public function supportsPowerSearchComparison(): bool
    {
        return true;
    }

    private static function parseMoment(string $value, bool $startOfDay): ?string
    {
        try {
            $moment = Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }

        if (preg_match('/\d{1,2}:\d{2}/', $value) !== 1) {
            $moment = $startOfDay ? $moment->startOfDay() : $moment->endOfDay();
        }

        return $moment->format('Y-m-d H:i:s');
    }
}
