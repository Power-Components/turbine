<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;
use PowerComponents\Turbine\{Button, Column, Fields, GridDefinition, Turbine};
use PowerComponents\Turbine\Components\Filters\{FilterBoolean, FilterInputText};
use PowerComponents\Turbine\Components\Rules\{RuleActions, RuleCheckbox};
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

// 1 Sushi, 2 Pastel de Nata, 3 Pastel de Belém, 4 Pizza, 5 Coxinha

class SelectableDishes extends GridDefinition
{
    public string $tableName = 'dishes';

    public function datasource(): mixed
    {
        return Dish::query();
    }

    public function fields(): Fields
    {
        return (new Fields())->add('id')->add('name');
    }

    public function columns(): array
    {
        return [Column::make('Id', 'id'), Column::make('Name', 'name')->searchable()];
    }

    public function filters(): array
    {
        return [new FilterInputText('name'), new FilterBoolean('in_stock')];
    }

    public function bulkActions(): array
    {
        return [Button::add('delete')->slot('Delete')];
    }
}

class DishWithTwin extends Dish
{
    public function twin(): HasOne
    {
        return $this->hasOne(Dish::class, 'id', 'id');
    }

    public function getLabelAttribute(): string
    {
        return 'from the model';
    }
}

class GuardedDishes extends SelectableDishes
{
    public function fields(): Fields
    {
        return parent::fields()->add('label', fn (Dish $dish): string => strtoupper($dish->name));
    }

    public function actionRules(object $row): array
    {
        return [
            (new RuleCheckbox())->when(fn ($row) => $row->label === 'PIZZA')->disable(),
            (new RuleCheckbox())->unless(fn ($row) => $row->id !== 5)->hide(),
            (new RuleActions('delete'))->when(fn () => true)->hide(),
        ];
    }
}

function selectionRequest(mixed $selected, array $state = [], string $key = 'turbine'): Request
{
    return Request::create('/dishes', 'DELETE', [$key => [...$state, 'selected' => $selected]]);
}

/** @return list<int> */
function selectedIds(GridDefinition|Turbine $grid, mixed $selected, array $state = []): array
{
    $query = $grid instanceof Turbine
        ? $grid->state([...$state, 'selected' => $selected])->selectedQuery()
        : $grid->selectedQuery(selectionRequest($selected, $state));

    return $query->pluck('id')->sort()->values()->all();
}

function selectionTurbine(\Closure $datasource): Turbine
{
    return Turbine::make()
        ->datasource($datasource)
        ->fields((new Fields())->add('id')->add('name'))
        ->columns([Column::make('Name', 'name')->searchable()])
        ->tableName('dishes');
}

it('selects the rows picked one by one, whatever the search is now', function () {
    expect(selectedIds(new SelectableDishes(), ['1', 4], ['search' => 'pastel']))->toBe([1, 4]);
});

it('selects every row the search and the filters match, except the ones left out', function () {
    $inStock = ['filters' => ['in_stock' => ['type' => 'boolean', 'value' => 'true']]];

    expect(selectedIds(new SelectableDishes(), ['*']))->toBe([1, 2, 3, 4, 5])
        ->and(selectedIds(new SelectableDishes(), ['*', 1, '5']))->toBe([2, 3, 4])
        ->and(selectedIds(new SelectableDishes(), ['*'], ['search' => 'pastel']))->toBe([2, 3])
        ->and(selectedIds(new SelectableDishes(), ['*', 1], $inStock))->toBe([2, 4]);
});

it('selects nothing without a valid selection', function (mixed $selected) {
    expect(selectedIds(new SelectableDishes(), $selected))->toBe([]);
})->with([[null], [[]], [''], ['all'], [[['*']]], [[null]], [[true]], [[0]], [['1 or 1=1']], [[1.5]]]);

it('only reads the selection of its own grid', function () {
    $request = Request::create('/dishes', 'POST', ['selected' => ['*'], 'customers' => ['selected' => [2]]]);

    expect((new SelectableDishes())->selectedQuery($request)->count())->toBe(0)
        ->and((new SelectableDishes())->selectedQuery($request, 'customers')->pluck('id')->all())->toBe([2]);
});

it('never reaches a row outside the datasource', function (\Closure $datasource) {
    $grid = fn () => selectionTurbine($datasource);

    expect(selectedIds($grid(), [1, 2, 3, 4]))->toBe([1, 4])
        ->and(selectedIds($grid(), ['*']))->toBe([1, 4])
        ->and(selectedIds($grid(), [4]))->toBe([4])
        ->and(selectedIds($grid(), ['*', 4]))->toBe([1])
        ->and(selectedIds($grid(), ['*'], ['search' => 'sushi']))->toBe([1]);
})->with([
    'where' => [fn () => Dish::query()->where('price', '>=', 30)],
    'query builder' => [fn () => DB::table('dishes')->where('price', '>=', 30)],
    'table alias' => [fn () => Dish::query()->from('dishes as d')->where('d.price', '>=', 30)],
]);

it('keeps a loose orWhere() of the grid from letting other rows in', function () {
    $grid = fn () => selectionTurbine(fn () => Dish::query()->where('name', 'Sushi')->orWhere('name', 'Pizza'));

    expect(selectedIds($grid(), [4]))->toBe([4])
        ->and(selectedIds($grid(), ['*', 1]))->toBe([4])
        ->and(selectedIds($grid(), []))->toBe([]);

    $scoped = selectionTurbine(fn () => Dish::query())->transformQuery(fn (Builder $query) => $query->where('id', 1)->orWhere('id', 4));

    expect(selectedIds($scoped, [2, 4]))->toBe([4]);
});

it('deletes the selected rows and no other', function () {
    (new GuardedDishes())->selectedQuery(selectionRequest(['*', 1], ['search' => 's']))->delete();

    expect(Dish::query()->pluck('name')->all())->toBe(['Sushi', 'Pizza', 'Coxinha']);
});

it('refuses a query that a delete would widen', function (\Closure $datasource) {
    selectionTurbine($datasource)->state(['selected' => [1]])->selectedQuery();
})->with([
    'having' => [fn () => Dish::query()->groupBy('id')->having('price', '>', 20)],
    'collection' => [fn () => collect([['id' => 1, 'name' => 'Sushi']])],
])->throws(LogicException::class);

it('acts on the selected rows of every part of a UNION', function () {
    $query = fn (array $selected) => selectionTurbine(fn () => Dish::query()->where('id', 1)->union(Dish::query()->where('id', 2)))
        ->state(['selected' => $selected])->selectedQuery();

    expect($query([2, 3])->pluck('id')->all())->toBe([2])
        ->and($query(['*', 1])->delete())->toBe(1)
        ->and(Dish::query()->orderBy('id')->pluck('id')->all())->toBe([1, 3, 4, 5]);
});

it('leaves out the rows a checkbox rule blocks, also when the request names them', function () {
    expect(selectedIds(new GuardedDishes(), ['*']))->toBe([1, 2, 3])
        ->and(selectedIds(new GuardedDishes(), [3, 4, 5]))->toBe([3]);
});

it('gives the rules the record as the datasource has it, whatever fields() shows', function (\Closure $datasource) {
    $grid = fn (): Turbine => selectionTurbine($datasource)
        ->fields((new Fields())->add('id')->add('name', fn (object $row): string => strtoupper($row->name)))
        ->bulkActions([Button::add('delete')])
        ->actionRules(fn () => [
            (new RuleCheckbox())->when(fn (object $row) => $row->name === 'Pizza')->hide(),
            // `price` is not in fields().
            (new RuleCheckbox())->when(fn (object $row) => (float) $row->price === 10.0)->disable(),
        ]);

    $blocked = Dish::query()->where('name', 'Pizza')->orWhere('price', 10)->orderBy('id')->pluck('id')->all();

    expect($blocked)->toContain(4)
        ->and($grid()->toArray()['unselectable'])->toBe($blocked)
        ->and($grid()->toArray()['data'][3]['name'])->toBe('PIZZA');

    if (! $datasource() instanceof Collection) {
        expect(selectedIds($grid(), ['*']))->toBe(array_values(array_diff([1, 2, 3, 4, 5], $blocked)));
    }
})->with([
    'Eloquent' => [fn () => Dish::query()],
    'query builder' => [fn () => DB::table('dishes')],
    'collection' => [fn () => DB::table('dishes')->get()],
]);

it('keeps the relations and accessors of the model in the rules', function () {
    $grid = selectionTurbine(fn () => DishWithTwin::query())
        ->fields((new Fields())
            ->add('id')
            ->add('twin', fn (DishWithTwin $dish): string => $dish->twin->name)
            ->add('label', fn (): string => 'from fields()')
            ->add('added', fn (): string => 'from fields()'))
        ->bulkActions([Button::add('delete')])
        ->actionRules(fn () => [(new RuleCheckbox())->when(
            fn (DishWithTwin $dish) => $dish->twin->id === 4 && $dish->label === 'from the model' && $dish->added === 'from fields()',
        )->hide()]);

    expect($grid->toArray()['unselectable'])->toBe([4]);
});

it('evaluates the rules only on the rows in question, and reads no row without them', function () {
    DB::enableQueryLog();
    (new SelectableDishes())->selectedQuery(selectionRequest(['*']));
    expect(DB::getQueryLog())->toBe([]);

    (new GuardedDishes())->selectedQuery(selectionRequest([1]));
    expect(DB::getQueryLog())->toHaveCount(1)
        ->and(DB::getQueryLog()[0]['bindings'])->toBe(['1']);
});

it('describes the bulk actions the user may run', function () {
    $envelope = fn (array $buttons) => selectionTurbine(fn () => Dish::query())->bulkActions($buttons)->envelope()->all();

    expect($envelope([]))->not->toHaveKeys(['bulkActions', 'unselectable'])
        ->and($envelope([Button::add('delete')->can(fn () => false), Button::add('purge')->can(false)]))->not->toHaveKey('bulkActions')
        ->and(array_column($envelope([Button::add('delete')->can(fn () => true), Button::add('purge')->can(false)])['bulkActions'], 'id'))->toBe(['delete']);
});

it('tells which rows of the page cannot be selected, once a rule can block them', function () {
    $envelope = fn (GridDefinition $grid, array $query = []) => $grid->toArray(Request::create('/dishes', 'GET', $query));

    expect($envelope(new SelectableDishes()))->toHaveKey('bulkActions')->not->toHaveKey('unselectable')
        ->and($envelope(new GuardedDishes())['unselectable'])->toBe([4, 5])
        ->and($envelope(new GuardedDishes(), ['turbine' => ['search' => 'sushi']])['unselectable'])->toBe([]);
});
