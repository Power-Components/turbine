<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use PowerComponents\Turbine\{Column, Fields};
use PowerComponents\Turbine\Commands\{EditCell, EditCellResult};
use PowerComponents\Turbine\Components\Rules\{BaseRule, RuleEditOnClick, RuleRows};
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

it('executes EditCell headlessly to update an Eloquent model', function () {
    $dish = Dish::query()->firstOrFail();

    $column = Column::make('Name', 'name');
    $column->pluginData['inlineEdit'] = [
        'editor' => 'text',
        'rules' => ['required', 'min:3'],
    ];

    $context = new ArrayGridContext(
        state: State::fromArray(['primaryKey' => 'id', 'tableName' => 'dishes']),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id')->add('name'),
        columns: [$column],
    );

    $result = EditCell::make()->execute($context, 'name', $dish->id, 'Updated Dish');

    expect($result)->toBeInstanceOf(EditCellResult::class)
        ->and($result->ok)->toBeTrue()
        ->and($result->persisted)->toBeTrue()
        ->and($result->value)->toBe('Updated Dish')
        ->and($dish->fresh()->name)->toBe('Updated Dish');
});

it('rejects invalid format, validation errors, and denied permissions in EditCell', function () {
    $dish = Dish::query()->firstOrFail();
    $originalName = $dish->name;

    $nameColumn = Column::make('Name', 'name');
    $nameColumn->pluginData['inlineEdit'] = [
        'editor' => 'text',
        'rules' => ['required', 'min:5'],
    ];

    $priceColumn = Column::make('Price', 'price');
    $priceColumn->pluginData['inlineEdit'] = [
        'editor' => 'number',
        'when' => fn () => false,
    ];

    $context = new ArrayGridContext(
        state: State::fromArray(['primaryKey' => 'id', 'tableName' => 'dishes']),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id')->add('name')->add('price'),
        columns: [$nameColumn, $priceColumn],
    );

    $rejectedFormat = EditCell::make()->execute($context, 'name', $dish->id, ['invalid-array']);
    $rejectedValidation = EditCell::make()->execute($context, 'name', $dish->id, 'ab');
    $rejectedPermission = EditCell::make()->execute($context, 'price', $dish->id, 100);
    $rejectedScope = EditCell::make()->execute($context, 'name', 999999, 'Valid Name');

    expect($rejectedFormat->ok)->toBeFalse()
        ->and($rejectedFormat->error)->toBe('This value cannot be saved.')
        ->and($rejectedValidation->ok)->toBeFalse()
        ->and($rejectedValidation->error)->not->toBeEmpty()
        ->and($rejectedPermission->ok)->toBeFalse()
        ->and($rejectedPermission->error)->toBe('This row cannot be edited.')
        ->and($rejectedScope->ok)->toBeFalse()
        ->and($rejectedScope->error)->toBe('This row cannot be edited.')
        ->and($dish->fresh()->name)->toBe($originalName);
});

it('supports saveUsing and collection datasources in EditCell', function () {
    $saved = null;

    $column = Column::make('Name', 'name');
    $column->pluginData['inlineEdit'] = [
        'editor' => 'text',
        'saveUsing' => function ($row, $value) use (&$saved) {
            $saved = [$row['id'], $value];
        },
        'refreshRow' => true,
    ];

    $collectionContext = new ArrayGridContext(
        state: State::fromArray(['primaryKey' => 'id']),
        datasourceResolver: fn () => collect([['id' => 1, 'name' => 'Alpha']]),
        fields: (new Fields())->add('id')->add('name'),
        columns: [$column],
    );

    $result = EditCell::make()->execute($collectionContext, 'name', 1, 'Beta');

    expect($result->ok)->toBeTrue()
        ->and($result->persisted)->toBeTrue()
        ->and($result->refreshRow)->toBeTrue()
        ->and($saved)->toBe([1, 'Beta']);
});

it('does not save a cell that a rule locks', function (BaseRule $rule) {
    $column = Column::make('Name', 'name');
    $column->pluginData['inlineEdit'] = ['editor' => 'text'];

    $context = new ArrayGridContext(
        state: State::fromArray(['primaryKey' => 'id', 'tableName' => 'dishes']),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id')->add('name', fn (Dish $dish): string => strtoupper($dish->name)),
        columns: [$column],
        actionRulesResolver: fn () => [$rule],
    );

    $locked = EditCell::make()->execute($context, 'name', 4, 'Calzone');
    $open = EditCell::make()->execute($context, 'name', 1, 'Sashimi');

    expect($locked->ok)->toBeFalse()
        ->and($locked->error)->toBe('This row cannot be edited.')
        ->and($open->ok)->toBeTrue()
        ->and(Dish::query()->findMany([1, 4])->pluck('name')->all())->toBe(['Sashimi', 'Pizza']);
})->with([
    'the column' => [fn () => (new RuleEditOnClick('name'))->when(fn (Dish $dish) => $dish->name === 'Pizza')->disable()],
    'the whole row' => [fn () => (new RuleRows())->unless(fn (Dish $dish) => $dish->name !== 'Pizza')->disableEditOnClick()],
]);

class InStockDish extends Dish
{
    protected static function booted(): void
    {
        static::addGlobalScope('stock', fn (Builder $query) => $query->where('in_stock', true));
    }
}

function editPrice(string $primaryKey, Closure $datasource, string $id, ?string $alias = null): EditCellResult
{
    $column = Column::make('Price', 'price');
    $column->pluginData['inlineEdit'] = ['editor' => 'number'];

    return EditCell::make()->execute(new ArrayGridContext(
        state: State::fromArray(['primaryKey' => $primaryKey, 'primaryKeyAlias' => $alias, 'tableName' => 'dishes']),
        datasourceResolver: $datasource,
        fields: (new Fields())->add('name')->add('price'),
        columns: [$column],
    ), 'price', $id, 99);
}

it('saves a cell of a grid with its own key', function (string $primaryKey, Closure $datasource) {
    Schema::create('kinds', function (Blueprint $table): void {
        $table->id();
        $table->string('label');
    });
    DB::table('kinds')->insert(['id' => 4, 'label' => 'Main']);
    Dish::query()->whereKey(1)->update(['name' => '4']);

    expect(editPrice($primaryKey, $datasource, '4')->ok)->toBeTrue()
        ->and(Dish::query()->orderBy('id')->pluck('price')->all())->toEqual([99, 10, 20, 45, 8]);
})->with([
    'model' => ['name', fn () => Dish::query()],
    'alias' => ['d.name', fn () => Dish::query()->from('dishes as d')],
    'join' => ['dishes.name', fn () => Dish::query()->crossJoin('kinds')],
    'group' => ['dishes.name', fn () => Dish::query()->crossJoin('kinds')->groupBy('dishes.id')
        ->selectRaw('dishes.*, count(kinds.id) as kinds_count')->having('kinds_count', '>', 0)->orderBy('kinds_count')],
    'union' => ['name', fn () => Dish::query()->where('id', '<', 3)->union(Dish::query()->where('id', '>', 2))],
    'collection' => ['name', fn () => Dish::query()->get()],
]);

it('needs a key that names one record', function (Closure $datasource) {
    Dish::query()->whereKey([1, 2])->update(['name' => 'Soup']);

    expect(editPrice('name', $datasource, 'Soup')->ok)->toBeFalse()
        ->and(Dish::query()->where('price', 99)->exists())->toBeFalse();
})->with([
    'model' => [fn () => Dish::query()],
    'union' => [fn () => Dish::query()->where('id', '<', 2)->union(Dish::query()->where('id', '>', 1))],
    'collection' => [fn () => Dish::query()->get()],
]);

it('saves a cell of a collection with an alias for the key', function () {
    $datasource = fn () => Dish::query()->get()->each(fn (Dish $dish) => $dish->setAttribute('code', (string) (6 - $dish->id)));

    expect(editPrice('id', $datasource, '5', 'code')->ok)->toBeTrue()
        ->and(Dish::query()->orderBy('id')->pluck('price')->all())->toEqual([99, 10, 20, 45, 8]);
});

it('needs the key of the model in every part of a union', function (Closure $datasource) {
    Schema::table('dishes', fn (Blueprint $table) => $table->integer('sort')->default(4));

    expect(editPrice('id', $datasource, '4')->ok)->toBeFalse()
        ->and(Dish::query()->where('price', 99)->exists())->toBeFalse();
})->with([
    'last part' => [fn () => Dish::query()->select('id', 'name', 'price')->where('id', 1)
        ->union(Dish::query()->selectRaw('in_stock + 3 as id, name, price')->where('id', 2))],
    'after every column' => [fn () => Dish::query()->where('id', 1)
        ->union(Dish::query()->select('sort as id', 'name', 'price', 'in_stock', 'sort')->where('id', 2))],
    'first part' => [fn () => Dish::query()->select('sort as id', 'name', 'price')->where('id', 2)
        ->union(Dish::query()->select('id', 'name', 'price')->where('id', 1))],
]);

it('saves a row that only the datasource can reach', function () {
    expect(editPrice('id', fn () => InStockDish::query()->withoutGlobalScopes(), '5')->ok)->toBeTrue()
        ->and(Dish::query()->find(5)->price)->toEqual(99);
});
