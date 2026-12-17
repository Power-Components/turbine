<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Illuminate\Database\Eloquent\{Builder as EloquentBuilder};
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use PowerComponents\Turbine\{Column, Fields};
use PowerComponents\Turbine\Components\Filters\{FilterBase, FilterBoolean, FilterDatePicker, FilterDateTimePicker, FilterInputText, FilterManager, FilterMultiSelect, FilterNumber, FilterSelect};
use PowerComponents\Turbine\Components\Filters\Types\FilterType;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Builders\{Boolean, BuilderBase, DatePicker, DateTimePicker, InputText, MultiSelect, Number, Select};
use PowerComponents\Turbine\DataSource\Processors\Collection\Pipelines\Filters as CollectionFilters;
use PowerComponents\Turbine\DataSource\Processors\Database\Handlers\FilterHandler;
use PowerComponents\Turbine\Plugins\FilterBuilder\FilterBuilderHandler;
use PowerComponents\Turbine\Support\{FilterBag, FilterTypes, PowerSearch};
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;
use ReflectionMethod;

it('characterizes FilterBag::isActive and FilterBag::forDefinition across all filter types and unknown types', function () {
    expect(FilterBag::isActive(['type' => 'boolean', 'value' => 'true']))->toBeTrue()
        ->and(FilterBag::isActive(['type' => 'boolean', 'value' => 'all']))->toBeFalse()
        ->and(FilterBag::isActive(['type' => 'boolean', 'value' => '']))->toBeFalse()
        ->and(FilterBag::isActive(['type' => 'number', 'value' => ['start' => 10]]))->toBeTrue()
        ->and(FilterBag::isActive(['type' => 'number', 'value' => ['start' => null, 'end' => null]]))->toBeFalse()
        ->and(FilterBag::isActive(['type' => 'date', 'value' => ['formatted' => '2026-01-01']]))->toBeTrue()
        ->and(FilterBag::isActive(['type' => 'datetime', 'value' => ['start' => '', 'end' => '']]))->toBeFalse()
        ->and(FilterBag::isActive(['type' => 'multi_select', 'value' => ['a']]))->toBeTrue()
        ->and(FilterBag::isActive(['type' => 'multi_select', 'value' => []]))->toBeFalse()
        ->and(FilterBag::isActive(['type' => 'select', 'value' => 'Sushi']))->toBeTrue()
        ->and(FilterBag::isActive(['type' => 'input_text', 'value' => '']))->toBeFalse()
        ->and(FilterBag::isActive(['type' => 'input_text', 'value' => '', 'op' => 'is_null']))->toBeTrue()
        ->and(FilterBag::isActive(['type' => 'unknown_type', 'value' => 'x']))->toBeTrue()
        ->and(FilterBag::isActive(['type' => 'unknown_type', 'value' => '']))->toBeFalse();

    $selectList = FilterBag::forDefinition(new FilterSelect('name'), ['type' => 'select', 'value' => ['a', 'b']]);
    $selectAssoc = FilterBag::forDefinition(new FilterSelect('name'), ['type' => 'select', 'value' => ['a' => 1]]);
    $inputArray = FilterBag::forDefinition(new FilterInputText('name'), ['type' => 'input_text', 'value' => ['a']]);
    $numberAssoc = FilterBag::forDefinition(new FilterNumber('price'), ['type' => 'number', 'value' => ['start' => 10]]);

    expect($selectList['value'])->toBe(['a', 'b'])
        ->and($selectAssoc['value'])->toBeNull()
        ->and($inputArray['value'])->toBeNull()
        ->and($numberAssoc['value'])->toBe(['start' => 10]);
});

it('characterizes FilterManager::applyDefaults across all filter types and unknown types', function () {
    $manager = new FilterManager();
    $filters = [];

    $unknown = new class('extra') extends FilterBase
    {
        public string $key = 'unknown_type';
    };
    $unknown->defaultValue = 'ignored';

    $applied = $manager->applyDefaults([
        (new FilterSelect('name'))->default('Sushi'),
        (new FilterMultiSelect('tags', 'tags'))->default('featured'),
        (new FilterBoolean('in_stock'))->default(true),
        (new FilterInputText('title'))->default(['value' => 'abc', 'operator' => 'starts_with']),
        (new FilterNumber('price'))->default(['start' => 5, 'end' => 20]),
        (new FilterDatePicker('created_at'))->default(['start' => '2026-01-01', 'end' => '2026-01-31', 'formatted' => '2026-01-01 to 2026-01-31']),
        (new FilterDateTimePicker('updated_at'))->default('2026-01-05'),
        $unknown,
    ], $filters);

    expect($applied)->toBeTrue()
        ->and($filters['name'])->toBe(['type' => 'select', 'value' => 'Sushi'])
        ->and($filters['tags'])->toBe(['type' => 'multi_select', 'value' => ['featured']])
        ->and($filters['in_stock'])->toBe(['type' => 'boolean', 'value' => true])
        ->and($filters['title'])->toBe(['type' => 'input_text', 'value' => 'abc', 'op' => 'starts_with'])
        ->and($filters['price'])->toBe(['type' => 'number', 'value' => ['start' => 5, 'end' => 20]])
        ->and($filters['created_at'])->toBe(['type' => 'date', 'value' => ['start' => '2026-01-01', 'end' => '2026-01-31', 'formatted' => '2026-01-01 to 2026-01-31']])
        ->and($filters['updated_at'])->toBe(['type' => 'datetime', 'value' => '2026-01-05'])
        ->and($filters)->not->toHaveKey('extra');
});

it('characterizes unknown-type fallbacks across PowerSearch, FilterHandler, Collection Filters, and FilterBuilderHandler', function () {
    $context = new ArrayGridContext(
        state: State::fromArray([
            'primaryKey' => 'id',
            'tableName' => 'dishes',
            'filters' => ['name' => ['type' => 'unknown_type', 'value' => 'Sushi']],
        ]),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id')->add('name'),
        columns: [Column::make('Id', 'id'), Column::make('Name', 'name')],
        filters: [new class('name') extends FilterBase
        {
            public string $key = 'unknown_type';
        }],
    );

    // 1. Database FilterHandler falls back to null (no-op)
    expect((new FilterHandler($context))->apply(Dish::query())->count())->toBe(5);

    // 2. Collection Filters pipeline falls back to returning collection unchanged
    $rows = collect([['id' => 1, 'name' => 'Sushi'], ['id' => 2, 'name' => 'Pizza']]);
    expect((new CollectionFilters($context))->handle($rows, fn (Collection $c) => $c))->toHaveCount(2);

    // 3. PowerSearch::builder() falls back to Select, while atom() returns null for unknown types
    $powerSearchBuilder = new ReflectionMethod(PowerSearch::class, 'builder');
    $powerSearchAtom = new ReflectionMethod(PowerSearch::class, 'atom');
    $unknownFilter = new class('name') extends FilterBase
    {
        public string $key = 'unknown_type';
    };

    expect($powerSearchBuilder->invoke(null, $context, ['filter' => $unknownFilter, 'type' => 'unknown_type', 'negate' => false, 'atoms' => ['Sushi']]))
        ->toBeInstanceOf(Select::class)
        ->and($powerSearchAtom->invoke(null, $unknownFilter, '=', 'Sushi'))->toBeNull();

    // 4. FilterBuilderHandler::builderFor() falls back to InputText (including for multi_select)
    $fbHandler = new FilterBuilderHandler($context);
    $builderFor = new ReflectionMethod(FilterBuilderHandler::class, 'builderFor');

    expect($builderFor->invoke($fbHandler, 'select', null))->toBeInstanceOf(Select::class)
        ->and($builderFor->invoke($fbHandler, 'boolean', null))->toBeInstanceOf(Boolean::class)
        ->and($builderFor->invoke($fbHandler, 'number', null))->toBeInstanceOf(Number::class)
        ->and($builderFor->invoke($fbHandler, 'date', null))->toBeInstanceOf(DatePicker::class)
        ->and($builderFor->invoke($fbHandler, 'datetime', null))->toBeInstanceOf(DateTimePicker::class)
        ->and($builderFor->invoke($fbHandler, 'input_text', null))->toBeInstanceOf(InputText::class)
        ->and($builderFor->invoke($fbHandler, 'multi_select', null))->toBeInstanceOf(InputText::class)
        ->and($builderFor->invoke($fbHandler, 'unknown_type', null))->toBeInstanceOf(InputText::class);

    // Also verify PowerSearch::builder() for all 7 known types
    expect($powerSearchBuilder->invoke(null, $context, ['filter' => $unknownFilter, 'type' => 'boolean', 'negate' => false, 'atoms' => []]))->toBeInstanceOf(Boolean::class)
        ->and($powerSearchBuilder->invoke(null, $context, ['filter' => $unknownFilter, 'type' => 'date', 'negate' => false, 'atoms' => []]))->toBeInstanceOf(DatePicker::class)
        ->and($powerSearchBuilder->invoke(null, $context, ['filter' => $unknownFilter, 'type' => 'datetime', 'negate' => false, 'atoms' => []]))->toBeInstanceOf(DateTimePicker::class)
        ->and($powerSearchBuilder->invoke(null, $context, ['filter' => $unknownFilter, 'type' => 'input_text', 'negate' => false, 'atoms' => []]))->toBeInstanceOf(InputText::class)
        ->and($powerSearchBuilder->invoke(null, $context, ['filter' => $unknownFilter, 'type' => 'multi_select', 'negate' => false, 'atoms' => []]))->toBeInstanceOf(MultiSelect::class)
        ->and($powerSearchBuilder->invoke(null, $context, ['filter' => $unknownFilter, 'type' => 'number', 'negate' => false, 'atoms' => []]))->toBeInstanceOf(Number::class);
});

it('registers custom filter types in FilterTypes and resets cleanly', function () {
    $customType = new class() implements FilterType
    {
        public function key(): string
        {
            return 'custom_tag';
        }

        public function normalizeDefault(mixed $defaultValue, ?array $currentRecord = null): array
        {
            return FilterBag::record('custom_tag', $defaultValue);
        }

        public function isActive(mixed $value, mixed $op = null): bool
        {
            return $value === 'vip';
        }

        public function acceptsArray(bool $isList): bool
        {
            return $isList;
        }

        public function builder(Context $component, FilterBase|array|null $definition = null): BuilderBase
        {
            return new Select($component, $definition);
        }

        public function applyDatabase(Context $component, mixed $definition, EloquentBuilder|QueryBuilder $query, string $sqlField, mixed $value, array $context = []): void {}

        public function applyCollection(Context $component, mixed $definition, Collection $collection, string $sqlField, mixed $value, array $context = []): Collection
        {
            return $collection;
        }

        public function powerSearchAtom(string $operator, string $value): array|string|null
        {
            return $value;
        }

        public function supportsPowerSearchComparison(): bool
        {
            return false;
        }
    };

    try {
        FilterTypes::register($customType);

        expect(FilterTypes::for('custom_tag'))->toBe($customType)
            ->and(FilterBag::isActive(['type' => 'custom_tag', 'value' => 'vip']))->toBeTrue()
            ->and(FilterBag::isActive(['type' => 'custom_tag', 'value' => 'other']))->toBeFalse()
            ->and(FilterTypes::acceptsArray('custom_tag', true))->toBeTrue()
            ->and(FilterTypes::acceptsArray('custom_tag', false))->toBeFalse();
    } finally {
        FilterTypes::reset();
    }

    expect(FilterTypes::for('custom_tag'))->toBeNull();
});
