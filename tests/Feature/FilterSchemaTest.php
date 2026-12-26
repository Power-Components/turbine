<?php

namespace PowerComponents\Turbine\Tests\Feature;

use PowerComponents\Turbine\{Column, Response};
use PowerComponents\Turbine\Components\Filters\{FilterBase, FilterBoolean, FilterInputText, FilterNumber, FilterSelect};
use PowerComponents\Turbine\Response\GridResponse;
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

/**
 * @param  list<Column>  $columns
 * @param  array<string, mixed>  $filters
 */
function filterSchemaGrid(FilterBase $filter, array $columns = [], array $filters = []): GridResponse
{
    return Response::make(new ArrayGridContext(
        state: State::fromArray([
            'primaryKey' => 'id',
            'tableName' => 'dishes',
            'sortField' => 'id',
            'filters' => $filters,
            'setUp' => ['footer' => ['perPage' => 5, 'pageName' => 'page']],
        ]),
        datasourceResolver: fn () => Dish::query(),
        fields: turbineFields(),
        columns: $columns,
        filters: [$filter],
    ))->envelope();
}

it('sends the operators the server accepts, in the declared order', function (FilterInputText $filter, array $expected) {
    expect(filterSchemaGrid($filter)->filters[0]->operators)->toBe($expected);
})->with([
    'all by default' => [new FilterInputText('name'), FilterInputText::getInputTextOperators()],
    'a declared subset' => [(new FilterInputText('name'))->operators(['is_empty', 'is']), ['is_empty', 'is', 'contains']],
    'without the unknown ones' => [(new FilterInputText('name'))->operators(['is', 'drop']), ['is', 'contains']],
]);

it('applies every operator it sends', function () {
    $filter = new FilterInputText('name');
    $rows = fn (string $operator): array => filterSchemaGrid($filter, filters: [
        'name' => ['type' => 'input_text', 'value' => 'Sushi', 'op' => $operator],
    ])->data;

    foreach (filterSchemaGrid($filter)->filters[0]->operators as $operator) {
        $matchesSushi = ! in_array($operator, ['contains_not', 'is_not', 'is_empty', 'is_null', 'is_blank'], true);

        expect(in_array('Sushi', array_column($rows($operator), 'name'), true))->toBe($matchesSushi, $operator);
    }
});

it('sends the labels of a boolean filter as options that filter', function () {
    $filter = (new FilterBoolean('in_stock'))->label('Available', 'Sold out');
    $options = filterSchemaGrid($filter)->filters[0]->options;

    expect($options)->toBe([
        ['value' => 'true', 'label' => 'Available'],
        ['value' => 'false', 'label' => 'Sold out'],
    ]);

    foreach ($options as $option) {
        $expected = Dish::query()->where('in_stock', $option['value'] === 'true')->orderBy('id')->pluck('id')->all();
        $rows = filterSchemaGrid($filter, filters: ['in_stock' => ['type' => 'boolean', 'value' => $option['value']]])->data;

        expect(array_column($rows, 'id'))->toBe($expected)->not->toBeEmpty();
    }
});

it('names a filter after its column', function (FilterBase $filter, string $title) {
    $columns = [Column::make('Category ID', 'category_id'), Column::make('Category', 'category_name', 'categories.name')];

    expect(filterSchemaGrid($filter, $columns)->filters[0]->title)->toBe($title);
})->with([
    'the column over the SQL field' => [new FilterSelect('category_name', 'category_id'), 'Category'],
    'the SQL name of the column' => [new FilterSelect('categories.name'), 'Category'],
    'the SQL field when the column is unknown' => [new FilterSelect('other', 'category_id'), 'Category ID'],
    'no column' => [new FilterSelect('price'), ''],
]);

it('sends placeholders', function (FilterBase $filter, array|string|null $expected) {
    $columns = [Column::make('Name', 'name')->placeholder('Any dish'), Column::make('Price', 'price')->placeholder('Any price')];

    expect(filterSchemaGrid($filter, $columns)->filters[0]->placeholder)->toBe($expected);
})->with([
    'of the text filter' => [(new FilterInputText('name'))->placeholder('Dish name'), 'Dish name'],
    'of its column' => [new FilterInputText('name'), 'Any dish'],
    'of the number range' => [(new FilterNumber('price'))->placeholder('From', 'To'), ['min' => 'From', 'max' => 'To']],
    'none' => [new FilterNumber('price'), null],
]);

it('sends the type and the alignment of a column', function () {
    $columns = filterSchemaGrid(new FilterSelect('name'), [
        Column::make('Price', 'price')->type('number')->align('right'),
        Column::make('Name', 'name'),
    ])->columns;

    expect($columns[0]->all())->toMatchArray(['type' => 'number', 'align' => 'right'])
        ->and($columns[1]->all())->toMatchArray(['type' => null, 'align' => 'left']);
});
