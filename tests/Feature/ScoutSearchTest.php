<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Paginator;
use Laravel\Scout\{Builder as ScoutBuilder, ScoutServiceProvider, Searchable};
use PowerComponents\Turbine\DataSource\ProcessDataSource;
use PowerComponents\Turbine\DataSource\Processors\Scout\Pipelines\Search;

class ScoutDish extends Model
{
    use Searchable;

    protected $table = 'dishes';

    public $timestamps = false;

    /** @return array<string, mixed> */
    public function toSearchableArray(): array
    {
        return ['name' => $this->name];
    }
}

it('paginates with the total by default', function (string $driver, int $page, array $ids) {
    app()->register(ScoutServiceProvider::class);
    config(['scout.driver' => $driver]);
    Paginator::currentPageResolver(fn (string $pageName) => $pageName === 'dishes' ? $page : 1);

    $paginator = ProcessDataSource::make(turbineContext(
        ['setUp' => ['footer' => ['perPage' => 2, 'pageName' => 'dishes']]],
        fn () => ScoutDish::search(),
    ))->get()['results'];

    expect($paginator->getCollection()->pluck('id')->all())->toBe($ids)
        ->and($paginator->total())->toBe(5)
        ->and($paginator->currentPage())->toBe($page);
})->with(['database', 'collection'])->with([[1, [1, 2]], [2, [3, 4]]]);

// `collection` finds five rows and `query()` drops three of them afterwards. Scout's own total would be 2: one empty page.
it('keeps every row reachable when query() narrows what the engine found', function () {
    app()->register(ScoutServiceProvider::class);
    config(['scout.driver' => 'collection']);

    $pages = array_map(function (int $page) {
        Paginator::currentPageResolver(fn () => $page);

        return ProcessDataSource::make(turbineContext(
            ['setUp' => ['footer' => ['perPage' => 2, 'pageName' => 'page']]],
            fn () => ScoutDish::search()->query(fn ($query) => $query->where('id', '>', 3)),
        ))->get()['results'];
    }, [1, 2, 3]);

    expect($pages[0]->lastPage())->toBe(3)
        ->and(collect($pages)->flatMap->pluck('id')->all())->toBe([4, 5]);
});

it('sends the typed term to the engine', function (string $driver) {
    app()->register(ScoutServiceProvider::class);
    config(['scout.driver' => $driver]);

    $dishes = (new Search(turbineContext(['search' => 'pastel'])))
        ->handle(ScoutDish::search(), fn (ScoutBuilder $builder) => $builder)
        ->get();

    expect($dishes->pluck('name')->all())->toEqualCanonicalizing(['Pastel de Nata', 'Pastel de Belém']);
})->with(['database', 'collection']);

it('puts the typed term before the query of the datasource', function (string $query, string $search, string $sent) {
    $builder = (new Search(turbineContext(['search' => $search])))
        ->handle(new ScoutBuilder(new ScoutDish(), $query), fn (ScoutBuilder $builder) => $builder);

    expect($builder->query)->toBe($sent);
})->with([
    ['', 'pizza', 'pizza'],
    ['pasta', 'pizza', 'pizza,pasta'],
    ['pasta', '', 'pasta'],
]);

it('shows every row when the rows per page is "all"', function (string $driver, string $recordCount) {
    app()->register(ScoutServiceProvider::class);
    config(['scout.driver' => $driver]);

    $paginator = ProcessDataSource::make(turbineContext(
        ['setUp' => ['footer' => ['perPage' => 0, 'pageName' => 'page', 'recordCount' => $recordCount]]],
        fn () => ScoutDish::search(),
    ))->get()['results'];

    expect($paginator->perPage())->toBe(5)
        ->and($paginator->getCollection()->pluck('id')->all())->toEqualCanonicalizing([1, 2, 3, 4, 5]);
})->with(['database', 'collection'])->with(['min', 'full']);

// `collection` finds five rows and `query()` drops three of them afterwards: a page of two would miss the others.
it('shows every row of "all" when query() narrows what the engine found', function (string $driver, string $recordCount) {
    app()->register(ScoutServiceProvider::class);
    config(['scout.driver' => $driver]);

    $paginator = ProcessDataSource::make(turbineContext(
        ['setUp' => ['footer' => ['perPage' => 0, 'pageName' => 'page', 'recordCount' => $recordCount]]],
        fn () => ScoutDish::search()->query(fn ($query) => $query->where('id', '>', 3)),
    ))->get()['results'];

    expect($paginator->getCollection()->pluck('id')->all())->toEqualCanonicalizing([4, 5]);
})->with(['database', 'collection'])->with(['min', 'full']);
