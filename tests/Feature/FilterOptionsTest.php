<?php

namespace PowerComponents\Turbine\Tests\Feature;

use PowerComponents\Turbine\Components\Filters\{FilterBase, FilterEnumSelect, FilterInputText, FilterMultiSelect, FilterSelect};
use PowerComponents\Turbine\Response;
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

enum FilterOptionsStatus: string
{
    case ACTIVE = 'active';
    case INACTIVE = 'inactive';

    public function labelTurbineFilter(): string
    {
        return ucfirst($this->value).' dish';
    }
}

enum FilterOptionsPlain: string
{
    case YES = 'yes';
}

/**
 * @param  array<int, FilterBase>  $filters
 * @param  array<string, mixed>  $state
 * @return list<array<string, mixed>>|null
 */
function lastFilterOptions(array $filters, array $state = []): ?array
{
    $schema = Response::make(turbineContext($state, filters: $filters))->envelope()->filters;

    return end($schema)->options;
}

it('sends only the value and the label of each record', function (string $filter) {
    $options = lastFilterOptions([
        (new $filter('name'))->dataSource(Dish::query()->orderBy('id')->limit(2)->get())->optionValue('id')->optionLabel('name'),
    ]);

    expect($options)->toBe([
        ['value' => 1, 'label' => 'Sushi'],
        ['value' => 2, 'label' => 'Pastel de Nata'],
    ]);
})->with([FilterSelect::class, FilterMultiSelect::class]);

it('sends enum cases with their labels', function () {
    $filter = (new FilterEnumSelect('name'))->dataSource(FilterOptionsStatus::cases());
    $expected = [
        ['value' => 'active', 'label' => 'Active dish'],
        ['value' => 'inactive', 'label' => 'Inactive dish'],
    ];

    expect(lastFilterOptions([$filter]))->toBe($expected)
        ->and(lastFilterOptions([$filter]))->toBe($expected)
        ->and(lastFilterOptions([(new FilterEnumSelect('name'))->dataSource(FilterOptionsPlain::cases())]))
        ->toBe([['value' => 'yes', 'label' => 'yes']]);
});

it('resolves a dependent data source with the current value of the other filter', function (mixed $value, mixed $received) {
    $seen = 'not called';

    lastFilterOptions([
        new FilterSelect('category'),
        (new FilterSelect('name'))->depends(['category'])->dataSource(function (array $depends) use (&$seen) {
            $seen = $depends;

            return [];
        }),
    ], ['filters' => ['category' => ['type' => 'select', 'value' => $value]]]);

    expect($seen)->toBe(['category' => $received]);
})->with([
    'a value' => ['7', '7'],
    'a shape a select does not accept' => [['a' => ['b']], null],
]);

it('flattens grouped options', function () {
    $options = lastFilterOptions([
        (new FilterMultiSelect('name'))
            ->dataSource([
                ['label' => 'Fish', 'options' => [['id' => 1, 'name' => 'Sushi']]],
                ['label' => 'Baked', 'options' => [['id' => 4, 'name' => 'Pizza']]],
            ])
            ->optionValue('id')
            ->optionLabel('name'),
    ]);

    expect($options)->toBe([['value' => 1, 'label' => 'Sushi'], ['value' => 4, 'label' => 'Pizza']]);
});

it('sends null when the filter has no list of options', function (FilterBase $filter) {
    expect(lastFilterOptions([$filter]))->toBeNull();
})->with([
    'text' => [new FilterInputText('name')],
    'select without a data source' => [new FilterSelect('name')],
    'enum without cases' => [new FilterEnumSelect('name')],
]);
