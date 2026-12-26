<?php

namespace PowerComponents\Turbine\DataSource;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Support\Sql;
use PowerComponents\Turbine\Turbine;
use Throwable;

class ProcessDataSource
{
    public mixed $datasource = null;

    /** @param  array<string, mixed>  $properties */
    public function __construct(
        public Context $component,
        public array $properties = [],
    ) {}

    /** @param  array<string, mixed>  $properties */
    public static function make(Context $component, array $properties = []): ProcessDataSource
    {
        return new self($component, $properties);
    }

    public function resolveDatasource(): mixed
    {
        $datasource = $this->load();

        /** @var DataSourceManager $manager */
        $manager = app(DataSourceManager::class);

        $table = $manager->resolveTable($datasource, $this->component);
        if ($table !== null) {
            $this->component->setCurrentTable($table);
        }

        return $datasource;
    }

    /**
     * @return array{results: mixed, actionsByRow?: array<int|string, list<array<string, mixed>>>}
     *
     * @throws Throwable
     */
    public function get(bool $isExport = false): array
    {
        $datasource = $this->load();
        $datasource = is_object($datasource) ? clone $datasource : $datasource;

        /** @var DataSourceManager $manager */
        $manager = app(DataSourceManager::class);

        $processor = $manager->resolveProcessor($datasource, $this->component, $isExport);

        return $processor->process($this->properties, $datasource);
    }

    /** Every query of the grid starts here, so its own conditions become one group before any other is added. */
    private function load(): mixed
    {
        if (is_null($this->datasource)) {
            $this->datasource = $this->component->datasource($this->properties);

            if ($this->datasource instanceof EloquentBuilder || $this->datasource instanceof QueryBuilder || $this->datasource instanceof Relation) {
                $this->datasource = clone $this->datasource;

                if (Sql::baseQuery($this->datasource)->unions) {
                    // "With trashed" removes a scope that asTable() closes in.
                    Turbine::applySoftDeletes($this->component, $this->datasource);
                    $this->datasource = Sql::asTable($this->datasource);
                }

                Sql::groupWheres($this->datasource);

                // TransformQuery tells these conditions from the ones of the filters by this mark.
                $base = Sql::baseQuery($this->datasource);
                $base->wheres = array_map(fn (array $where): array => [...$where, 'datasource' => true], $base->wheres);
            }
        }

        return $this->datasource;
    }
}
