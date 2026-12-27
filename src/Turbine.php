<?php

namespace PowerComponents\Turbine;

use Closure;
use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model};
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Pagination\{AbstractCursorPaginator, AbstractPaginator};
use Illuminate\Pipeline\Pipeline;
use PowerComponents\Turbine\Components\Filters\FilterBase;
use PowerComponents\Turbine\Components\SetUp\{Cache, Detail, Exportable, FilterBuilder, Footer, Header, Responsive};
use PowerComponents\Turbine\Contracts\{Context, DataSourceProcessor};
use PowerComponents\Turbine\DataSource\DataSourceManager;
use PowerComponents\Turbine\DataSource\Processors\Database\Pipelines\{ColumnRawQueries, Filters, SoftDeletes, TransformQuery};
use PowerComponents\Turbine\DataSource\Support\{Selection, Sql};
use PowerComponents\Turbine\Response\GridResponse;
use PowerComponents\Turbine\Support\FilterBag;
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};

/**
 * Fluent entry point for the Turbine engine.
 *
 * You describe the grid once in PHP — datasource, fields, columns, filters and
 * (optionally) row actions — feed it the request state, and get back the JSON
 * envelope. Search, filtering, sorting and pagination run in the core engine.
 *
 * ```php
 * return Turbine::make()
 *     ->datasource(fn () => User::query())
 *     ->fields((new Fields())->add('id')->add('name')->add('email'))
 *     ->columns([
 *         Column::make('Name', 'name')->searchable()->sortable(),
 *         Column::make('Email', 'email')->searchable(),
 *     ])
 *     ->filters([new FilterInputText('name')])
 *     ->tableName('users')
 *     ->perPage(15)
 *     ->fromRequest($request)
 *     ->toResponse();
 * ```
 */
final class Turbine
{
    private ?Closure $datasourceResolver = null;

    private ?Fields $fields = null;

    /** @var array<int, mixed>|Closure(): array<int, mixed> */
    private array|Closure $columns = [];

    /** @var array<int, FilterBase> */
    private array $filters = [];

    private ?Closure $actionsResolver = null;

    private ?Closure $actionRulesResolver = null;

    private ?Closure $rowUrlResolver = null;

    /** @var array<int, mixed> */
    private array $bulkActions = [];

    private ?Closure $transformQueryResolver = null;

    /** @var array<string, list<string>|string> */
    private array $relationSearch = [];

    /** @var array<string, string> */
    private array $searchMorphs = [];

    private string $primaryKey = 'id';

    private string $tableName = '';

    private string $sortField = 'id';

    private string $sortDirection = 'asc';

    private int $perPage = 15;

    private string $pageName = 'page';

    /** @var array<string, mixed> */
    private array $requestState = [];

    /** @var array<int, object> */
    private array $setUp = [];

    public static function make(): self
    {
        return new self();
    }

    /** @param class-string<DataSourceProcessor> $processorClass */
    public static function registerDataSource(string $processorClass, bool $prepend = true): void
    {
        app(DataSourceManager::class)->register($processorClass, $prepend);
    }

    public static function applyFilters(Context $context, mixed $query): mixed
    {
        return app(Pipeline::class)->send($query)->through([new Filters($context)])->thenReturn();
    }

    public static function applySoftDeletes(Context $context, mixed $query): mixed
    {
        return app(Pipeline::class)->send($query)->through([new SoftDeletes($context)])->thenReturn();
    }

    public static function applyColumnRawQueries(Context $context, mixed $query): mixed
    {
        return app(Pipeline::class)->send($query)->through([new ColumnRawQueries($context)])->thenReturn();
    }

    public static function applyTransformQuery(Context $context, mixed $query): mixed
    {
        return app(Pipeline::class)->send($query)->through([new TransformQuery($context)])->thenReturn();
    }

    public static function sanitizeSortDirection(?string $direction): string
    {
        return Sql::sanitizeSortDirection($direction);
    }

    public static function sortStringAsNumber(string $field): string
    {
        return Sql::sortStringAsNumber($field);
    }

    public static function filterBagKey(string $column, ?string $field = null): string
    {
        return FilterBag::bagKey($column, $field);
    }

    public static function normalizeFilterType(string $type): string
    {
        return FilterBag::normalizeType($type);
    }

    /**
     * @phpstan-assert-if-true array<string, mixed> $record
     */
    public static function isFilterRecord(mixed $record): bool
    {
        return FilterBag::isRecord($record);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    public static function isFilterActive(array $record): bool
    {
        return FilterBag::isActive($record);
    }

    public static function isValuelessFilterOperator(mixed $operator): bool
    {
        return FilterBag::isValuelessOperator($operator);
    }

    public static function filterMatchesField(mixed $filter, string $field): bool
    {
        return FilterBag::matchesDefinition($filter, $field);
    }

    public static function header(): Header
    {
        return new Header();
    }

    public static function footer(): Footer
    {
        return new Footer();
    }

    public static function detail(): Detail
    {
        return new Detail();
    }

    public static function exportable(string $fileName = 'export'): Exportable
    {
        return new Exportable($fileName);
    }

    public static function cache(): Cache
    {
        return new Cache();
    }

    public static function filterBuilder(): FilterBuilder
    {
        return new FilterBuilder();
    }

    public static function responsive(): Responsive
    {
        return new Responsive();
    }

    public function datasource(Closure $resolver): self
    {
        $this->datasourceResolver = $resolver;

        return $this;
    }

    public function fields(Fields $fields): self
    {
        $this->fields = $fields;

        return $this;
    }

    /** @param  array<int, mixed>|Closure(): array<int, mixed>  $columns */
    public function columns(array|Closure $columns): self
    {
        $this->columns = $columns;

        return $this;
    }

    /** @param  array<int, FilterBase>  $filters */
    public function filters(array $filters): self
    {
        $this->filters = $filters;

        return $this;
    }

    /** @param  Closure(object): array<int, mixed>  $resolver */
    public function actions(Closure $resolver): self
    {
        $this->actionsResolver = $resolver;

        return $this;
    }

    /** @param  Closure(object): array<int, mixed>  $resolver */
    public function actionRules(Closure $resolver): self
    {
        $this->actionRulesResolver = $resolver;

        return $this;
    }

    /**
     * The address each row opens, or null for a row without one. Only `http`, `https` and relative addresses are sent.
     *
     * @param  Closure(object): ?string  $resolver
     */
    public function rowUrl(Closure $resolver): self
    {
        $this->rowUrlResolver = $resolver;

        return $this;
    }

    /**
     * Buttons for the rows the user selects. They belong to no row, so a `can()` closure gets no argument.
     *
     * @param  array<int, mixed>  $bulkActions
     */
    public function bulkActions(array $bulkActions): self
    {
        $this->bulkActions = $bulkActions;

        return $this;
    }

    /** @param  Closure(mixed): mixed  $resolver */
    public function transformQuery(Closure $resolver): self
    {
        $this->transformQueryResolver = $resolver;

        return $this;
    }

    /** @param  array<string, list<string>|string>  $relationSearch */
    public function relationSearch(array $relationSearch): self
    {
        $this->relationSearch = $relationSearch;

        return $this;
    }

    /** @param  array<string, string>  $searchMorphs */
    public function searchMorphs(array $searchMorphs): self
    {
        $this->searchMorphs = $searchMorphs;

        return $this;
    }

    public function primaryKey(string $primaryKey): self
    {
        $this->primaryKey = $primaryKey;

        return $this;
    }

    public function tableName(string $tableName): self
    {
        $this->tableName = $tableName;

        return $this;
    }

    /** The order until the user picks another. As with any sort, a column has to be declared for the field; it may be hidden. */
    public function defaultSort(string $field, string $direction = 'asc'): self
    {
        $this->sortField = $field;
        $this->sortDirection = Sql::sanitizeSortDirection($direction);

        return $this;
    }

    /**
     * Rows per page. The client may ask for another size (`perPage` in the
     * request) only among the values declared in Footer::showPerPage().
     */
    public function perPage(int $perPage): self
    {
        $this->perPage = $perPage;

        return $this;
    }

    public function pageName(string $pageName): self
    {
        $this->pageName = $pageName;

        return $this;
    }

    /** @param  array<int, object>  $setUp */
    public function setUp(array $setUp): self
    {
        $this->setUp = $setUp;

        return $this;
    }

    public function fromRequest(Request $request, string $key = 'turbine'): self
    {
        $this->requestState = State::requestPayload($request, $key);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function state(array $state): self
    {
        $this->requestState = $state;

        return $this;
    }

    public function context(): ArrayGridContext
    {
        if ($this->datasourceResolver === null) {
            throw new \LogicException('Turbine requires a datasource(). Call ->datasource(fn () => Model::query()).');
        }

        return new ArrayGridContext(
            state: $this->buildState(),
            datasourceResolver: $this->datasourceResolver,
            fields: $this->fields ?? new Fields(),
            columns: $this->columns,
            filters: $this->filters,
            transformQueryResolver: $this->transformQueryResolver,
            relationSearch: $this->relationSearch,
            searchMorphs: $this->searchMorphs,
            actionsResolver: $this->actionsResolver,
            actionRulesResolver: $this->actionRulesResolver,
            bulkActions: $this->bulkActions,
            rowUrlResolver: $this->rowUrlResolver,
        );
    }

    public function envelope(): GridResponse
    {
        return Response::make($this->context())->envelope();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->envelope()->all();
    }

    public function toResponse(): JsonResponse
    {
        return Response::make($this->context())->toResponse();
    }

    /**
     * @return AbstractPaginator<int|string, array<string, mixed>>|AbstractCursorPaginator<int|string, array<string, mixed>>
     */
    public function toPaginator(): AbstractPaginator|AbstractCursorPaginator
    {
        return Response::make($this->context())->toPaginator();
    }

    /**
     * The rows the user selected, for a bulk action: `->fromRequest($request)->selectedQuery()->delete()`.
     *
     * The request sends their keys in `selected`. `['*']` is every row the search and the filters match, and
     * `['*', 3]` the same without row 3. Rows outside the datasource, or whose checkbox a rule hides or
     * disables, are left out. Whether the user may run the action is still yours to check.
     *
     * @return EloquentBuilder<Model>|QueryBuilder
     */
    public function selectedQuery(): EloquentBuilder|QueryBuilder
    {
        $keys = array_values((array) ($this->requestState['selected'] ?? []));

        if (($keys[0] ?? null) === '*') {
            return Selection::query($this->context(), array_slice($keys, 1), except: true);
        }

        // Rows picked one by one stay selected while the user searches for others.
        return Selection::query((clone $this)->state([])->context(), $keys, except: false);
    }

    private function buildState(): State
    {
        // The default direction belongs to the default field: a request that names another field does not get it.
        $defaultSort = isset($this->requestState['sortField'])
            ? []
            : ['sortField' => $this->sortField, 'sortDirection' => $this->sortDirection];

        return State::fromArray(array_merge($defaultSort, $this->requestState, [
           'primaryKey' => $this->primaryKey,
           'primaryKeyAlias' => null,
           'columns' => [],
           'tableName' => $this->tableName,
           'setUp' => $this->buildSetUp(),
        ]));
    }

    /** @return array<string, mixed> */
    private function buildSetUp(): array
    {
        $setUp = [];

        foreach ($this->setUp as $component) {
            $name = data_get($component, 'name');

            if (is_string($name)) {
                $setUp[$name] = $component;
            }
        }

        $footer = (array) ($setUp['footer'] ?? []);

        // `page` is what a Footer carries when nobody named it, so it must not replace pageName().
        if (($footer['pageName'] ?? 'page') === 'page') {
            $footer['pageName'] = $this->pageName;
        }

        $setUp['footer'] = array_merge(
            ['perPage' => $this->perPage],
            $footer
        );

        $requested = filter_var($this->requestState['perPage'] ?? null, FILTER_VALIDATE_INT);

        if ($requested !== false && in_array($requested, (array) ($setUp['footer']['perPageValues'] ?? []), true)) {
            $setUp['footer']['perPage'] = $requested;
        }

        return $setUp;
    }
}
