<?php

namespace PowerComponents\Turbine\Support;

use Closure;
use PowerComponents\Turbine\Column;
use stdClass;

final readonly class ColumnDefinition
{
    /**
     * @param  list<array<string, mixed>>  $rawQueries
     * @param  array<string, mixed>  $properties
     * @param  array<string, mixed>  $pluginData
     * @param  array<string, Closure>  $summaryCallbacks
     */
    public function __construct(
        public string $field = '',
        public string $dataField = '',
        public string $title = '',
        public bool $searchable = false,
        public bool $sortable = false,
        public bool $enableSort = false,
        public bool $hidden = false,
        public bool $forceHidden = false,
        public ?bool $visibleInExport = null,
        public bool $isAction = false,
        public ?string $sticky = null,
        public bool $index = false,
        public array $rawQueries = [],
        public array $properties = [],
        public array $pluginData = [],
        public array $summaryCallbacks = [],
        public ?Closure $sortCallback = null,
    ) {}

    /**
     * @param  Column|stdClass|array<string, mixed>  $column
     */
    public static function from(Column|stdClass|array $column): self
    {
        if ($column instanceof Column) {
            return new self(
                field: $column->field,
                dataField: $column->dataField,
                title: $column->title,
                searchable: $column->searchable,
                sortable: $column->sortable,
                enableSort: $column->enableSort,
                hidden: $column->hidden,
                forceHidden: $column->forceHidden,
                visibleInExport: $column->visibleInExport,
                isAction: $column->isAction,
                sticky: $column->sticky,
                index: $column->index,
                rawQueries: $column->rawQueries,
                properties: $column->properties,
                pluginData: $column->pluginData,
                summaryCallbacks: $column->summaryCallbacks,
                sortCallback: $column->sortCallback,
            );
        }

        $data = $column instanceof stdClass ? get_object_vars($column) : $column;

        $visibleInExport = $data['visibleInExport'] ?? null;
        $sticky = $data['sticky'] ?? null;
        $sortCallback = $data['sortCallback'] ?? null;

        return new self(
            field: self::asString($data['field'] ?? null),
            dataField: self::asString($data['dataField'] ?? null),
            title: self::asString($data['title'] ?? null),
            searchable: (bool) ($data['searchable'] ?? false),
            sortable: (bool) ($data['sortable'] ?? false),
            enableSort: (bool) ($data['enableSort'] ?? false),
            hidden: (bool) ($data['hidden'] ?? false),
            forceHidden: (bool) ($data['forceHidden'] ?? false),
            visibleInExport: is_bool($visibleInExport) ? $visibleInExport : ($visibleInExport === null ? null : (bool) $visibleInExport),
            isAction: (bool) ($data['isAction'] ?? false),
            sticky: is_string($sticky) ? $sticky : null,
            index: (bool) ($data['index'] ?? false),
            rawQueries: self::asRawQueries($data['rawQueries'] ?? null),
            properties: self::asStringKeyedArray($data['properties'] ?? null),
            pluginData: self::asStringKeyedArray($data['pluginData'] ?? null),
            summaryCallbacks: self::asSummaryCallbacks($data['summaryCallbacks'] ?? null),
            sortCallback: $sortCallback instanceof Closure ? $sortCallback : null,
        );
    }

    public static function tryFrom(mixed $column): ?self
    {
        if ($column instanceof self) {
            return $column;
        }

        if ($column instanceof Column || $column instanceof stdClass || is_array($column)) {
            /** @var Column|stdClass|array<string, mixed> $column */
            return self::from($column);
        }

        return null;
    }

    /**
     * @param  array<int|string, mixed>  $columns
     * @return list<self>
     */
    public static function fromList(array $columns): array
    {
        $definitions = [];

        foreach ($columns as $column) {
            $definition = self::tryFrom($column);

            if ($definition !== null) {
                $definitions[] = $definition;
            }
        }

        return $definitions;
    }

    public function dataFieldOrField(): string
    {
        return $this->dataField !== '' ? $this->dataField : $this->field;
    }

    private static function asString(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * @return array<string, mixed>
     */
    private static function asStringKeyedArray(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];

        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $out[$key] = $item;
            }
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function asRawQueries(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];

        foreach ($value as $item) {
            if (is_array($item)) {
                $out[] = self::asStringKeyedArray($item);
            }
        }

        return $out;
    }

    /**
     * @return array<string, Closure>
     */
    private static function asSummaryCallbacks(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && $item instanceof Closure) {
                $out[$key] = $item;
            }
        }

        return $out;
    }
}
