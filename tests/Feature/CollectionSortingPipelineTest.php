<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Illuminate\Support\Collection;
use PowerComponents\Turbine\{Column, Fields};
use PowerComponents\Turbine\DataSource\Processors\Collection\Pipelines\Sorting as CollectionSorting;
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};

function collectionSortingRows(): Collection
{
    return collect([
        ['id' => 1, 'name' => 'Sushi', 'price' => 30, 'in_stock' => true],
        ['id' => 2, 'name' => 'Coxinha', 'price' => 8, 'in_stock' => false],
        ['id' => 3, 'name' => 'Pizza', 'price' => 45, 'in_stock' => true],
        ['id' => 4, 'name' => 'Pastel', 'price' => 20, 'in_stock' => false],
    ]);
}

function collectionSortingContext(array $statePayload = [], ?array $columns = null): ArrayGridContext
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
        datasourceResolver: fn () => collectionSortingRows(),
        fields: (new Fields())->add('id')->add('name')->add('price')->add('in_stock'),
        columns: $columns,
    );
}

it('sorts a collection by single field ascending and descending', function () {
    $asc = (new CollectionSorting(collectionSortingContext([
        'sortField' => 'price',
        'sortDirection' => 'asc',
    ])))->handle(collectionSortingRows(), fn (Collection $c) => $c);

    $desc = (new CollectionSorting(collectionSortingContext([
        'sortField' => 'price',
        'sortDirection' => 'desc',
    ])))->handle(collectionSortingRows(), fn (Collection $c) => $c);

    expect($asc->pluck('name')->values()->all())->toBe(['Coxinha', 'Pastel', 'Sushi', 'Pizza'])
        ->and($desc->pluck('name')->values()->all())->toBe(['Pizza', 'Sushi', 'Pastel', 'Coxinha']);
});

it('sorts a collection with multi-sort and custom sortCallbacks', function () {
    $multi = (new CollectionSorting(collectionSortingContext([
        'multiSort' => true,
        'sortField' => 'in_stock',
        'sortArray' => ['in_stock' => 'asc', 'price' => 'desc'],
    ])))->handle(collectionSortingRows(), fn (Collection $c) => $c);

    expect($multi->pluck('name')->values()->all())->toBe(['Pastel', 'Coxinha', 'Pizza', 'Sushi']);

    $nameCol = Column::make('Name', 'name')->sortUsing(
        fn (Collection $c, string $dir): Collection => $c->sortBy(
            fn (array $row): int => strlen($row['name']),
            SORT_REGULAR,
            $dir === 'desc',
        )
    );

    $callbackResult = (new CollectionSorting(collectionSortingContext([
        'sortField' => 'name',
        'sortDirection' => 'asc',
    ], [Column::make('Id', 'id')->sortable(), $nameCol])))->handle(collectionSortingRows(), fn (Collection $c) => $c);

    expect($callbackResult->pluck('name')->values()->all())->toBe(['Sushi', 'Pizza', 'Pastel', 'Coxinha']);
});

it('leaves collection untouched on blank or undeclared single sortField and skips undeclared keys in multi-sort', function () {
    $blank = (new CollectionSorting(collectionSortingContext(['sortField' => ''])))
        ->handle(collectionSortingRows(), fn (Collection $c) => $c);

    $undeclared = (new CollectionSorting(collectionSortingContext(['sortField' => 'unknown_col', 'sortDirection' => 'desc'])))
        ->handle(collectionSortingRows(), fn (Collection $c) => $c);

    $multiWithInvalid = (new CollectionSorting(collectionSortingContext([
        'multiSort' => true,
        'sortField' => 'price',
        'sortArray' => ['unknown_col' => 'desc', 'price' => 'asc'],
    ])))->handle(collectionSortingRows(), fn (Collection $c) => $c);

    expect($blank->pluck('id')->all())->toBe([1, 2, 3, 4])
        ->and($undeclared->pluck('id')->all())->toBe([1, 2, 3, 4])
        ->and($multiWithInvalid->pluck('name')->values()->all())->toBe(['Coxinha', 'Pastel', 'Sushi', 'Pizza']);
});
