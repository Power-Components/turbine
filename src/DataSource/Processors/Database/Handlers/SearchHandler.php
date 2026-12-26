<?php

namespace PowerComponents\Turbine\DataSource\Processors\Database\Handlers;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model, RelationNotFoundException};
use Illuminate\Database\Query\{Builder as QueryBuilder, JoinClause};
use Illuminate\Support\Arr;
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

        $search = addcslashes(trim(strtolower(htmlspecialchars($searchTerm, ENT_QUOTES | ENT_HTML5, 'UTF-8'))), '\\%_');
        $hasRelationSearch = count($this->component->relationSearch()) && $query instanceof EloquentBuilder;

        $query->where(function (EloquentBuilder|QueryBuilder $subQuery) use ($query, $search, $hasRelationSearch) {
            $columnList = $hasRelationSearch && $subQuery instanceof EloquentBuilder
                ? $this->getColumnList($subQuery, $subQuery->getModel()->getTable())
                : [];

            // The `columns` property is mass-assignable and hydrated from the
            // client snapshot, so it cannot be trusted as the search surface.
            // Derive the searchable fields from the server-declared columns()
            // method instead (mirrors GlobalSearch and the FilterHandler guard).
            collect(ColumnDefinition::fromList($this->component->declaredColumns()))
                ->filter(fn (ColumnDefinition $column): bool => $column->searchable)
                ->each(function (ColumnDefinition $column) use ($query, $subQuery, $search, $columnList, $hasRelationSearch) {
                    $field = $column->dataFieldOrField();
                    [$table, $field] = $this->splitField($query, $field);
                    $search = $this->getBeforeSearchMethod($field, $search);

                    if (empty($table)) {
                        $subQuery->orWhere($field, Sql::like($subQuery), '%'.($search ?? '').'%');

                        return;
                    }

                    if (isset($columnList[$field]) || ! $hasRelationSearch) {
                        $subQuery->orWhere($table.'.'.$field, Sql::like($subQuery), '%'.($search ?? '').'%');
                    }
                });

            // Keep relation ORs in this group. On the root query they bind looser
            // than an earlier AND and skip tenant or scope constraints.
            if ($hasRelationSearch && $subQuery instanceof EloquentBuilder && $query instanceof EloquentBuilder) {
                $this->filterRelation($subQuery, $query, $search);
            }

            (new ColumnRawQueries($this->component))->apply($subQuery, grouped: true);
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

            $group->orWhereHas($table, function (EloquentBuilder $subQuery) use ($columns, $search) {
                $search = $this->getBeforeSearchMethod($columns, $search);
                $subQuery->when($search, fn ($q) => $q->where($columns, Sql::like($q), '%'.$search.'%'));
            });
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
            if (is_array($nestedColumns)) {
                try {
                    /** @var string $nestedTable */
                    if ($group->getRelation($nestedTable) != '') {
                        $nestedTableWithDot = $table.'.'.$nestedTable;
                        $group->orWhereHas($nestedTableWithDot, function (EloquentBuilder $subQuery) use ($nestedColumns, $search) {
                            foreach ($nestedColumns as $nestedColumn) {
                                /** @var string $nestedColumn */
                                $search = $this->getBeforeSearchMethod($nestedColumn, $search);
                                $subQuery->when($search, fn ($q) => $q->where($nestedColumn, Sql::like($q), '%'.$search.'%'));
                            }
                        });
                    }
                } catch (RelationNotFoundException) {
                    /** @var JoinClause[] $joins */
                    $joins = $root->getQuery()->joins ?? [];
                    $tableExists = collect($joins)->pluck('table')->contains($nestedTable);

                    if (! $tableExists) {
                        $root->leftJoin($nestedTable, "$table.".$nestedTable.'_id', '=', "$nestedTable.id");
                    }

                    $group->orWhere(function (EloquentBuilder $subQuery) use ($nestedTable, $nestedColumns, $search) {
                        foreach ($nestedColumns as $nestedColumn) {
                            /** @var string $nestedColumn */
                            $search = $this->getBeforeSearchMethod($nestedColumn, $search);
                            $subQuery->when($search, fn ($q) => $q->where($nestedTable.'.'.$nestedColumn, Sql::like($q), '%'.($search ?? '').'%'));
                        }
                    });
                }

                continue;
            }

            $group->orWhereHas($table, function (EloquentBuilder $subQuery) use ($nestedColumns, $search) {
                /** @var string $nestedColumns */
                $search = $this->getBeforeSearchMethod($nestedColumns, $search);
                $subQuery->when($search, fn ($q) => $q->where($nestedColumns, Sql::like($q), '%'.$search.'%'));
            });
        }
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
        $from = $query instanceof QueryBuilder ? $query->from : $query->getQuery()->from;

        // `dishes as d` is only known as `d`. A subquery has no name to read here, so its columns go unqualified,
        // except in a model, where it usually takes the name of the table.
        $table = match (true) {
            is_string($from) => Arr::last(preg_split('/\s+as\s+/i', $from) ?: []),
            $query instanceof EloquentBuilder => $query->getModel()->getTable(),
            default => null,
        };

        if (str_contains($field, '.')) {
            $explodeField = explode('.', $field);
            $table = $explodeField[0];
            $field = $explodeField[1];
        }

        return [$table, $field];
    }
}
