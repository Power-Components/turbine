<?php

namespace PowerComponents\Turbine\Components\Filters;

use PowerComponents\Turbine\Support\{FilterBag, FilterTypes};

class FilterManager
{
    public function multiSelect(string $column, ?string $field = null): FilterMultiSelect
    {
        return new FilterMultiSelect($column, $field);
    }

    public function multiSelectAsync(string $column, ?string $field = null): FilterMultiSelectAsync
    {
        return new FilterMultiSelectAsync($column, $field);
    }

    public function inputText(string $column, ?string $field = null): FilterInputText
    {
        return new FilterInputText($column, $field);
    }

    public function select(string $column, ?string $field = null): FilterSelect
    {
        return new FilterSelect($column, $field);
    }

    public function enumSelect(string $column, ?string $field = null): FilterEnumSelect
    {
        return new FilterEnumSelect($column, $field);
    }

    public function number(string $column, ?string $field = null): FilterNumber
    {
        return new FilterNumber($column, $field);
    }

    public function dynamic(string $column, ?string $field = null): FilterDynamic
    {
        return new FilterDynamic($column, $field);
    }

    public function datepicker(string $column, ?string $field = null): FilterDatePicker
    {
        return new FilterDatePicker($column, $field);
    }

    public function datetimepicker(string $column, ?string $field = null): FilterDateTimePicker
    {
        return new FilterDateTimePicker($column, $field);
    }

    public function boolean(string $column, ?string $field = null): FilterBoolean
    {
        return new FilterBoolean($column, $field);
    }

    /**
     * @param  list<FilterBase>  $declaredFilters
     * @param  array<string, mixed>  $filters
     */
    public function applyDefaults(
        array $declaredFilters,
        array &$filters
    ): bool {
        $applied = false;

        foreach ($declaredFilters as $filter) {
            if (blank($filter->defaultValue) || blank($filter->field)) {
                continue;
            }

            $field = (string) $filter->field;
            $bagKey = FilterBag::bagKey($filter->column, $field);
            $key = is_string(data_get($filter, 'key')) ? (string) data_get($filter, 'key') : '';
            $filterType = FilterTypes::for($key);

            if ($filterType === null) {
                continue;
            }

            $current = $filters[$bagKey] ?? null;
            $filters[$bagKey] = $filterType->normalizeDefault(
                $filter->defaultValue,
                is_array($current) ? $current : null,
            );
            $applied = true;
        }

        return $applied;
    }
}
