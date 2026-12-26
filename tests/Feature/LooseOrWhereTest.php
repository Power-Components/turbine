<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Closure;
use Illuminate\Support\Facades\DB;
use PowerComponents\Turbine\{Column, Fields, Response};
use PowerComponents\Turbine\Commands\EditCell;
use PowerComponents\Turbine\Components\Filters\FilterNumber;
use PowerComponents\Turbine\Export\ExportEngine;
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

// 1 Sushi 30, 2 Pastel de Nata 10, 3 Pastel de Belém 20, 4 Pizza 45, 5 Coxinha 8

dataset('datasources with a loose or', [
    'Eloquent' => [fn () => Dish::query()->where('name', 'Sushi')->orWhere('name', 'Pizza')->orWhere('name', 'Pastel de Nata')],
    'query builder' => [fn () => DB::table('dishes')->where('name', 'Sushi')->orWhere('name', 'Pizza')->orWhere('name', 'Pastel de Nata')],
    'raw' => [fn () => Dish::query()->whereRaw('name = ? or name = ? or name = ?', ['Sushi', 'Pizza', 'Pastel de Nata'])],
]);

/** @param  array<string, mixed>  $state */
function shownNames(array $state, Closure $datasource): array
{
    $context = turbineContext($state, $datasource, [new FilterNumber('price')]);

    return array_column(Response::make($context)->toArray()['data'], 'name');
}

it('searches and filters only inside the rows of the datasource', function (Closure $datasource) {
    expect(shownNames([], $datasource))->toBe(['Sushi', 'Pastel de Nata', 'Pizza'])
        ->and(shownNames(['search' => 'pastel'], $datasource))->toBe(['Pastel de Nata'])
        ->and(shownNames(['filters' => ['price' => ['type' => 'number', 'value' => ['start' => 40]]]], $datasource))->toBe(['Pizza'])
        ->and(shownNames(['search' => 'coxinha'], $datasource))->toBe([]);
})->with('datasources with a loose or');

it('exports only the selected rows', function (Closure $datasource) {
    $export = fn (ArrayGridContext $context, array $keys) => (new ExportEngine())
        ->prepareDataset($context, ['selectedKeys' => $keys], selected: true)
        ->pluck('name')->all();

    expect($export(turbineContext([], $datasource), [4]))->toBe(['Pizza'])
        ->and($export(turbineContext(['search' => 'pastel'], $datasource), [2, 4, 5]))->toBe(['Pastel de Nata']);
})->with('datasources with a loose or');

it('exports only the selected rows when transformQuery() has a loose or', function () {
    $context = new ArrayGridContext(
        state: State::fromArray(['tableName' => 'dishes']),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id')->add('name'),
        columns: [Column::make('Name', 'name')],
        transformQueryResolver: fn ($query) => $query->where('name', 'Sushi')->orWhere('name', 'Pizza'),
    );

    $export = fn (array $keys) => (new ExportEngine())->prepareDataset($context, ['selectedKeys' => $keys], selected: true)->pluck('name')->all();

    expect($export([1]))->toBe(['Sushi'])
        ->and($export([4]))->toBe(['Pizza']);
});

it('edits the row the user clicked, and none outside the grid', function (Closure $datasource, ?Closure $transformQuery) {
    $column = Column::make('Name', 'name');
    $column->pluginData['inlineEdit'] = ['editor' => 'text'];

    $context = new ArrayGridContext(
        state: State::fromArray(['tableName' => 'dishes']),
        datasourceResolver: $datasource,
        fields: (new Fields())->add('id')->add('name'),
        columns: [$column],
        transformQueryResolver: $transformQuery,
    );

    expect(EditCell::make()->execute($context, 'name', 5, 'Changed')->ok)->toBeFalse()
        ->and(EditCell::make()->execute($context, 'name', 4, 'Calzone')->ok)->toBeTrue()
        ->and(Dish::query()->orderBy('id')->pluck('name')->all())->toBe(['Sushi', 'Pastel de Nata', 'Pastel de Belém', 'Calzone', 'Coxinha']);
})->with([
    'datasource()' => [fn () => Dish::query()->where('name', 'Sushi')->orWhere('name', 'Pizza'), null],
    'transformQuery()' => [fn () => Dish::query(), fn ($query) => $query->where('name', 'Sushi')->orWhere('name', 'Pizza')],
]);

it('does not touch the query the datasource keeps', function () {
    $query = Dish::query()->where('price', '>', 9)->orWhere('name', 'Coxinha');
    $sql = $query->toSql();

    expect(shownNames(['search' => 'pastel'], fn () => $query))->toBe(['Pastel de Nata', 'Pastel de Belém'])
        ->and($query->toSql())->toBe($sql)
        ->and($query->getBindings())->toBe([9, 'Coxinha']);
});

it('narrows the rows of datasource() and transformQuery() with the search', function (Closure $datasource, Closure $transformQuery, array $shown, array $found) {
    $names = function (array $state) use ($datasource, $transformQuery): array {
        $context = new ArrayGridContext(
            state: State::fromArray(['tableName' => 'dishes', 'sortField' => 'id', ...$state]),
            datasourceResolver: $datasource,
            fields: turbineFields(),
            columns: turbineColumns(),
            transformQueryResolver: $transformQuery,
        );

        $export = fn (array $keys) => (new ExportEngine())->prepareDataset($context, ['selectedKeys' => $keys], selected: $keys !== [])->pluck('name')->all();
        $exported = $export([]);

        if (! isset($state['search'])) {
            expect($export([4]))->toBe(['Pizza']);
        }

        expect(array_column(Response::make($context)->toArray()['data'], 'name'))->toBe($exported);

        return $exported;
    };

    expect($names([]))->toBe($shown)
        ->and($names(['search' => 'pastel']))->toBe($found);
})->with([
    'loose or' => [
        fn () => Dish::query()->where('price', '>', 9),
        fn ($query) => $query->where('name', 'Pastel de Nata')->orWhere('name', 'Pizza')->orWhere('name', 'Coxinha'),
        ['Pastel de Nata', 'Pizza'],
        ['Pastel de Nata'],
    ],
    'raw or' => [
        fn () => DB::table('dishes')->where('price', '>', 9),
        fn ($query) => $query->whereRaw('name = ? or name = ?', ['Pastel de Nata', 'Pizza']),
        ['Pastel de Nata', 'Pizza'],
        ['Pastel de Nata'],
    ],
    'more rows than the datasource' => [
        fn () => Dish::query()->where('price', '<', 15)->where('in_stock', true),
        fn ($query) => $query->orWhere('price', 45),
        ['Pastel de Nata', 'Pizza'],
        ['Pastel de Nata'],
    ],
    'only the hook has conditions' => [
        fn () => Dish::query(),
        fn ($query) => $query->orWhere('price', 45)->orWhere('price', 10),
        ['Pastel de Nata', 'Pizza'],
        ['Pastel de Nata'],
    ],
    'not' => [
        fn () => Dish::query()->where('name', 'Pizza'),
        fn ($query) => $query->orWhereNot('price', '>', 10),
        ['Pastel de Nata', 'Pizza', 'Coxinha'],
        ['Pastel de Nata'],
    ],
    'another query' => [
        fn () => Dish::query()->where('price', '>', 9),
        fn ($query) => DB::query()->fromSub($query->reorder(), 'dishes')->where('name', 'Pastel de Nata')->orWhere('name', 'Pizza')->orderBy('id'),
        ['Pastel de Nata', 'Pizza'],
        ['Pastel de Nata'],
    ],
]);

it('keeps the raw condition of a column inside the search', function () {
    $column = Column::make('Price', 'price');
    $column->rawQueries[] = ['method' => 'whereRaw', 'sql' => 'price = ? or price = ?', 'bindings' => [10, 45]];

    $context = new ArrayGridContext(
        state: State::fromArray(['tableName' => 'dishes', 'search' => 'pastel']),
        datasourceResolver: fn () => Dish::query(),
        fields: turbineFields(),
        columns: [Column::make('Name', 'name')->searchable(), $column],
    );

    expect(array_column(Response::make($context)->toArray()['data'], 'name'))->toBe(['Pastel de Nata']);
});
