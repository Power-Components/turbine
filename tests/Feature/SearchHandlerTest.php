<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use PowerComponents\Turbine\{Column, Fields, Turbine};
use PowerComponents\Turbine\DataSource\Processors\Database\Handlers\SearchHandler;
use PowerComponents\Turbine\DataSource\Processors\Database\Pipelines\ColumnRawQueries;
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

class SearchOwner extends Model
{
    protected $table = 'search_owners';

    public $timestamps = false;

    public function notes(): HasMany
    {
        return $this->hasMany(SearchNote::class, 'owner_id');
    }
}

class SearchNote extends Model
{
    protected $table = 'search_notes';

    public $timestamps = false;
}

it('keeps relation search inside the datasource where', function () {
    Schema::create('search_owners', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->string('name');
    });
    Schema::create('search_notes', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('owner_id');
        $table->string('body');
    });

    $context = new ArrayGridContext(
        state: State::fromArray(['search' => 'secret', 'primaryKey' => 'id', 'tableName' => 'search_owners']),
        datasourceResolver: fn () => SearchOwner::query(),
        fields: (new Fields())->add('id')->add('name'),
        columns: [Column::make('Name', 'name')->searchable()],
        relationSearch: ['notes' => ['body']],
    );

    $query = SearchOwner::query()->where('tenant_id', 1);
    (new SearchHandler($context))->apply($query);

    $sql = strtolower($query->toSql());

    expect($sql)->toContain('and ("search_owners"."name" like ? or exists')
        ->and($sql)->not->toContain('like ?) or exists');
});

it('keeps orWhere raw queries inside the datasource where', function () {
    $name = Column::make('Name', 'name');
    $name->rawQueries = [['method' => 'orWhereRaw', 'sql' => 'dishes.name LIKE ?', 'bindings' => ['%sushi%']]];

    $context = new ArrayGridContext(
        state: State::fromArray(['search' => 'sushi', 'primaryKey' => 'id', 'tableName' => 'dishes']),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id')->add('name'),
        columns: [$name],
    );

    $query = Dish::query()->where('in_stock', true);
    (new SearchHandler($context))->apply($query);
    (new ColumnRawQueries($context))->handle($query, fn ($query) => $query);

    expect(strtolower($query->toSql()))->toBe('select * from "dishes" where "in_stock" = ? and (dishes.name like ?)');
});

it('searches whatever the datasource reads from', function (Closure $datasource, string $dataField = 'name') {
    $grid = fn (string $search): array => Turbine::make()
        ->datasource($datasource)
        ->fields((new Fields())->add('id')->add('name'))
        ->columns([Column::make('Name', 'name', $dataField)->searchable()])
        ->state(['search' => $search])
        ->toArray()['data'];

    expect(array_column($grid('sush'), 'name'))->toBe(['Sushi'])
        ->and($grid('nothing like it'))->toBe([]);
})->with([
    'a table' => [fn () => DB::table('dishes')],
    'a table with an alias' => [fn () => DB::table('dishes as d')],
    'a table with an alias, qualified' => [fn () => DB::table('dishes AS d'), 'd.name'],
    'a subquery' => [fn () => DB::query()->fromSub(DB::table('dishes'), 'd')],
    'a subquery, qualified' => [fn () => DB::query()->fromSub(DB::table('dishes'), 'd'), 'd.name'],
    'a raw expression' => [fn () => DB::table(DB::raw('(select * from dishes) as d'))],
    'a model' => [fn () => Dish::query()],
    'a model with an alias' => [fn () => Dish::query()->from('dishes as d')],
    'a model over a subquery named as its table' => [fn () => Dish::query()->fromSub(DB::table('dishes'), 'dishes')],
]);

it('still qualifies the searched column when a join has one with the same name', function (Closure $datasource) {
    $rows = Turbine::make()
        ->datasource(fn () => $datasource()->select('dishes.id', 'dishes.name'))
        ->fields((new Fields())->add('id')->add('name'))
        ->columns([Column::make('Name', 'name')->searchable()])
        ->state(['search' => 'sushi'])
        ->toArray()['data'];

    expect(array_column($rows, 'name'))->toBe(['Sushi']);
})->with([
    'a table' => [fn () => DB::table('dishes')->join('dishes as other', 'other.id', '=', 'dishes.id')],
    'a model over a subquery' => [fn () => Dish::query()->fromSub(DB::table('dishes'), 'dishes')->join('dishes as other', 'other.id', '=', 'dishes.id')],
]);

class SearchProduct extends Model
{
    protected $table = 'search_products';

    public $timestamps = false;

    public function kitchen(): BelongsTo
    {
        return $this->belongsTo(SearchKitchen::class, 'kitchen_id');
    }
}

class SearchKitchen extends Model
{
    protected $table = 'search_kitchens';

    public $timestamps = false;

    public function chef(): BelongsTo
    {
        return $this->belongsTo(SearchChef::class, 'chef_id');
    }
}

class SearchChef extends Model
{
    protected $table = 'search_chefs';

    public $timestamps = false;

    public function city(): BelongsTo
    {
        return $this->belongsTo(SearchCity::class, 'city_id');
    }
}

class SearchCity extends Model
{
    protected $table = 'search_cities';

    public $timestamps = false;
}

/** Keeps only the digits of the term in `phone`, as the documentation of beforeSearch() shows. */
class DigitsSearchHandler extends SearchHandler
{
    protected function getBeforeSearchMethod(string $field, ?string $search): ?string
    {
        return $field === 'phone' ? (string) preg_replace('/[^0-9]+/', '', (string) $search) : $search;
    }
}

/** @param  list<Column>  $columns */
function searchContext(string $search, array $columns, array $relationSearch = []): ArrayGridContext
{
    return new ArrayGridContext(
        state: State::fromArray(['search' => $search]),
        datasourceResolver: fn () => null,
        fields: new Fields(),
        columns: $columns,
        relationSearch: $relationSearch,
    );
}

function createSearchProducts(): void
{
    Schema::create('search_cities', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    Schema::create('search_chefs', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('city_id');
        $table->string('name');
        $table->string('phone');
    });
    Schema::create('search_kitchens', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('chef_id');
        $table->string('name');
    });
    Schema::create('search_products', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('kitchen_id');
        $table->string('name');
    });

    DB::table('search_cities')->insert([['name' => 'Lisbon'], ['name' => 'Porto']]);
    DB::table('search_chefs')->insert([['city_id' => 1, 'name' => 'Ana', 'phone' => '111'], ['city_id' => 2, 'name' => 'Rui', 'phone' => '222']]);
    DB::table('search_kitchens')->insert([['chef_id' => 1, 'name' => 'North'], ['chef_id' => 2, 'name' => 'South']]);
    DB::table('search_products')->insert([['kitchen_id' => 1, 'name' => 'Soup'], ['kitchen_id' => 2, 'name' => 'Cake']]);
}

it('finds the term as it was typed', function (string $search, array $names, Closure $datasource) {
    Dish::query()->delete();
    Dish::query()->insert(array_map(fn (string $name): array => ['name' => $name, 'price' => 1], [
        "D'Avila & Sons", '100% juice', '1000 juices', 'a_b', 'axb', 'Say "hi"', 'back\\slash',
    ]));

    $rows = Turbine::make()
        ->datasource($datasource)
        ->fields((new Fields())->add('id')->add('name'))
        ->columns([Column::make('Id', 'id'), Column::make('Name', 'name')->searchable(), Column::make('Price', 'price')->searchable()])
        ->state(['search' => $search])
        ->toArray()['data'];

    expect(array_column($rows, 'name'))->toBe($names);
})->with([
    'apostrophe' => ["d'avila", ["D'Avila & Sons"]],
    'ampersand' => ['& SONS', ["D'Avila & Sons"]],
    'double quotes' => ['"hi"', ['Say "hi"']],
    'percent' => ['100%', ['100% juice']],
    'underscore' => ['a_b', ['a_b']],
    'backslash' => ['k\\s', ['back\\slash']],
    'escape and quote together' => ["100%' or 1=1 --", []],
    'only spaces' => ['  ', ["D'Avila & Sons", '100% juice', '1000 juices', 'a_b', 'axb', 'Say "hi"', 'back\\slash']],
])->with([
    'a model' => [fn () => Dish::query()],
    'a table' => [fn () => DB::table('dishes')],
    'a union' => [fn () => DB::table('dishes')->where('id', '<', 8)->union(DB::table('dishes')->where('id', '>=', 8))],
    'a collection' => [fn () => Dish::query()->get()],
]);

it('ignores the case of accented letters in a collection', function () {
    $rows = Turbine::make()
        ->datasource(fn () => collect([['id' => 1, 'name' => 'Pão de Açúcar'], ['id' => 2, 'name' => 'Pizza']]))
        ->fields((new Fields())->add('id')->add('name'))
        ->columns([Column::make('Name', 'name')->searchable()])
        ->state(['search' => 'AÇÚCAR'])
        ->toArray()['data'];

    expect(array_column($rows, 'id'))->toBe([1]);
});

it('leaves out a column whose term beforeSearch() empties', function () {
    createSearchProducts();

    $names = function (string $search, array $columns): array {
        $query = SearchChef::query();
        (new DigitsSearchHandler(searchContext($search, $columns)))->apply($query);

        return $query->pluck('name')->all();
    };

    $phone = Column::make('Phone', 'phone')->searchable();
    $name = Column::make('Name', 'name')->searchable();

    expect($names('ana', [$name, $phone]))->toBe(['Ana'])
        ->and($names('ana', [$phone]))->toBe([])
        ->and($names('(2) 2', [$phone]))->toBe(['Rui'])
        ->and($names('ana', [Column::make('Name', 'name')]))->toBe(['Ana', 'Rui']);
});

it('searches relations of a relation', function (string $search, array $relationSearch, array $names) {
    createSearchProducts();

    $query = SearchProduct::query();
    (new DigitsSearchHandler(searchContext($search, [Column::make('Name', 'name')->searchable()], $relationSearch)))->apply($query);

    expect($query->pluck('name')->all())->toBe($names)
        ->and($query->getQuery()->joins)->toBeNull();
})->with([
    'a relation the main model does not have' => ['ana', ['kitchen' => ['name', 'chef' => ['name']]], ['Soup']],
    'any of its columns' => ['222', ['kitchen' => ['chef' => ['name', 'phone']]], ['Cake']],
    'each column with the typed term' => ['rui', ['kitchen' => ['chef' => ['phone', 'name']]], ['Cake']],
    'three levels' => ['lisbon', ['kitchen' => ['chef' => ['city' => ['name']]]], ['Soup']],
    'a dotted path' => ['lisbon', ['kitchen.chef' => ['city' => ['name']]], ['Soup']],
    'the column of the first level' => ['south', ['kitchen' => ['name', 'chef' => ['name']]], ['Cake']],
    'a relation column beforeSearch() empties' => ['nobody', ['kitchen' => ['chef' => ['phone']]], []],
]);

it('still joins a nested table that is not a relation', function () {
    $query = SearchProduct::query()->join('search_kitchens', 'search_kitchens.id', '=', 'search_products.kitchen_id');
    (new SearchHandler(searchContext('ana', [], ['search_kitchens' => ['chefs' => ['name', 'phone']]])))->apply($query);

    expect(strtolower($query->toSql()))->toContain('left join "chefs" on "search_kitchens"."chefs_id" = "chefs"."id"')
        ->toContain('("chefs"."name" like ? or "chefs"."phone" like ?)');
});
