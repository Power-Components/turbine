<?php

namespace PowerComponents\Turbine;

use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model};
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Pagination\{AbstractCursorPaginator, AbstractPaginator};
use PowerComponents\Turbine\Components\Filters\FilterBase;
use PowerComponents\Turbine\Contracts\{Context, GridSchema};
use PowerComponents\Turbine\Response\GridResponse;

abstract class GridDefinition implements GridSchema
{
    public string $tableName = '';

    public string $primaryKey = 'id';

    public string $sortField = 'id';

    public string $sortDirection = 'asc';

    public int $perPage = 15;

    public string $pageName = 'page';

    abstract public function datasource(): mixed;

    public function fields(): Fields
    {
        return new Fields();
    }

    /** @return array<int, mixed> */
    public function columns(): array
    {
        return [];
    }

    /** @return array<int, FilterBase> */
    public function filters(): array
    {
        return [];
    }

    /** @return array<int, mixed> */
    public function actions(object $row): array
    {
        return [];
    }

    /** @return array<int, mixed> */
    public function actionRules(object $row): array
    {
        return [];
    }

    /** @see Turbine::rowUrl() */
    public function rowUrl(object $row): ?string
    {
        return null;
    }

    /** @return array<int, mixed> */
    public function bulkActions(): array
    {
        return [];
    }

    /** @return array<string, list<string>|string> */
    public function relationSearch(): array
    {
        return [];
    }

    /** @return array<string, string> */
    public function searchMorphs(): array
    {
        return [];
    }

    public function transformQuery(mixed $query): mixed
    {
        return $query;
    }

    /** @return array<int, object> */
    public function setUp(): array
    {
        return [];
    }

    public function toTurbine(): Turbine
    {
        $turbine = Turbine::make()
            ->datasource(fn () => $this->datasource())
            ->fields($this->fields())
            ->columns(fn () => $this->columns())
            ->filters($this->filters())
            ->actions(fn (object $row) => $this->actions($row))
            ->rowUrl(fn (object $row) => $this->rowUrl($row))
            ->bulkActions($this->bulkActions())
            ->relationSearch($this->relationSearch())
            ->searchMorphs($this->searchMorphs())
            ->transformQuery(fn (mixed $query) => $this->transformQuery($query))
            ->setUp($this->setUp())
            ->tableName($this->tableName)
            ->primaryKey($this->primaryKey)
            ->defaultSort($this->sortField, $this->sortDirection)
            ->perPage($this->perPage)
            ->pageName($this->pageName);

        // Without rules, selectedQuery() does not have to read the rows to evaluate them.
        return (new \ReflectionMethod($this, 'actionRules'))->class === self::class
            ? $turbine
            : $turbine->actionRules(fn (object $row) => $this->actionRules($row));
    }

    public function envelope(Request $request): GridResponse
    {
        return $this->toTurbine()->fromRequest($request)->envelope();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->envelope($request)->all();
    }

    public function toResponse(Request $request): JsonResponse
    {
        return $this->toTurbine()->fromRequest($request)->toResponse();
    }

    /**
     * @return AbstractPaginator<int|string, array<string, mixed>>|AbstractCursorPaginator<int|string, array<string, mixed>>
     */
    public function toPaginator(Request $request): AbstractPaginator|AbstractCursorPaginator
    {
        return $this->toTurbine()->fromRequest($request)->toPaginator();
    }

    /**
     * @see Turbine::selectedQuery()
     *
     * @param  string  $key  the one given to fromRequest() for this grid
     * @return EloquentBuilder<Model>|QueryBuilder
     */
    public function selectedQuery(Request $request, string $key = 'turbine'): EloquentBuilder|QueryBuilder
    {
        return $this->toTurbine()->fromRequest($request, $key)->selectedQuery();
    }

    public function context(Request $request): Context
    {
        return $this->toTurbine()->fromRequest($request)->context();
    }
}
