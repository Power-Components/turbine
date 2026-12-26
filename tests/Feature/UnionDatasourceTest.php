<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Closure;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use PowerComponents\Turbine\{Column, Fields, Response, Turbine};
use PowerComponents\Turbine\Commands\EditCell;
use PowerComponents\Turbine\Components\Filters\FilterNumber;
use PowerComponents\Turbine\DataSource\ProcessDataSource;
use PowerComponents\Turbine\Export\ExportEngine;
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

// 1 Sushi 30, 2 Pastel de Nata 10, 3 Pastel de Belém 20, 4 Pizza 45, 5 Coxinha 8

class TrashableDish extends Dish
{
    use SoftDeletes;
}

dataset('unions', [
    'Eloquent' => [fn () => Dish::query()->select('id', 'name', 'price')->whereIn('id', [1, 2])
        ->union(Dish::query()->select('id', 'name', 'price')->whereIn('id', [3, 4]))],
    'query builder' => [fn () => DB::table('dishes')->select('id', 'name', 'price')->whereIn('id', [1, 2])
        ->union(DB::table('dishes')->select('id', 'name', 'price')->whereIn('id', [3, 4]))],
]);

it('searches, filters, sorts and counts every part of a union', function (Closure $datasource) {
    $page = fn (array $state) => Response::make(turbineContext($state, $datasource, [new FilterNumber('price')]))->toArray();
    $names = fn (array $state) => array_column($page($state)['data'], 'name');

    expect($names([]))->toBe(['Sushi', 'Pastel de Nata', 'Pastel de Belém', 'Pizza'])
        ->and($names(['sortField' => 'price', 'sortDirection' => 'desc']))->toBe(['Pizza', 'Sushi', 'Pastel de Belém', 'Pastel de Nata'])
        ->and($names(['search' => 'pastel']))->toBe(['Pastel de Nata', 'Pastel de Belém'])
        ->and($names(['search' => 'coxinha']))->toBe([])
        ->and($names(['filters' => ['price' => ['type' => 'number', 'value' => ['start' => 25]]]]))->toBe(['Sushi', 'Pizza'])
        ->and($page(['search' => 'pastel', 'setUp' => ['footer' => ['perPage' => 1, 'pageName' => 'page']]])['meta']->pagination->total)->toBe(2);
})->with('unions');

it('exports only the selected rows of a union', function (Closure $datasource) {
    $context = turbineContext(['tableName' => 'my-grid'], $datasource);
    $context->setCurrentTable('');
    Response::make($context)->toArray();

    expect((new ExportEngine())->prepareDataset($context, ['selectedKeys' => [3]], selected: true)->pluck('name')->all())->toBe(['Pastel de Belém']);
})->with('unions');

it('keeps the order and the limit of a union', function () {
    $union = fn () => DB::table('dishes')->select('id', 'name')->where('id', 1)->union(DB::table('dishes')->select('id', 'name')->where('id', '>', 2));
    $names = fn (Closure $datasource) => ProcessDataSource::make(turbineContext([], $datasource))->resolveDatasource()->pluck('name')->all();

    expect($names(fn () => $union()->orderByDesc('name')))->toBe(['Sushi', 'Pizza', 'Pastel de Belém', 'Coxinha'])
        ->and($names(fn () => $union()->orderBy('name')->limit(2)))->toEqualCanonicalizing(['Coxinha', 'Pastel de Belém']);
});

it('edits a row of any part of a union, and none outside it', function () {
    $column = Column::make('Name', 'name');
    $column->pluginData['inlineEdit'] = ['editor' => 'text'];

    $context = Turbine::make()
        ->datasource(fn () => Dish::query()->where('id', 1)->union(Dish::query()->where('id', 4)))
        ->columns([$column])
        ->tableName('dishes')
        ->context();

    expect(EditCell::make()->execute($context, 'name', 5, 'Changed')->ok)->toBeFalse()
        ->and(EditCell::make()->execute($context, 'name', 4, 'Calzone')->ok)->toBeTrue()
        ->and(Dish::query()->orderBy('id')->pluck('name')->all())->toBe(['Sushi', 'Pastel de Nata', 'Pastel de Belém', 'Calzone', 'Coxinha']);
});

it('refuses to delete through a union', function (Closure $datasource) {
    $query = ProcessDataSource::make(turbineContext([], $datasource))->resolveDatasource();

    expect(fn () => DB::transaction(fn () => $query->where('id', 1)->delete()))->toThrow(QueryException::class)
        ->and(Dish::query()->count())->toBe(5);
})->with('unions');

it('keeps the trash state of a union', function () {
    Schema::table('dishes', fn (Blueprint $table) => $table->softDeletes());
    TrashableDish::query()->whereIn('id', [1, 4])->delete();

    $names = fn (string $softDeletes) => array_column(Response::make(new ArrayGridContext(
        state: new State(sortField: 'id', softDeletes: $softDeletes, tableName: 'dishes'),
        datasourceResolver: fn () => TrashableDish::query()->select('id', 'name')->whereIn('id', [1, 2])
            ->union(TrashableDish::query()->select('id', 'name')->whereIn('id', [3, 4])),
        fields: (new Fields())->add('id')->add('name'),
        columns: [Column::make('Id', 'id'), Column::make('Name', 'name')],
    ))->toArray()['data'], 'name');

    expect($names(''))->toBe(['Pastel de Nata', 'Pastel de Belém'])
        ->and($names('withTrashed'))->toBe(['Sushi', 'Pastel de Nata', 'Pastel de Belém']);
});
