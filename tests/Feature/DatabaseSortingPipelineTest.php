<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PowerComponents\Turbine\{Column, Fields};
use PowerComponents\Turbine\DataSource\Processors\Database\Pipelines\Sorting as DatabaseSorting;
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

function databaseSortingContext(array $statePayload = [], ?array $columns = null): ArrayGridContext
{
    $columns ??= [
        Column::make('Id', 'id')->sortable(),
        Column::make('Name', 'name')->sortable(),
        Column::make('Price', 'price')->sortable(),
        Column::make('In stock', 'in_stock')->sortable(),
    ];

    return new ArrayGridContext(
        state: State::fromArray(array_merge([
            'primaryKey' => 'id',
            'tableName' => 'dishes',
        ], $statePayload)),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id')->add('name')->add('price')->add('in_stock'),
        columns: $columns,
    );
}

it('applies single-column sorting on an eloquent query', function () {
    $query = (new DatabaseSorting(databaseSortingContext([
        'sortField' => 'price',
        'sortDirection' => 'desc',
    ])))->handle(Dish::query(), fn ($q) => $q);

    expect($query->pluck('name')->all())->toBe(['Pizza', 'Sushi', 'Pastel de Belém', 'Pastel de Nata', 'Coxinha']);
});

it('applies multi-column sorting in declared order', function () {
    $query = (new DatabaseSorting(databaseSortingContext([
        'multiSort' => true,
        'sortField' => 'in_stock',
        'sortArray' => ['in_stock' => 'asc', 'price' => 'desc'],
    ])))->handle(Dish::query(), fn ($q) => $q);

    expect($query->pluck('name')->all())->toBe(['Pastel de Belém', 'Coxinha', 'Pizza', 'Sushi', 'Pastel de Nata']);
});

it('invokes custom sortCallback with sanitized direction for single and multi sort', function () {
    $receivedSingle = null;
    $priceCol = Column::make('Price', 'price')->sortUsing(function ($query, string $direction) use (&$receivedSingle): void {
        $receivedSingle = $direction;
        $query->orderBy('price', $direction);
    });

    $singleQuery = (new DatabaseSorting(databaseSortingContext([
        'sortField' => 'price',
        'sortDirection' => 'desc; DROP TABLE dishes',
    ], [Column::make('Id', 'id')->sortable(), $priceCol])))->handle(Dish::query(), fn ($q) => $q);

    expect($receivedSingle)->toBe('asc')
        ->and($singleQuery->pluck('name')->first())->toBe('Coxinha');

    $receivedMulti = [];
    $nameCol = Column::make('Name', 'name')->sortUsing(function ($query, string $direction) use (&$receivedMulti): void {
        $receivedMulti['name'] = $direction;
        $query->orderBy('name', $direction);
    });

    $multiQuery = (new DatabaseSorting(databaseSortingContext([
        'multiSort' => true,
        'sortField' => 'name',
        'sortArray' => ['name' => 'DESC', 'price' => 'bogus'],
    ], [$nameCol, Column::make('Price', 'price')->sortable()])))->handle(Dish::query(), fn ($q) => $q);

    expect($receivedMulti)->toBe(['name' => 'desc'])
        ->and($multiQuery->pluck('name')->first())->toBe('Sushi');
});

it('ignores undeclared sort fields and skips multi-sort if any field is invalid', function () {
    $single = (new DatabaseSorting(databaseSortingContext([
        'sortField' => 'evil_col',
        'sortDirection' => 'desc',
    ])))->handle(Dish::query(), fn ($q) => $q);

    $multi = (new DatabaseSorting(databaseSortingContext([
        'multiSort' => true,
        'sortField' => 'price',
        'sortArray' => ['price' => 'desc', 'evil_col' => 'asc'],
    ])))->handle(Dish::query(), fn ($q) => $q);

    expect($single->getQuery()->orders)->toBeNull()
        ->and($multi->getQuery()->orders)->toBeNull();
});

it('passes non-query inputs through untouched', function () {
    $collection = collect([['id' => 2], ['id' => 1]]);

    $result = (new DatabaseSorting(databaseSortingContext(['sortField' => 'id', 'sortDirection' => 'asc'])))
        ->handle($collection, fn ($value) => $value);

    expect($result)->toBe($collection);
});

it('orders tied rows by the model key in the sort direction', function () {
    $query = (new DatabaseSorting(databaseSortingContext([
        'sortField' => 'in_stock',
        'sortDirection' => 'desc',
    ])))->handle(Dish::query(), fn ($q) => $q);

    expect(last($query->getQuery()->orders))->toBe(['column' => 'dishes.id', 'direction' => 'desc'])
        ->and($query->pluck('name')->all())->toBe(['Pizza', 'Pastel de Nata', 'Sushi', 'Coxinha', 'Pastel de Belém']);
});

it('orders tied rows by the model key after a multi-column sort', function () {
    $query = (new DatabaseSorting(databaseSortingContext([
        'multiSort' => true,
        'sortField' => 'in_stock',
        'sortDirection' => 'desc',
        'sortArray' => ['in_stock' => 'asc'],
    ])))->handle(Dish::query(), fn ($q) => $q);

    expect($query->pluck('name')->all())->toBe(['Coxinha', 'Pastel de Belém', 'Pizza', 'Pastel de Nata', 'Sushi']);
});

it('qualifies the key with the table alias', function () {
    $query = (new DatabaseSorting(databaseSortingContext([
        'sortField' => 'price',
        'sortDirection' => 'asc',
    ])))->handle(Dish::query()->from('dishes as d'), fn ($q) => $q);

    expect(last($query->getQuery()->orders))->toBe(['column' => 'd.id', 'direction' => 'asc'])
        ->and($query->pluck('name')->first())->toBe('Coxinha');
});

it('leaves the order alone when the key cannot or need not break ties', function (\Closure $datasource, string $sortField) {
    $query = (new DatabaseSorting(databaseSortingContext([
        'sortField' => $sortField,
        'sortDirection' => 'desc',
    ])))->handle($datasource(), fn ($q) => $q);

    $orders = $query instanceof Builder ? $query->orders : $query->getQuery()->orders;

    expect($orders)->toHaveCount(1);
})->with([
    'already sorted by the key' => [fn () => Dish::query(), 'id'],
    'distinct' => [fn () => Dish::query()->distinct(), 'name'],
    'grouped' => [fn () => Dish::query()->select('in_stock')->groupBy('in_stock'), 'in_stock'],
    'query builder' => [fn () => DB::table('dishes'), 'price'],
]);
