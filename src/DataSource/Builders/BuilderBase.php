<?php

namespace PowerComponents\Turbine\DataSource\Builders;

use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model};
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use PowerComponents\Turbine\Components\Filters\FilterBase;
use PowerComponents\Turbine\Contracts\Context;

class BuilderBase
{
    public static function make(Context $component, FilterBase $filterBase): self
    {
        return new self($component, $filterBase);
    }

    /**
     * @param  null|array<string, mixed>|FilterBase  $filterBase
     */
    public function __construct(
        protected Context $component,
        protected null|array|FilterBase $filterBase = null
    ) {}

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $builder
     * @param  int|array<int|string, mixed>|string|null  $values
     */
    public function builder(EloquentBuilder|QueryBuilder $builder, string $field, int|array|string|null $values): void {}

    /**
     * @param  Collection<int, mixed>  $collection
     * @param  int|array<int|string, mixed>|string|null  $values
     * @return Collection<int, mixed>
     */
    public function collection(Collection $collection, string $field, int|array|string|null $values): Collection
    {
        return $collection;
    }

    /**
     * @param  array<int|string, mixed>  $value
     * @return array{0: string, 1: mixed}
     */
    protected static function appendNestedField(string $field, array $value): array
    {
        $key = array_key_first($value);

        if ($key === null) {
            return [$field, null];
        }

        if (is_string($key) && preg_match('/^[A-Za-z0-9_.>-]+$/', $key) === 1) {
            $field = $field.'.'.$key;
        }

        return [$field, $value[$key]];
    }
}
