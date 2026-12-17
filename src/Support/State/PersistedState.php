<?php

namespace PowerComponents\Turbine\Support\State;

use PowerComponents\Turbine\DataSource\Support\Sql;

final readonly class PersistedState
{
    /**
     * @param  array<string, mixed>  $columns
     * @param  list<string>  $columnOrder
     * @param  array<string, mixed>  $columnWidths
     * @param  array<string, mixed>  $filters
     * @param  list<array{field: string, label: string}>  $enabledFilters
     * @param  array<string, mixed>  $filterBuilder
     * @param  array<string, string>  $sortArray
     */
    public function __construct(
        public bool $hasColumns = false,
        public array $columns = [],
        public array $columnOrder = [],
        public array $columnWidths = [],
        public bool $hasFilters = false,
        public array $filters = [],
        public array $enabledFilters = [],
        public bool $hasFilterBuilder = false,
        public array $filterBuilder = [],
        public bool $hasSorting = false,
        public string $sortField = '',
        public string $sortDirection = 'asc',
        public array $sortArray = [],
        public bool $multiSort = false,
    ) {}

    /**
     * @param  list<string>  $persistItems
     * @param  array<int, mixed>  $columns
     * @param  array<string, mixed>  $filters
     * @param  list<array<string, mixed>>  $enabledFilters
     * @param  array<string, mixed>  $filterBuilder
     * @param  array<string, string>  $sortArray
     * @param  list<string>  $columnOrder
     * @param  array<string, mixed>  $columnWidths
     */
    public static function serializePayload(
        array $persistItems,
        string $tableItem,
        array $columns,
        array $filters,
        array $enabledFilters,
        array $filterBuilder,
        ?string $sortField,
        ?string $sortDirection,
        array $sortArray,
        bool $multiSort,
        bool $persistFilterBuilder = false,
        array $columnOrder = [],
        array $columnWidths = [],
    ): string {
        $state = [];

        if (in_array('columns', $persistItems) || $tableItem === 'columns') {
            $state['columns'] = collect($columns)
                ->map(fn ($column) => (object) $column)
                ->mapWithKeys(function ($column) {
                    $field = data_get($column, 'field');
                    $key = is_scalar($field) ? (string) $field : '';

                    return [$key => data_get($column, 'hidden')];
                })
                ->all();

            if ($columnOrder !== []) {
                $state['columnOrder'] = $columnOrder;
            }

            if ($columnWidths !== []) {
                $state['columnWidths'] = $columnWidths;
            }
        }

        $persistFilters = in_array('filters', $persistItems) || $tableItem === 'filters';

        if ($persistFilters) {
            $state['filters'] = $filters;
        }

        if (($persistFilters || $persistFilterBuilder) && ! empty($filterBuilder['rows'] ?? [])) {
            $state['filterBuilder'] = $filterBuilder;
        }

        if (in_array('sorting', $persistItems) || $tableItem === 'sorting') {
            $state['sortField'] = $sortField;
            $state['sortDirection'] = $sortDirection;
            $state['sortArray'] = $sortArray;
            $state['multiSort'] = $multiSort;
        }

        return strval(json_encode($state));
    }

    /**
     * Validate and normalize a decoded persisted-state payload into typed properties.
     *
     * @param  array<string, mixed>  $state
     */
    public static function fromArray(array $state): self
    {
        $hasColumns = array_key_exists('columns', $state) && is_array($state['columns']);
        $columns = $hasColumns ? self::stringKeyedMap($state['columns']) : [];
        $columnOrder = ($hasColumns && isset($state['columnOrder']) && is_array($state['columnOrder']))
            ? self::stringList($state['columnOrder'])
            : [];
        $columnWidths = ($hasColumns && isset($state['columnWidths']) && is_array($state['columnWidths']))
            ? self::stringKeyedMap($state['columnWidths'])
            : [];

        $hasFilters = isset($state['filters']) && is_array($state['filters']);
        $filters = $hasFilters ? self::stringKeyedMap($state['filters']) : [];
        $enabledFilters = ($hasFilters && isset($state['enabledFilters']) && is_array($state['enabledFilters']))
            ? self::normalizeEnabledFilters($state['enabledFilters'])
            : [];

        $hasFilterBuilder = array_key_exists('filterBuilder', $state) && is_array($state['filterBuilder']);
        $filterBuilder = $hasFilterBuilder ? self::stringKeyedMap($state['filterBuilder']) : [];

        $hasSorting = array_key_exists('sortField', $state);
        $rawSortField = $state['sortField'] ?? '';
        $sortField = is_string($rawSortField) ? $rawSortField : '';
        $rawSortDirection = $state['sortDirection'] ?? null;
        $sortDirection = Sql::sanitizeSortDirection(is_string($rawSortDirection) ? $rawSortDirection : null);
        $sortArray = (isset($state['sortArray']) && is_array($state['sortArray']))
            ? self::stringMap($state['sortArray'])
            : [];
        $multiSort = is_bool($state['multiSort'] ?? null) ? $state['multiSort'] : false;

        return new self(
            hasColumns: $hasColumns,
            columns: $columns,
            columnOrder: $columnOrder,
            columnWidths: $columnWidths,
            hasFilters: $hasFilters,
            filters: $filters,
            enabledFilters: $enabledFilters,
            hasFilterBuilder: $hasFilterBuilder,
            filterBuilder: $filterBuilder,
            hasSorting: $hasSorting,
            sortField: $sortField,
            sortDirection: $sortDirection,
            sortArray: $sortArray,
            multiSort: $multiSort,
        );
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private static function stringKeyedMap(array $input): array
    {
        $out = [];

        /** @var mixed $value */
        foreach ($input as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return list<string>
     */
    private static function stringList(array $input): array
    {
        $out = [];

        /** @var mixed $item */
        foreach ($input as $item) {
            if (is_string($item) && $item !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, string>
     */
    private static function stringMap(array $input): array
    {
        $out = [];

        /** @var mixed $value */
        foreach ($input as $key => $value) {
            if (is_string($value)) {
                $out[(string) $key] = $value;
            }
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return list<array{field: string, label: string}>
     */
    private static function normalizeEnabledFilters(array $input): array
    {
        $out = [];

        /** @var mixed $pill */
        foreach ($input as $pill) {
            if (! is_array($pill)) {
                continue;
            }

            $field = $pill['field'] ?? null;
            $label = $pill['label'] ?? null;

            if (! is_string($field) || $field === '' || ! is_string($label) || $label === '') {
                continue;
            }

            $out[] = [
                'field' => $field,
                'label' => $label,
            ];
        }

        return $out;
    }
}
