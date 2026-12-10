<?php

namespace PowerComponents\Turbine\Components\Filters;

use Closure;
use InvalidArgumentException;
use PowerComponents\Turbine\Contracts\Definition;
use PowerComponents\Turbine\Support\PowerSearch;

class FilterBase implements Definition
{
    public string $className = '';

    public ?Closure $builder = null;

    public ?Closure $collection = null;

    public string $component = '';

    /** @var array<string, mixed> */
    public array $attributes = [];

    public string $baseClass = '';

    /** @var array{relation?: string, field?: string} */
    public array $filterRelation = [];

    public mixed $defaultValue = null;

    public ?int $order = null;

    public ?string $searchKey = null;

    /** @var list<string> */
    public array $searchExamples = [];

    public function __construct(
        public string $column,
        public ?string $field = null,
    ) {
        if (is_null($this->field)) {
            $this->field = $this->column;
        }

        $this->className = get_called_class();
    }

    public function builder(Closure $closure): self
    {
        $this->builder = $closure;

        return $this;
    }

    public function filterRelation(string $relation, string $field): self
    {
        $this->filterRelation['relation'] = $relation;
        $this->filterRelation['field'] = $field;

        return $this;
    }

    public function collection(Closure $closure): self
    {
        $this->collection = $closure;

        return $this;
    }

    /** @param  array<string, mixed>  $attributes */
    public function component(string $component, array $attributes = []): self
    {
        $this->component = $component;

        $this->attributes = $attributes;

        return $this;
    }

    public function baseClass(string $attrClass): self
    {
        $this->baseClass = $attrClass;

        return $this;
    }

    public function default(mixed $value): self
    {
        $this->defaultValue = $value;

        return $this;
    }

    /**
     * Lets users apply this filter from the search field (`key:value`, `key:>10`,
     * `key:a..b`, `-key:value`). Examples feed the search help panel; omitted,
     * they are derived from the filter type.
     *
     * @param  list<string>  $examples
     */
    public function searchKey(string $key, array $examples = []): static
    {
        if (! PowerSearch::isValidKey($key)) {
            throw new InvalidArgumentException("Search key [$key] may only contain letters, numbers, dots and underscores.");
        }

        $this->searchKey = $key;
        $this->searchExamples = $examples;

        return $this;
    }

    /** Position in dropdown/flyout panels. Falls back to the filters() array index. */
    public function order(int $order): self
    {
        $this->order = $order;

        return $this;
    }
}
