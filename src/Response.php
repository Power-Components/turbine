<?php

namespace PowerComponents\Turbine;

use BackedEnum;
use Closure;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\{AbstractCursorPaginator, AbstractPaginator, LengthAwarePaginator};
use Illuminate\Support\{Arr, Collection};
use PowerComponents\Turbine\Components\Filters\{FilterBase, FilterBoolean, FilterEnumSelect, FilterInputText, FilterNumber};
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\ProcessDataSource;
use PowerComponents\Turbine\Response\{ColumnSchema, FilterSchema, GridResponse, MetaResponse, PaginationResponse, SortResponse};
use PowerComponents\Turbine\Support\Actions\ActionsResolver;
use PowerComponents\Turbine\Support\{ColumnDefinition, FilterBag, PowerSearch};

final readonly class Response
{
    public function __construct(private Context $context) {}

    public static function make(Context $context): self
    {
        return new self($context);
    }

    /**
     * @throws \Throwable
     */
    public function envelope(?ActionsResolver $actionsResolver = null): GridResponse
    {
        $results = ProcessDataSource::make($this->context)->get()['results'];

        $items = $this->items($results);
        $primaryKey = $this->context->state()->primaryKey;
        $actionsResolver ??= new ActionsResolver($this->context);

        $data = [];
        $actions = [];
        $rowUrls = [];
        $bulkActions = $actionsResolver->forSelection();
        $unselectable = null;

        foreach ($items as $item) {
            $row = is_object($item) ? $item : (object) $item;
            $data[] = $this->rowToArray($row);

            $resolved = $actionsResolver->forRow($row);
            $key = data_get($row, $primaryKey);

            if ($resolved !== [] && is_scalar($key)) {
                $actions[(string) $key] = $resolved;
            }

            $rowUrl = $this->rowUrl($row);

            if ($rowUrl !== null && is_scalar($key)) {
                $rowUrls[(string) $key] = $rowUrl;
            }

            $selectable = $bulkActions !== [] ? $actionsResolver->canSelect($row) : null;

            if ($selectable !== null) {
                $unselectable ??= [];

                if (! $selectable && (is_int($key) || is_string($key))) {
                    $unselectable[] = $key;
                }
            }
        }

        $filters = $this->filtersSchema();

        return new GridResponse(
            data: $data,
            meta: $this->meta($results),
            columns: $this->columnsSchema(),
            filters: $filters !== [] ? $filters : null,
            actions: $actions !== [] ? $actions : null,
            bulkActions: $bulkActions !== [] ? $bulkActions : null,
            unselectable: $unselectable,
            rowUrls: $rowUrls !== [] ? $rowUrls : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(?ActionsResolver $actionsResolver = null): array
    {
        return $this->envelope($actionsResolver)->all();
    }

    public function toResponse(?ActionsResolver $actionsResolver = null): JsonResponse
    {
        return new JsonResponse($this->envelope($actionsResolver));
    }

    /**
     * @return AbstractPaginator<int|string, array<string, mixed>>|AbstractCursorPaginator<int|string, array<string, mixed>>
     */
    public function toPaginator(): AbstractPaginator|AbstractCursorPaginator
    {
        $results = ProcessDataSource::make($this->context)->get()['results'];

        $paginator = $results instanceof AbstractPaginator || $results instanceof AbstractCursorPaginator
            ? $results
            : $this->wrapInPaginator($this->items($results));

        return $paginator->through(
            fn (mixed $item): array => $this->rowToArray(is_object($item) ? $item : (object) $item)
        );
    }

    /**
     * @param  Collection<int, mixed>  $items
     * @return AbstractPaginator<int, mixed>
     */
    private function wrapInPaginator(Collection $items): AbstractPaginator
    {
        return new LengthAwarePaginator($items, $items->count(), max($items->count(), 1), 1);
    }

    /**
     * @return Collection<int, mixed>
     */
    private function items(mixed $results): Collection
    {
        if ($results instanceof AbstractPaginator || $results instanceof AbstractCursorPaginator) {
            /** @var Collection<int, mixed> $collection */
            $collection = $results->getCollection();

            return $collection;
        }

        if ($results instanceof Collection) {
            return $results;
        }

        $value = $results instanceof Arrayable ? $results->toArray() : $results;

        return collect(is_iterable($value) ? $value : []);
    }

    private function asString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Clients navigate to it, and the address may hold what a user typed: `javascript:` would run it. Browsers
     * ignore spaces and control characters in the scheme, and parse_url() fails on `javascript:///`.
     */
    private function rowUrl(object $row): ?string
    {
        $url = method_exists($this->context, 'rowUrl') ? $this->context->rowUrl($row) : null;

        if (! is_string($url) || $url === '') {
            return null;
        }

        $hasScheme = preg_match('/^([a-z][a-z0-9+.-]*):/i', (string) preg_replace('/[\x00-\x20]+/', '', $url), $scheme);

        return ! $hasScheme || in_array(strtolower($scheme[1]), ['http', 'https'], true) ? $url : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function rowToArray(object $row): array
    {
        $data = $row instanceof Model ? $row->toArray() : (array) $row;

        foreach (array_keys($data) as $key) {
            if (str_starts_with((string) $key, '__turbine')) {
                unset($data[$key]);
            }
        }

        $allowed = $this->allowedOutputFields();

        if ($allowed === null) {
            return $data;
        }

        $out = array_intersect_key($data, $allowed);
        $missing = new \stdClass();

        // A dotted column ("author.name") exposes only that nested path, never
        // the whole related record it lives in.
        foreach (array_keys($allowed) as $path) {
            if (! str_contains($path, '.') || array_key_exists($path, $data)) {
                continue;
            }

            $value = data_get($data, $path, $missing);

            if ($value !== $missing) {
                Arr::set($out, $path, $value);
            }
        }

        return $out;
    }

    /**
     * @return array<string, bool>|null
     */
    private function allowedOutputFields(): ?array
    {
        if (! $this->context->hasResolvedColumns()) {
            return null;
        }

        $state = $this->context->state();
        $allowed = [$state->primaryKey => true];

        if (is_string($state->primaryKeyAlias) && $state->primaryKeyAlias !== '') {
            $allowed[$state->primaryKeyAlias] = true;
        }

        foreach (array_keys($this->context->fields()->fields) as $fieldKey) {
            if (is_string($fieldKey) && $fieldKey !== '') {
                $allowed[$fieldKey] = true;
            }
        }

        foreach (ColumnDefinition::fromList($this->context->declaredColumns()) as $column) {
            foreach ([$column->dataField, $column->field] as $value) {
                if ($value !== '') {
                    $allowed[$value] = true;
                }
            }
        }

        return $allowed;
    }

    private function meta(mixed $results): MetaResponse
    {
        $state = $this->context->state();

        $pagination = new PaginationResponse(
            currentPage: 1,
            perPage: 1,
        );

        if ($results instanceof AbstractPaginator) {
            $pagination = new PaginationResponse(
                currentPage: $results->currentPage(),
                perPage: $results->perPage(),
                from: $results->firstItem(),
                to: $results->lastItem(),
                total: $results instanceof LengthAwarePaginator ? $results->total() : null,
                lastPage: $results instanceof LengthAwarePaginator ? $results->lastPage() : null,
            );
        }

        if ($results instanceof AbstractCursorPaginator) {
            $pagination = new PaginationResponse(
                currentPage: null,
                perPage: $results->perPage(),
                nextCursor: $results->nextCursor()?->encode(),
                prevCursor: $results->previousCursor()?->encode(),
            );
        }

        return new MetaResponse(
            pagination: $pagination,
            sort: new SortResponse(
                field: $state->sortField,
                direction: $state->sortDirection,
                multiSort: $state->multiSort,
                sortArray: $state->sortArray,
            ),
            search: $state->search,
            filters: $state->filters,
            filterBuilder: $state->filterBuilder,
            setup: $this->setup(),
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function setup(): array
    {
        $out = [];

        /** @var mixed $config */
        foreach ($this->context->state()->setUp as $name => $config) {
            $out[(string) $name] = match (true) {
                is_object($config) => get_object_vars($config),
                is_array($config) => $config,
                default => [],
            };
        }

        return $out;
    }

    /**
     * @return list<ColumnSchema>
     */
    private function columnsSchema(): array
    {
        if (! $this->context->hasResolvedColumns()) {
            return [];
        }

        $schema = [];

        foreach (ColumnDefinition::fromList($this->context->declaredColumns()) as $column) {
            if ($column->isAction) {
                continue;
            }

            // `field` is the key of the cell in each row; `dataField` is the SQL name behind it.
            $field = $column->field ?: $column->dataField;

            if ($field === '') {
                continue;
            }

            $schema[] = new ColumnSchema(
                field: $field,
                title: $column->title,
                sortable: $column->sortable,
                searchable: $column->searchable,
                hidden: $column->hidden,
                sticky: in_array($column->sticky, ['left', 'right'], true) ? $column->sticky : null,
                align: $column->align,
                type: $column->type,
            );
        }

        return $schema;
    }

    /**
     * @return list<FilterSchema>
     */
    private function filtersSchema(): array
    {
        $schema = [];

        foreach ($this->context->declaredFilters() as $filter) {
            $field = $this->asString(data_get($filter, 'field') ?: data_get($filter, 'column'));

            if ($field === '') {
                continue;
            }

            $column = $this->filterColumn($filter);

            $schema[] = new FilterSchema(
                key: $this->asString(data_get($filter, 'key')),
                field: $field,
                column: $this->asString(data_get($filter, 'column')),
                title: $column->title ?? '',
                searchKey: is_string($filter->searchKey) ? $filter->searchKey : null,
                searchExamples: is_string($filter->searchKey) ? PowerSearch::examples($filter) : [],
                options: $this->filterOptions($filter),
                operators: $filter instanceof FilterInputText ? $this->filterOperators($filter) : null,
                placeholder: match (true) {
                    $filter instanceof FilterInputText => $filter->placeholder ?: $column?->placeholder ?: null,
                    $filter instanceof FilterNumber => $filter->placeholder ?: null,
                    default => null,
                },
            );
        }

        return $schema;
    }

    private function filterColumn(FilterBase $filter): ?ColumnDefinition
    {
        if (! $this->context->hasResolvedColumns()) {
            return null;
        }

        $columns = ColumnDefinition::fromList($this->context->declaredColumns());

        // A filter is declared for a column first; its own field is the SQL name, often another column's.
        foreach (array_filter([$filter->column, $filter->field]) as $name) {
            foreach ($columns as $column) {
                if (in_array($name, [$column->field, $column->dataField], true)) {
                    return $column;
                }
            }
        }

        return null;
    }

    /**
     * Only what the server applies: anything else in the request falls back to `contains`.
     *
     * @return list<string>
     */
    private function filterOperators(FilterInputText $filter): array
    {
        $known = FilterInputText::getInputTextOperators();

        return array_values($filter->operators === [] ? $known : array_intersect($filter->operators, $known));
    }

    /**
     * Only the value and the label leave the server: a data source is often a
     * list of whole records.
     *
     * @return list<array{value: bool|float|int|string, label: string}>|null
     */
    private function filterOptions(FilterBase $filter): ?array
    {
        if ($filter instanceof FilterBoolean) {
            return [
                ['value' => 'true', 'label' => $filter->trueLabel],
                ['value' => 'false', 'label' => $filter->falseLabel],
            ];
        }

        if (data_get($filter, 'dataSource') === null) {
            return null;
        }

        if ($filter instanceof FilterEnumSelect) {
            $filter = (clone $filter)->execute();
        }

        $source = data_get($filter, 'dataSource');

        if ($source instanceof Closure) {
            $source = $source($this->dependsValues((array) data_get($filter, 'depends')));
        }

        $valuePath = $this->asString(data_get($filter, 'optionValue'));
        $labelPath = $this->asString(data_get($filter, 'optionLabel'));
        $options = [];

        foreach ($this->ungrouped(is_iterable($source) ? $source : []) as $option) {
            $value = is_scalar($option) ? $option : data_get($option, $valuePath);
            $value = $value instanceof BackedEnum ? $value->value : $value;

            if (! is_scalar($value)) {
                continue;
            }

            $label = is_scalar($option) ? $option : data_get($option, $labelPath);

            $options[] = [
                'value' => $value,
                'label' => $this->asString($label instanceof BackedEnum ? $label->value : $label),
            ];
        }

        return $options;
    }

    /**
     * shortcut: groups (`['label' => ..., 'options' => [...]]`) come out as one flat list, add
     * the group label to each option when a client renders headings.
     *
     * @param  iterable<mixed>  $options
     * @return iterable<mixed>
     */
    private function ungrouped(iterable $options): iterable
    {
        foreach ($options as $option) {
            $group = is_array($option) ? ($option['options'] ?? null) : null;

            if (is_iterable($group)) {
                yield from $group;
            } else {
                yield $option;
            }
        }
    }

    /**
     * Current values of the filters another one depends on, keyed by field.
     *
     * @param  array<array-key, mixed>  $depends
     * @return array<string, mixed>
     */
    private function dependsValues(array $depends): array
    {
        $values = [];

        foreach ($depends as $field) {
            if (! is_string($field)) {
                continue;
            }

            $record = $this->context->state()->filters[$field] ?? null;
            $definition = Arr::first(
                $this->context->declaredFilters(),
                fn (FilterBase $filter): bool => FilterBag::matchesDefinition($filter, $field),
            );

            // The value comes from the request: only the shape its own filter accepts reaches the closure.
            $values[$field] = $definition !== null && FilterBag::isRecord($record)
                ? FilterBag::forDefinition($definition, $record)['value'] ?? null
                : null;
        }

        return $values;
    }
}
