<?php

use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\{Builder as ScoutBuilder, ScoutServiceProvider, Searchable};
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
