<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
