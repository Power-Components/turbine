<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Illuminate\Support\Facades\DB;
use PowerComponents\Turbine\{Column, Fields};
use PowerComponents\Turbine\DataSource\Processors\Database\Pipelines\SelectColumns;
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

function selectColumnsContext(array $columns, array $stateOverrides = []): ArrayGridContext
{
    $context = new ArrayGridContext(
        state: State::fromArray(array_merge([
            'primaryKey' => 'id',
            'tableName' => 'dishes',
            'columns' => $columns,
        ], $stateOverrides)),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id')->add('name')->add('price')->add('in_stock'),
        columns: $columns,
    );

    $context->setCurrentTable('dishes');

    return $context;
}

it('prunes forceHidden searchable columns from SELECT while keeping visible columns and primaryKey', function () {
    $columns = [
        Column::make('Id', 'id'),
        Column::make('Name', 'name')->searchable(),
        Column::make('Price', 'price')->hidden()->searchable(),
        Column::make('In stock', 'in_stock'),
    ];

    $query = (new SelectColumns(selectColumnsContext($columns)))
        ->handle(Dish::query(), fn ($q) => $q);

    expect($query->getQuery()->columns)->toBe(['id', 'name', 'in_stock'])
        ->and($query->first()->name)->toBe('Sushi');
});

it('skips column pruning during export or when pruneHiddenColumns is disabled', function () {
    $columns = [
        Column::make('Id', 'id'),
        Column::make('Name', 'name'),
        Column::make('Price', 'price')->hidden()->searchable(),
    ];

    $exportQuery = (new SelectColumns(selectColumnsContext($columns), isExport: true))
        ->handle(Dish::query(), fn ($q) => $q);

    $context = selectColumnsContext($columns);
    $disabledState = $context->state();
    $disabledContext = new ArrayGridContext(
        state: new State(
            columns: $disabledState->columns,
            primaryKey: 'id',
            pruneHiddenColumns: false,
            tableName: 'dishes',
        ),
        datasourceResolver: fn () => Dish::query(),
        fields: new Fields(),
        columns: $columns,
    );
    $disabledContext->setCurrentTable('dishes');

    $disabledQuery = (new SelectColumns($disabledContext))
        ->handle(Dish::query(), fn ($q) => $q);

    expect($exportQuery->getQuery()->columns)->toBeNull()
        ->and($disabledQuery->getQuery()->columns)->toBeNull();
});

it('skips pruning when the query already defines explicit columns or joins', function () {
    $columns = [
        Column::make('Id', 'id'),
        Column::make('Price', 'price')->hidden()->searchable(),
    ];

    $withSelect = (new SelectColumns(selectColumnsContext($columns)))
        ->handle(Dish::query()->select(['id', 'price']), fn ($q) => $q);

    $withJoin = (new SelectColumns(selectColumnsContext($columns)))
        ->handle(DB::table('dishes')->join('dishes as d2', 'dishes.id', '=', 'd2.id'), fn ($q) => $q);

    expect($withSelect->getQuery()->columns)->toBe(['id', 'price'])
        ->and($withJoin->columns)->toBeNull();
});

it('keeps primaryKey and columns referenced by visible columns or dotted fields', function () {
    $columns = [
        Column::make('Id', 'id')->hidden()->searchable(),
        Column::make('Name', 'name')->contentClassField('price'),
        Column::make('Price', 'price')->hidden()->searchable(),
        Column::make('Joined Stock', 'dishes.in_stock')->hidden()->searchable(),
    ];

    $query = (new SelectColumns(selectColumnsContext($columns)))
        ->handle(Dish::query(), fn ($q) => $q);

    // price is reserved by Name's contentClassField; dishes.in_stock is dotted; id is re-added as primaryKey.
    expect($query->getQuery()->columns)->toEqualCanonicalizing(['id', 'name', 'price', 'in_stock']);
});

it('keeps primaryKey in SELECT when another hidden searchable column is pruned alongside a hidden primaryKey', function () {
    $columns = [
        Column::make('Id', 'id')->hidden()->searchable(),
        Column::make('Name', 'name'),
        Column::make('Price', 'price')->hidden()->searchable(),
        Column::make('In stock', 'in_stock'),
    ];

    $query = (new SelectColumns(selectColumnsContext($columns)))
        ->handle(Dish::query(), fn ($q) => $q);

    expect($query->getQuery()->columns)->toBe(['name', 'in_stock', 'id']);
});

it('passes non-query inputs through untouched', function () {
    $columns = [Column::make('Price', 'price')->hidden()->searchable()];
    $collection = collect([['id' => 1, 'price' => 10]]);

    $result = (new SelectColumns(selectColumnsContext($columns)))
        ->handle($collection, fn ($value) => $value);

    expect($result)->toBe($collection);
});
