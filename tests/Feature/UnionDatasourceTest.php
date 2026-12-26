<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Closure;
use Illuminate\Database\Eloquent\{Model, SoftDeletes};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use LogicException;
use PowerComponents\Turbine\{Column, Fields, Response, Turbine};
use PowerComponents\Turbine\Commands\EditCell;
use PowerComponents\Turbine\Components\Filters\{FilterInputText, FilterNumber};
use PowerComponents\Turbine\DataSource\ProcessDataSource;
use PowerComponents\Turbine\Export\ExportEngine;
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

// 1 Sushi 30, 2 Pastel de Nata 10, 3 Pastel de Belém 20, 4 Pizza 45, 5 Coxinha 8

class TrashableDish extends Dish
{
    use SoftDeletes;
}

class Drink extends Model
{
    public $timestamps = false;
}

class TrashableDrink extends Drink
{
    use SoftDeletes;

    protected $table = 'drinks';
}

/** Ids 4 and 5 also exist in `dishes`, 9 does not. */
function createDrinks(): void
{
    Schema::dropIfExists('drinks');
    Schema::create('drinks', function (Blueprint $table) {
        $table->id();
        $table->string('label');
        $table->string('brand');
        $table->softDeletes();
    });

    DB::table('drinks')->insert([
        ['id' => 4, 'label' => 'Water', 'brand' => 'Fonte'],
        ['id' => 5, 'label' => 'Juice', 'brand' => 'Pomar'],
        ['id' => 9, 'label' => 'Tea', 'brand' => 'Folha'],
    ]);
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

it('changes and deletes the rows of every part of a union, and no other', function (Closure $datasource) {
    $rows = fn () => ProcessDataSource::make(turbineContext([], $datasource))->resolveDatasource();

    expect($rows()->whereIn('id', [1, 4, 5])->update(['price' => 1]))->toBe(2)
        ->and(Dish::query()->where('price', 1)->orderBy('id')->pluck('id')->all())->toBe([1, 4])
        ->and($rows()->where('name', 'like', 'Pastel%')->delete())->toBe(2)
        ->and(Dish::query()->orderBy('id')->pluck('id')->all())->toBe([1, 4, 5]);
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
        ->and($names('withTrashed'))->toBe(['Sushi', 'Pastel de Nata', 'Pastel de Belém', 'Pizza'])
        ->and($names('onlyTrashed'))->toBe(['Sushi', 'Pizza']);
});

it('filters, searches and sorts by columns the union does not select', function (Closure $datasource) {
    $column = Column::make('Price', 'price')->sortable();
    $column->rawQueries[] = ['method' => 'whereRaw', 'sql' => 'dishes.price < ?', 'bindings' => [40]];

    $names = fn (array $state) => array_column(Response::make(new ArrayGridContext(
        state: State::fromArray(['tableName' => 'dishes', 'sortField' => 'price', ...$state]),
        datasourceResolver: $datasource,
        fields: turbineFields(),
        columns: [Column::make('Name', 'name', 'dishes.name')->searchable(), Column::make('Stock', 'in_stock')->searchable()->hidden(), $column],
        filters: [new FilterNumber('dishes.price'), new FilterNumber('price')],
    ))->toArray()['data'], 'name');

    expect($names([]))->toBe(['Pastel de Nata', 'Pastel de Belém', 'Sushi'])
        ->and($names(['sortField' => 'id']))->toEqualCanonicalizing(['Sushi', 'Pastel de Nata', 'Pastel de Belém'])
        ->and($names(['search' => 'pastel']))->toBe(['Pastel de Nata', 'Pastel de Belém'])
        ->and($names(['filters' => ['price' => ['type' => 'number', 'value' => ['start' => 15]]]]))->toBe(['Pastel de Belém', 'Sushi']);
})->with([
    'Eloquent' => [fn () => Dish::query()->select('id', 'name')->whereIn('id', [1, 2])
        ->union(Dish::query()->select('id', 'name')->whereIn('id', [3, 4]))],
    'query builder' => [fn () => DB::table('dishes')->select('dishes.id', 'dishes.name')->where('id', 1)->orWhere('id', 2)
        ->unionAll(DB::table('dishes')->select('id', 'name')->where('id', 4)->orWhere('id', 3))],
    'raw select' => [fn () => Dish::query()->selectRaw("dishes.id, coalesce(dishes.name, 'a, b') as name")->whereIn('id', [1, 2])
        ->union(Dish::query()->selectRaw('id, name')->whereIn('id', [3])->union(Dish::query()->selectRaw('id, name')->where('id', 4)))],
    'every column' => [fn () => Dish::query()->whereIn('id', [1, 2])->union(DB::table('dishes')->whereIn('id', [3, 4]))],
]);

it('finds a joined column by the name its parts use', function (array $select) {
    Schema::dropIfExists('kinds');
    Schema::create('kinds', function (Blueprint $table) {
        $table->integer('dish_id');
        $table->string('name');
    });
    DB::table('kinds')->insert([['dish_id' => 1, 'name' => 'fish'], ['dish_id' => 2, 'name' => 'sweet'], ['dish_id' => 3, 'name' => 'sweet']]);

    $part = fn (array $ids) => Dish::query()->join('kinds', 'kinds.dish_id', '=', 'dishes.id')->select($select)->whereIn('dishes.id', $ids);
    $names = fn (array $state) => array_column(Response::make(new ArrayGridContext(
        state: State::fromArray(['tableName' => 'dishes', 'sortField' => 'kinds.name', ...$state]),
        datasourceResolver: fn () => $part([1, 2])->union($part([3])),
        fields: turbineFields(),
        columns: [Column::make('Name', 'name'), Column::make('Kind', 'kind', 'kinds.name')->searchable()->sortable()],
    ))->toArray()['data'], 'name');

    expect($names([])[0])->toBe('Sushi')
        ->and($names(['search' => 'sweet']))->toEqualCanonicalizing(['Pastel de Nata', 'Pastel de Belém']);
})->with([
    'selected' => [['dishes.id', 'dishes.name', 'kinds.name as kind']],
    'not selected' => [['dishes.id', 'dishes.name']],
]);

it('tells the rows of different tables apart', function (Closure $datasource) {
    createDrinks();

    $context = turbineContext([], $datasource, [new FilterInputText('brand')]);
    $rows = fn () => ProcessDataSource::make($context)->resolveDatasource();

    expect(array_keys(Response::make($context)->toArray()['data'][0]))->not->toContain('turbine_table')
        ->and($rows()->orderBy('id')->orderBy('name')->pluck('name')->all())->toBe(['Sushi', 'Pizza', 'Water', 'Juice', 'Tea'])
        // Only `drinks` has a brand.
        ->and($rows()->where('brand', 'Pomar')->pluck('name')->all())->toBe(['Juice'])
        ->and($rows()->where('name', 'Water')->delete())->toBe(1)
        ->and(Dish::query()->orderBy('id')->pluck('id')->all())->toBe([1, 2, 3, 4, 5])
        ->and(TrashableDrink::query()->orderBy('id')->pluck('id')->all())->toBe([5, 9]);
})->with([
    'Eloquent' => [fn () => Dish::query()->select('id', 'name')->whereIn('id', [1, 4])->union(TrashableDrink::query()->select('id', 'label'))],
    'query builder' => [fn () => DB::table('dishes')->select('id', 'name')->whereIn('id', [1, 4])->union(DB::table('drinks')->select('id', 'label')->whereNull('deleted_at'))],
]);

it('keeps the trash of a part when the first one has none', function () {
    createDrinks();

    ProcessDataSource::make(turbineContext([], fn () => Dish::query()->select('id', 'name')->union(TrashableDrink::query()->select('id', 'label'))))
        ->resolveDatasource()->where('id', '>', 4)->delete();

    expect(Dish::query()->count())->toBe(4)
        ->and(TrashableDrink::onlyTrashed()->orderBy('id')->pluck('id')->all())->toBe([5, 9]);
});

it('edits the row of the table it came from, and refuses a key two tables share', function () {
    createDrinks();

    $column = Column::make('Name', 'name', 'label');
    $column->pluginData['inlineEdit'] = ['editor' => 'text'];

    $edit = fn (int $id) => EditCell::make()->execute(new ArrayGridContext(
        state: State::fromArray(['tableName' => 'dishes']),
        datasourceResolver: fn () => Dish::query()->select('id', 'name')->where('id', '<', 5)->union(Drink::query()->select('id', 'label')),
        fields: (new Fields())->add('id')->add('name'),
        columns: [$column],
    ), 'label', $id, 'Changed')->ok;

    expect($edit(4))->toBeFalse()
        ->and($edit(9))->toBeTrue()
        ->and(DB::table('drinks')->orderBy('id')->pluck('label')->all())->toBe(['Water', 'Juice', 'Changed'])
        ->and(Dish::query()->where('name', 'Changed')->exists())->toBeFalse();
});

it('refuses to change a union whose key is not a column of the table', function () {
    $part = fn () => DB::table('dishes')->selectRaw('min(id) as id, in_stock')->groupBy('in_stock');
    $rows = ProcessDataSource::make(turbineContext([], fn () => $part()->union($part())))->resolveDatasource();

    expect(fn () => $rows->delete())->toThrow(LogicException::class)
        ->and(Dish::query()->count())->toBe(5);
});

it('stamps updated_at through a union', function () {
    createDrinks();
    Schema::table('dishes', fn (Blueprint $table) => $table->timestamps());
    Schema::table('drinks', fn (Blueprint $table) => $table->timestamps());

    $stamped = new class() extends Dish
    {
        public $timestamps = true;
    };

    ProcessDataSource::make(turbineContext([], fn () => $stamped->newQuery()->select('id', 'price')->where('id', 1)->union(Drink::query()->select('id', 'id as price')->where('id', 9))))
        ->resolveDatasource()->update(['created_at' => '2026-01-01 00:00:00']);

    expect(Dish::query()->whereNotNull('updated_at')->whereNotNull('created_at')->pluck('id')->all())->toBe([1])
        ->and(Drink::query()->whereNotNull('updated_at')->whereNotNull('created_at')->pluck('id')->all())->toBe([9]);
});

it('shows no row of a table without a trash among the trashed ones', function () {
    createDrinks();
    TrashableDrink::query()->whereKey(9)->delete();

    $context = new ArrayGridContext(
        state: new State(sortField: 'id', softDeletes: 'onlyTrashed', tableName: 'drinks'),
        datasourceResolver: fn () => TrashableDrink::query()->select('id', 'label as name')->union(Dish::query()->select('id', 'name')),
        fields: (new Fields())->add('id')->add('name'),
        columns: [Column::make('Id', 'id'), Column::make('Name', 'name')],
    );

    expect(array_column(Response::make($context)->toArray()['data'], 'name'))->toBe(['Tea']);
});

it('orders the whole union by the raw order of a column', function () {
    $column = Column::make('Name', 'name');
    $column->rawQueries[] = ['method' => 'orderByRaw', 'sql' => 'name asc'];

    $context = new ArrayGridContext(
        state: State::fromArray(['tableName' => 'dishes']),
        datasourceResolver: fn () => Dish::query()->select('id', 'name')->where('id', 1)->union(Dish::query()->select('id', 'name')->whereIn('id', [4, 5])),
        fields: (new Fields())->add('id')->add('name'),
        columns: [$column],
    );

    expect(array_column(Response::make($context)->toArray()['data'], 'name'))->toBe(['Coxinha', 'Pizza', 'Sushi']);
});

it('joins a table by a column the union does not select', function () {
    Schema::dropIfExists('offers');
    Schema::create('offers', fn (Blueprint $table) => $table->integer('dish_price'));
    DB::table('offers')->insert(['dish_price' => 45]);

    $context = new ArrayGridContext(
        state: State::fromArray(['tableName' => 'dishes']),
        datasourceResolver: fn () => Dish::query()->select('id', 'name')->where('id', 1)->union(Dish::query()->select('id', 'name')->where('id', 4)),
        fields: (new Fields())->add('id')->add('name'),
        columns: [Column::make('Id', 'id'), Column::make('Name', 'name')],
        transformQueryResolver: fn ($query) => $query->join('offers', 'offers.dish_price', '=', 'dishes.price'),
    );

    expect(array_column(Response::make($context)->toArray()['data'], 'name'))->toBe(['Pizza']);
});
