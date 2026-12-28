<?php

namespace PowerComponents\Turbine\DataSource\Processors\Database\Handlers;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model, RelationNotFoundException};
use Illuminate\Database\Query\{Builder as QueryBuilder, JoinClause};
use PowerComponents\Turbine\Column;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Processors\Database\Pipelines\ColumnRawQueries;
use PowerComponents\Turbine\DataSource\Support\Sql;
use PowerComponents\Turbine\Support\{ColumnDefinition, PowerSearch, SchemaInspector};
use stdClass;
use Throwable;

/** @internal */
class SearchHandler implements SearchHandlerContract
{
    public function __construct(
        protected readonly Context $component
    ) {}

    /** @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @return EloquentBuilder<Model>|QueryBuilder */
    public function apply(EloquentBuilder|QueryBuilder $query): EloquentBuilder|QueryBuilder
    {
        $searchTerm = PowerSearch::for($this->component)->text;

        if ($searchTerm == '') {
            return $query;
        }

        $search = addcslashes(trim(strtolower($searchTerm)), '\\%_');

        if ($search === '') {
            return $query;
        }

        $hasRelationSearch = count($this->component->relationSearch()) && $query instanceof EloquentBuilder;

        $query->where(function (EloquentBuilder|QueryBuilder $subQuery) use ($query, $search, $hasRelationSearch) {
            $columnList = $hasRelationSearch && $subQuery instanceof EloquentBuilder
                ? $this->getColumnList($subQuery, $subQuery->getModel()->getTable())
                : [];

            // The `columns` property is mass-assignable and hydrated from the
            // client snapshot, so it cannot be trusted as the search surface.
            // Derive the searchable fields from the server-declared columns()
            // method instead (mirrors GlobalSearch and the FilterHandler guard).
            $searchable = collect(ColumnDefinition::fromList($this->component->declaredColumns()))
                ->filter(fn (ColumnDefinition $column): bool => $column->searchable)
                ->each(function (ColumnDefinition $column) use ($query, $subQuery, $search, $columnList, $hasRelationSearch) {
                    $field = $column->dataFieldOrField();
                    [$table, $field] = $this->splitField($query, $field);
                    $search = $this->getBeforeSearchMethod($field, $search);

                    if (blank($search)) {
                        return;
                    }

                    if (empty($table)) {
                        $this->whereContains($subQuery, $field, $search, 'or');

                        return;
                    }

                    if (isset($columnList[$field]) || ! $hasRelationSearch) {
                        $this->whereContains($subQuery, $table.'.'.$field, $search, 'or');
                    }
                });

            // Keep relation ORs in this group. On the root query they bind looser
            // than an earlier AND and skip tenant or scope constraints.
            if ($hasRelationSearch && $subQuery instanceof EloquentBuilder && $query instanceof EloquentBuilder) {
                $this->filterRelation($subQuery, $query, $search);
            }

            (new ColumnRawQueries($this->component))->apply($subQuery, fn (string $method): bool => str_starts_with($method, 'orWhere'));

            // beforeSearch() left no column to look in, so nothing matches. An empty group would match every row.
            if (($hasRelationSearch || $searchable->isNotEmpty()) && Sql::baseQuery($subQuery)->wheres === []) {
                $subQuery->whereRaw('1 = 0');
            }
        });

        return $query;
    }

    /**
     * @param  EloquentBuilder<Model>  $group
     * @param  EloquentBuilder<Model>  $root
     */
    protected function filterRelation(EloquentBuilder $group, EloquentBuilder $root, string $search): void
    {
        foreach ($this->component->relationSearch() as $table => $columns) {
            if (is_array($columns)) {
                $this->filterNestedRelation($group, $root, $table, $columns, $search);

                continue;
            }

            $this->orWhereRelationContains($group, $table, $columns, $search);
        }
    }

    /**
     * @param  EloquentBuilder<Model>  $group
     * @param  EloquentBuilder<Model>  $root
     * @param  array<string|int, mixed>  $columns
     */
    protected function filterNestedRelation(EloquentBuilder $group, EloquentBuilder $root, string $table, array $columns, string $search): void
    {
        foreach ($columns as $nestedTable => $nestedColumns) {
            if (! is_array($nestedColumns)) {
                /** @var string $nestedColumns */
                $this->orWhereRelationContains($group, $table, $nestedColumns, $search);

                continue;
            }

            /** @var string $nestedTable */
            if ($this->isRelationPath($group, "$table.$nestedTable")) {
                $this->filterNestedRelation($group, $root, "$table.$nestedTable", $nestedColumns, $search);

                continue;
            }

            /** @var JoinClause[] $joins */
            $joins = $root->getQuery()->joins ?? [];
            $tableExists = collect($joins)->pluck('table')->contains($nestedTable);

            if (! $tableExists) {
                $root->leftJoin($nestedTable, "$table.".$nestedTable.'_id', '=', "$nestedTable.id");
            }

            foreach ($nestedColumns as $nestedColumn) {
                /** @var string $nestedColumn */
                $term = $this->getBeforeSearchMethod($nestedColumn, $search);

                if (filled($term)) {
                    $this->whereContains($group, $nestedTable.'.'.$nestedColumn, $term, 'or');
                }
            }
        }
    }

    /** @param  EloquentBuilder<Model>  $group */
    private function orWhereRelationContains(EloquentBuilder $group, string $relation, string $column, string $search): void
    {
        $search = $this->getBeforeSearchMethod($column, $search);

        if (filled($search)) {
            $group->orWhereHas($relation, fn (EloquentBuilder $related) => $this->whereContains($related, $column, $search));
        }
    }

    /** @param  EloquentBuilder<Model>|QueryBuilder  $query */
    private function whereContains(EloquentBuilder|QueryBuilder $query, string $column, string $search, string $boolean = 'and'): void
    {
        $query->where($column, Sql::like($query), Sql::likeValue($query, "%$search%"), $boolean);
    }

    /**
     * Whether every step of a dotted path is a relation of the model the step before leads to.
     *
     * @param  EloquentBuilder<Model>  $query
     */
    private function isRelationPath(EloquentBuilder $query, string $path): bool
    {
        try {
            foreach (explode('.', $path) as $relation) {
                $query = $query->getRelation($relation)->getRelated()->newModelQuery();
            }
        } catch (RelationNotFoundException) {
            return false;
        }

        return true;
    }

    /** @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @return array<string|int, mixed> */
    protected function getColumnList(EloquentBuilder|QueryBuilder $query, string $modelTable): array
    {
        $conn = $query instanceof EloquentBuilder
            ? $query->getModel()->getConnection()
            : $query->getConnection();
        $connection = $conn instanceof Connection ? $conn->getName() : null;

        try {
            return SchemaInspector::columnTypes($modelTable, $connection);
        } catch (Throwable) {
            return SchemaInspector::columnListing($modelTable, $connection);
        }
    }

    /** @param  Column|stdClass|array<string, mixed>  $column */
    protected function getDataField(Column|stdClass|array $column): string
    {
        return ColumnDefinition::from($column)->dataFieldOrField();
    }

    protected function getBeforeSearchMethod(string $field, ?string $search): ?string
    {
        return $this->component->applyBeforeSearch($field, $search);
    }

    /** @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @return array{string|null, string} */
    protected function splitField(EloquentBuilder|QueryBuilder $query, string $field): array
    {
        $table = Sql::tableName($query);

        if (str_contains($field, '.')) {
            $explodeField = explode('.', $field);
            $table = $explodeField[0];
            $field = $explodeField[1];
        }

        return [$table, $field];
    }
}
