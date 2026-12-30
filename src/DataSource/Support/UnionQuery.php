<?php

namespace PowerComponents\Turbine\DataSource\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model, SoftDeletes};
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\{Builder as QueryBuilder, Expression};
use Illuminate\Support\Str;
use LogicException;
use PowerComponents\Turbine\Support\SchemaInspector;
use Stringable;

/**
 * A UNION read as a table that keeps its name, so conditions, order and count reach the rows of every part.
 * A column that only the parts know joins their select when the query asks for it. A delete or an update
 * goes, by key, to the table each row came from.
 *
 * @internal
 */
final class UnionQuery extends QueryBuilder
{
    /** Names the table of each row, when the parts read from different ones. */
    private const TABLE = 'turbine_table';

    /** @var EloquentBuilder<Model>|QueryBuilder|null */
    private EloquentBuilder|QueryBuilder|null $union = null;

    private string $alias = '';

    private string $key = '';

    /** @param  EloquentBuilder<Model>|QueryBuilder  $union */
    public static function make(EloquentBuilder|QueryBuilder $union, string $alias, string $key): self
    {
        $base = Sql::baseQuery($union);
        $query = new self($base->getConnection(), $base->getGrammar(), $base->getProcessor());
        $query->alias = $alias;
        $query->key = Str::afterLast($key, '.');

        $tables = [];
        $union = self::mapParts($union, function (EloquentBuilder|QueryBuilder $part) use (&$tables): void {
            Sql::groupWheres($part);
            $tables[] = self::tableOf($part);
        });

        if (count(array_unique($tables)) > 1) {
            $union = self::mapParts($union, function (EloquentBuilder|QueryBuilder $part): void {
                $base = Sql::baseQuery($part);
                $table = str_replace("'", "''", (string) self::tableOf($part));
                self::addOutput($part, new Expression("'{$table}' as ".$base->getGrammar()->wrap(self::TABLE))); // @phpstan-ignore argument.type
            });
        }

        // An order without a limit means nothing inside a subquery, and SQL Server refuses it.
        $inner = Sql::baseQuery($union);

        if ($inner->unionLimit === null && $inner->unionOffset === null) {
            $query->orders = $inner->unionOrders;
            $query->setBindings($inner->getRawBindings()['unionOrder'], 'order');
            $inner->unionOrders = null;
            $inner->setBindings([], 'unionOrder');
        }

        return $query->read($union);
    }

    /** @param  Closure(EloquentBuilder<Model>|QueryBuilder): void  $change */
    public function eachPart(Closure $change): void
    {
        if ($this->union !== null) {
            $this->read(self::mapParts($this->union, $change));
        }
    }

    /** The name that reaches, from outside the UNION, a column written as its parts know it. */
    public function column(string $column): string
    {
        $name = Str::before($column, '->');
        $path = Str::substr($column, Str::length($name));
        $field = Str::afterLast($name, '.');
        $outputs = $this->union === null ? ['*' => '*'] : self::outputs($this->union);

        if ($name === $field || Str::beforeLast($name, '.') === $this->alias) {
            if (! isset($outputs['*']) && ! array_key_exists($field, $outputs)) {
                $this->expose($field, $field);
            }

            return $column;
        }

        $output = array_search($name, $outputs, true);

        if ($output === false) {
            $output = str_replace('.', '_', $name);
            $this->expose($name, $output);
        }

        return $output.$path;
    }

    /**
     * The row with this key, as a model of the table it came from. Null when the key names rows of
     * different tables: nothing tells which one was meant.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query  a query that reads from this one
     */
    public function row(EloquentBuilder|QueryBuilder $query): ?object
    {
        $rows = $query->get()->unique(self::TABLE);
        $row = $rows->first();

        if ($rows->count() !== 1 || ! $row instanceof Model || $row->getAttribute(self::TABLE) === null) {
            return $rows->count() === 1 && is_object($row) ? $row : null;
        }

        /** @var string $table */
        $table = $row->getAttribute(self::TABLE);
        $model = $this->tables()[$table]['model'];
        $attributes = collect($row->getAttributes())->except(self::TABLE)->all();

        return $model === null ? (object) $attributes : $model->newFromBuilder($attributes);
    }

    public function applyBeforeQueryCallbacks(): void
    {
        parent::applyBeforeQueryCallbacks();

        if ($this->union !== null) {
            $this->wheres = $this->reach($this->wheres);
            $this->orders = $this->orders === null ? null : $this->reach($this->orders);

            foreach ($this->joins ?? [] as $join) {
                $join->wheres = $this->reach($join->wheres, ownOnly: true);
            }
        }
    }

    public function delete(mixed $id = null): int
    {
        if ($this->union === null) {
            return parent::delete($id);
        }

        if ($id !== null) {
            $this->where($this->key, $id);
        }

        // The first model already turned its own soft delete into an update, so this is a real delete.
        // Without that, a part whose model has a trash keeps it.
        $first = $this->union instanceof EloquentBuilder ? $this->union->getModel() : null;
        $force = $first !== null && in_array(SoftDeletes::class, class_uses_recursive($first), true);

        return $this->write(fn (QueryBuilder $rows, ?Model $model): mixed => $force || $model === null
            ? $rows->delete()
            : $model->newQuery()->withoutGlobalScopes()->addNestedWhereQuery($rows)->delete());
    }

    /** @param  array<string, mixed>  $values */
    public function update(array $values): int
    {
        return $this->union === null
            ? parent::update($values)
            : $this->write(fn (QueryBuilder $rows): int => $rows->update(
                collect($values)->mapWithKeys(fn (mixed $value, string $column): array => [Str::afterLast($column, '.') => $value])->all()
            ));
    }

    /** @param  Closure(QueryBuilder, ?Model): mixed  $write */
    private function write(Closure $write): int
    {
        $tables = $this->tables();

        foreach ($tables as $table => ['column' => $column]) {
            if ($table === '' || $column === null) {
                throw new LogicException("This UNION cannot be changed through the grid: `{$this->key}` is not a column of the table each part reads from.");
            }
        }

        $rows = (clone $this)->get(count($tables) > 1 ? [$this->key, self::TABLE] : [$this->key]);

        return $this->connection->transaction(function () use ($tables, $rows, $write): int {
            $count = 0;

            foreach ($tables as $table => ['column' => $column, 'model' => $model]) {
                $keys = $rows->where(fn (object $row): bool => data_get($row, self::TABLE, $table) === $table)->pluck($this->key)->unique();

                // In slices: databases cap the number of bound parameters.
                foreach ($keys->chunk(1000) as $slice) {
                    $affected = $write($this->newQuery()->from($table)->whereIn((string) $column, $slice->values()), $model);
                    $count += is_int($affected) ? $affected : 0;
                }
            }

            return $count;
        });
    }

    /** Whether the key of the model is the column that every part returns with its name. */
    public function selectsKeyOf(Model $model): bool
    {
        $key = $model->getKeyName();

        return ($this->tables($key)[$model->getTable()]['column'] ?? null) === $key;
    }

    /** @return array<string, array{column: ?string, model: ?Model}> */
    private function tables(?string $key = null): array
    {
        $key ??= $this->key;
        $tables = [];

        if ($this->union !== null) {
            $names = array_keys(self::outputs($this->union));
            $star = array_search('*', $names, true);

            // A later part is read by position, so the columns behind a `*` must be counted.
            if ($star !== false && ($table = self::tableOf($this->union)) !== null) {
                $connection = $this->connection instanceof Connection ? $this->connection->getName() : null;
                array_splice($names, $star, 1, SchemaInspector::columnListing($table, $connection));
            }

            $position = array_search($key, $names, true);

            self::mapParts($this->union, function (EloquentBuilder|QueryBuilder $part) use (&$tables, $key, $position): void {
                $outputs = self::outputs($part);
                $source = $position === false || isset($outputs['*']) ? $key : (array_values($outputs)[$position] ?? null);
                $qualifier = $source !== null && str_contains($source, '.') ? Str::beforeLast($source, '.') : null;
                $isOwn = $source !== null && ($qualifier === null || $qualifier === Sql::tableName($part));

                $table = (string) self::tableOf($part);
                $column = $isOwn ? Str::afterLast($source, '.') : null;

                $tables[$table] = [
                    'column' => ! isset($tables[$table]) || $tables[$table]['column'] === $column ? $column : null,
                    'model' => $part instanceof EloquentBuilder ? $part->getModel() : null,
                ];
            });
        }

        return $tables;
    }

    /**
     * Rewrites the plain columns of where, order and join clauses to the names this query can reach.
     *
     * @param  array<array-key, mixed>  $clauses
     * @param  bool  $ownOnly  inside another query, an unqualified name is a column of that query
     * @return array<array-key, mixed>
     */
    private function reach(array $clauses, bool $ownOnly = false): array
    {
        return array_map(function (mixed $clause) use ($ownOnly): mixed {
            if (! is_array($clause)) {
                return $clause;
            }

            foreach (['column', 'first', 'second'] as $name) {
                $column = $clause[$name] ?? null;

                if (is_string($column) && (! $ownOnly || str_starts_with($column, $this->alias.'.'))) {
                    $clause[$name] = $this->column($column);
                }
            }

            if (($clause['query'] ?? null) instanceof QueryBuilder) {
                $clause['query'] = clone $clause['query'];
                $clause['query']->wheres = $this->reach($clause['query']->wheres, $ownOnly || $clause['type'] !== 'Nested');
            }

            return $clause;
        }, $clauses);
    }

    private function expose(string $column, string $as): void
    {
        $this->eachPart(function (EloquentBuilder|QueryBuilder $part) use ($column, $as): void {
            $base = Sql::baseQuery($part);
            $table = self::tableOf($part);
            $connection = $base->getConnection();
            $isMissing = $table !== null && ! str_contains($column, '.')
                && ! in_array($column, SchemaInspector::columnListing($table, $connection instanceof Connection ? $connection->getName() : null), true);

            self::addOutput($part, match (true) {
                $isMissing => new Expression('null as '.$base->getGrammar()->wrap($as)), // @phpstan-ignore argument.type
                str_contains($column, '.') => $column.' as '.$as,
                default => implode('.', array_filter([Sql::tableName($part), $column])),
            });
        });
    }

    /** @param  EloquentBuilder<Model>|QueryBuilder  $union */
    private function read(EloquentBuilder|QueryBuilder $union): self
    {
        $this->union = $union;
        $this->setBindings([], 'from');
        $this->fromSub($union instanceof QueryBuilder ? $union : $union->toBase(), $this->alias);

        /** @var Expression<literal-string> $from */
        $from = $this->from;

        // Eloquent reads the name of the table from here to qualify updated_at.
        $this->from = new class($from->getValue($this->grammar), $this->alias) extends Expression implements Stringable
        {
            /** @param  literal-string  $value */
            public function __construct(string $value, private readonly string $alias)
            {
                parent::__construct($value);
            }

            public function __toString(): string
            {
                return $this->alias;
            }
        };

        return $this;
    }

    /**
     * A copy of the UNION with a change made to each of its parts.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder|Relation<Model, Model, mixed>  $query
     * @param  Closure(EloquentBuilder<Model>|QueryBuilder): void  $change
     * @return EloquentBuilder<Model>|QueryBuilder
     */
    private static function mapParts(EloquentBuilder|QueryBuilder|Relation $query, Closure $change): EloquentBuilder|QueryBuilder
    {
        $query = clone ($query instanceof Relation ? $query->getQuery() : $query);
        $change($query);

        $base = Sql::baseQuery($query);
        $base->setBindings([], 'union');

        foreach ($base->unions ?? [] as $i => $union) {
            $part = self::mapParts($union['query'], $change);
            $base->unions[$i]['query'] = $part;
            $base->addBinding($part->getBindings(), 'union');
        }

        return $query;
    }

    /**
     * What the select of a query returns: output name => column it comes from, null for an expression.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @return array<string, ?string>
     */
    private static function outputs(EloquentBuilder|QueryBuilder $query): array
    {
        $base = Sql::baseQuery($query);
        $outputs = [];

        foreach ($base->columns ?? ['*'] as $column) {
            $sql = is_string($column) ? $column : (string) $column->getValue($base->getGrammar()); // @phpstan-ignore method.nonObject

            // One raw select may hold many columns: split at the commas outside quotes and parentheses.
            preg_match_all("/(?:'[^']*'|[^,(')]|(\\((?:'[^']*'|[^()']|(?1))*\\)))+/", $sql, $entries);

            foreach ($entries[0] as $entry) {
                preg_match('/^(.+?)(?:\s+as\s+(\S+))?$/is', trim($entry), $parts);
                $source = str_replace(['`', '"', '[', ']'], '', $parts[1] ?? '');
                $output = str_replace(['`', '"', '[', ']'], '', $parts[2] ?? Str::afterLast($source, '.'));
                $outputs[$output] = preg_match('/^[\w.]*[\w*]$/', $source) === 1 ? $source : null;
            }
        }

        return $outputs;
    }

    /** @param  EloquentBuilder<Model>|QueryBuilder  $part */
    private static function addOutput(EloquentBuilder|QueryBuilder $part, Expression|string $column): void // @phpstan-ignore missingType.generics
    {
        $base = Sql::baseQuery($part);
        $base->columns = [...$base->columns ?? ['*'], $column];
    }

    /**
     * The real table a part reads from, null for a subquery.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $part
     */
    private static function tableOf(EloquentBuilder|QueryBuilder $part): ?string
    {
        $from = Sql::baseQuery($part)->from;

        return is_string($from) ? (preg_split('/\s+as\s+/i', $from) ?: [$from])[0] : null;
    }
}
