<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use PowerComponents\Turbine\Components\SetUp\Footer;
use PowerComponents\Turbine\DataSource\ProcessDataSource;

beforeEach(function () {
    Schema::create('regions', function (Blueprint $table): void {
        $table->id();
        $table->string('label');
    });

    Schema::create('cuisines', function (Blueprint $table): void {
        $table->id();
        $table->string('label');
        $table->foreignId('region_id');
        $table->boolean('active')->default(true);
    });

    Schema::create('plates', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->foreignId('cuisine_id');
    });

    DB::table('regions')->insert([['label' => 'Americas'], ['label' => 'Asia']]);
    DB::table('cuisines')->insert([
        ['label' => 'Brazilian', 'region_id' => 1, 'active' => true],
        ['label' => 'Japanese', 'region_id' => 2, 'active' => false],
    ]);
    DB::table('plates')->insert([
        ['name' => 'Coxinha', 'cuisine_id' => 1],
        ['name' => 'Feijoada', 'cuisine_id' => 1],
        ['name' => 'Sushi', 'cuisine_id' => 2],
        ['name' => 'Ramen', 'cuisine_id' => 2],
        ['name' => 'Pastel', 'cuisine_id' => 1],
    ]);
});

/** Runs one page and returns [paginator, the count query's SQL]. */
function paginateJoined(callable $datasource, bool $optIn = true): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    $paginator = ProcessDataSource::make(turbineContext([
        'tableName' => 'plates',
        'primaryKey' => 'plates.id',
        'sortField' => 'plates.id',
        'setUp' => ['footer' => ['perPage' => 2, 'pageName' => 'page', 'countWithoutUnusedJoins' => $optIn]],
    ], $datasource))->get()['results'];

    $count = collect(DB::getQueryLog())->pluck('query')->first(fn (string $sql) => str_contains($sql, 'count('));

    return [$paginator, (string) $count];
}

$joined = fn () => DB::table('plates')
    ->join('cuisines', 'cuisines.id', '=', 'plates.cuisine_id')
    ->join('regions', 'regions.id', '=', 'cuisines.region_id')
    ->select('plates.*', 'cuisines.label as cuisine', 'regions.label as region');

it('is off by default: the count keeps the joins', function () use ($joined) {
    [$paginator, $count] = paginateJoined($joined, optIn: false);

    expect($count)->toContain('join')
        ->and($paginator->total())->toBe(5);
});

it('counts without joins that no where clause uses, and still joins the page query', function () use ($joined) {
    [$paginator, $count] = paginateJoined($joined);

    $page = collect(DB::getQueryLog())->pluck('query')->first(fn (string $sql) => str_contains($sql, 'limit'));

    expect($count)->not->toContain('join')
        ->and($page)->toContain('inner join "cuisines"')->toContain('inner join "regions"')
        ->and($paginator->total())->toBe(5)
        ->and($paginator->getCollection()->pluck('id')->all())->toBe([1, 2]);
});

it('keeps a join that a where clause uses, and the joins it depends on', function () use ($joined) {
    [$paginator, $count] = paginateJoined(fn () => $joined()->where('regions.label', 'Asia'));

    expect($count)->toContain('"cuisines"')->toContain('"regions"')
        ->and($paginator->total())->toBe(2);
});

it('drops only the unused join when another one is filtered on', function () use ($joined) {
    [$paginator, $count] = paginateJoined(fn () => $joined()->where('cuisines.label', 'Brazilian'));

    expect($count)->toContain('"cuisines"')->not->toContain('"regions"')
        ->and($paginator->total())->toBe(3);
});

it('keeps a join with extra conditions in its ON clause, since it filters rows', function () {
    [$paginator, $count] = paginateJoined(fn () => DB::table('plates')
        ->join('cuisines', fn (JoinClause $join) => $join->on('cuisines.id', '=', 'plates.cuisine_id')->where('cuisines.active', true))
        ->select('plates.*'));

    expect($count)->toContain('join')
        ->and($paginator->total())->toBe(3);
});

it('matches aliased joins by their alias', function () {
    [$paginator, $count] = paginateJoined(fn () => DB::table('plates')
        ->join('cuisines as c', 'c.id', '=', 'plates.cuisine_id')
        ->select('plates.*', 'c.label as cuisine')
        ->where('c.label', 'Japanese'));

    expect($count)->toContain('join')
        ->and($paginator->total())->toBe(2);
});

it('leaves distinct and grouped queries to the regular count', function () use ($joined) {
    [, $distinct] = paginateJoined(fn () => $joined()->distinct());
    [$grouped, $groupedCount] = paginateJoined(fn () => DB::table('plates')
        ->join('cuisines', 'cuisines.id', '=', 'plates.cuisine_id')
        ->select('cuisines.label', DB::raw('count(*) as plates'))
        ->groupBy('cuisines.label'));

    expect($distinct)->toContain('join')
        ->and($groupedCount)->toContain('join')
        ->and($grouped->total())->toBe(2);
});

it('works with Eloquent builders, keeping global scopes in the count', function () {
    $model = new class() extends Model
    {
        protected $table = 'plates';

        protected static function booted(): void
        {
            self::addGlobalScope('not-ramen', fn ($q) => $q->where('plates.name', '!=', 'Ramen'));
        }
    };

    [$paginator, $count] = paginateJoined(fn () => $model->newQuery()
        ->join('cuisines', 'cuisines.id', '=', 'plates.cuisine_id')
        ->select('plates.*', 'cuisines.label as cuisine'));

    expect($count)->not->toContain('join')
        ->and($paginator->total())->toBe(4);
});

it('is enabled from the footer definition', function () {
    expect((new Footer())->countWithoutUnusedJoins()->countWithoutUnusedJoins)->toBeTrue()
        ->and((new Footer())->countWithoutUnusedJoins)->toBeFalse();
});
