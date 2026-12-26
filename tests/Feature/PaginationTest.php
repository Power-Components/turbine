<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Closure;
use Illuminate\Pagination\{Cursor, CursorPaginator, Paginator};
use Illuminate\Support\Facades\DB;
use PowerComponents\Turbine\DataSource\ProcessDataSource;
use PowerComponents\Turbine\Response;
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

it('respects perPage headlessly', function () {
    $paginator = ProcessDataSource::make(
        turbineContext(['setUp' => ['footer' => ['perPage' => 2, 'pageName' => 'page']]])
    )->get()['results'];

    expect($paginator->total())->toBe(5)
        ->and($paginator->perPage())->toBe(2)
        ->and($paginator->lastPage())->toBe(3)
        ->and($paginator->count())->toBe(2);
});

it('returns the requested page headlessly', function () {
    Paginator::currentPageResolver(fn () => 2);

    $paginator = ProcessDataSource::make(
        turbineContext(['setUp' => ['footer' => ['perPage' => 2, 'pageName' => 'page']]])
    )->get()['results'];

    expect($paginator->currentPage())->toBe(2)
        ->and($paginator->getCollection()->pluck('id')->all())->toBe([3, 4]);
});

it('clamps an unbounded page size to the configured max_per_page', function () {
    config()->set('turbine.max_per_page', 2);

    $paginator = ProcessDataSource::make(
        turbineContext(['setUp' => ['footer' => ['perPage' => 0, 'pageName' => 'page']]])
    )->get()['results'];

    expect($paginator->perPage())->toBe(2);
});

it('paginates by cursor without counting and walks every row once', function () {
    $cursorPage = function (?string $cursor) {
        CursorPaginator::currentCursorResolver(fn () => Cursor::fromEncoded($cursor));

        return ProcessDataSource::make(turbineContext([
            'sortField' => 'in_stock',
            'sortDirection' => 'desc',
            'setUp' => ['footer' => ['perPage' => 2, 'pageName' => 'page', 'cursorPagination' => true]],
        ]))->get()['results'];
    };

    DB::enableQueryLog();
    $first = $cursorPage(null);

    expect($first)->toBeInstanceOf(CursorPaginator::class)
        ->and(collect(DB::getQueryLog())->pluck('query')->implode(' '))->not->toContain('count(');

    $ids = $first->getCollection()->pluck('id')->all();
    $next = $first->nextCursor()?->encode();

    while ($next !== null) {
        $page = $cursorPage($next);
        $ids = [...$ids, ...$page->getCollection()->pluck('id')->all()];
        $next = $page->nextCursor()?->encode();
    }

    expect($ids)->toHaveCount(5)->and(array_unique($ids))->toHaveCount(5);
});

it('exposes the cursors in the headless meta', function () {
    CursorPaginator::currentCursorResolver(fn () => null);

    $meta = Response::make(turbineContext([
        'setUp' => ['footer' => ['perPage' => 2, 'pageName' => 'page', 'cursorPagination' => true]],
    ]))->envelope()->meta->pagination->all();

    expect($meta['current_page'])->toBeNull()
        ->and($meta['next_cursor'])->toBeString()
        ->and($meta['prev_cursor'])->toBeNull()
        ->and($meta['total'])->toBeNull();
});

it('keeps the cursors when the page items are replaced by transformed rows', function () {
    CursorPaginator::currentCursorResolver(fn () => null);

    $paginator = ProcessDataSource::make(turbineContext([
        'sortField' => 'price',
        'setUp' => ['footer' => ['perPage' => 2, 'pageName' => 'page', 'cursorPagination' => true]],
    ]))->get()['results'];

    $next = $paginator->nextCursor();
    $paginator->setCollection($paginator->getCollection()->map(fn () => (object) ['only' => 'display']));

    expect($next)->not->toBeNull()
        ->and($paginator->nextCursor()?->encode())->toBe($next->encode());
});

it('keeps the row order of a page reached by a previous cursor', function () {
    $setUp = ['footer' => ['perPage' => 2, 'pageName' => 'page', 'cursorPagination' => true]];
    $page = fn (?Cursor $cursor) => tap(ProcessDataSource::make(turbineContext(['sortField' => 'price', 'setUp' => $setUp])), fn () => CursorPaginator::currentCursorResolver(fn () => $cursor))->get()['results'];

    $first = $page(null);
    $back = $page($page($first->nextCursor())->previousCursor());

    expect(collect($back->items())->pluck('id')->all())->toBe(collect($first->items())->pluck('id')->all());
});

it('walks every row once by cursor, whatever the datasource reads from', function (Closure $datasource, string $primaryKey = 'id') {
    $page = function (?string $cursor) use ($datasource, $primaryKey) {
        CursorPaginator::currentCursorResolver(fn () => Cursor::fromEncoded($cursor));

        return ProcessDataSource::make(turbineContext([
            'primaryKey' => $primaryKey,
            'sortField' => 'in_stock',
            'sortDirection' => 'desc',
            'setUp' => ['footer' => ['perPage' => 2, 'pageName' => 'page', 'cursorPagination' => true]],
        ], $datasource))->get()['results'];
    };

    $ids = [];
    $cursor = null;

    do {
        $results = $page($cursor);
        $ids = [...$ids, ...$results->getCollection()->pluck('id')->all()];
        $cursor = $results->nextCursor()?->encode();
    } while ($cursor !== null && count($ids) < 10);

    expect($ids)->toBe(Dish::query()->orderByDesc('in_stock')->orderByDesc('id')->pluck('id')->all());
})->with([
    'a table' => [fn () => DB::table('dishes')],
    'a table with an alias' => [fn () => DB::table('dishes as d')],
    'a table with an alias, key qualified' => [fn () => DB::table('dishes as d'), 'd.id'],
    'a joined table with an alias' => [fn () => DB::table('dishes as d')->joinSub(DB::table('dishes')->select('id'), 'other', 'other.id', '=', 'd.id')->select('d.*')],
    'a subquery' => [fn () => DB::query()->fromSub(DB::table('dishes'), 'd')],
    'a model' => [fn () => Dish::query()],
    'a model, key qualified' => [fn () => Dish::query(), 'dishes.id'],
    'a model with an alias' => [fn () => Dish::query()->from('dishes as d')],
    'a model over a subquery named as its table' => [fn () => Dish::query()->fromSub(DB::table('dishes'), 'dishes')],
]);
