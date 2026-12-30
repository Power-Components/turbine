<?php

use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\{Builder as ScoutBuilder, Searchable};
use Laravel\Scout\Engines\{Engine, MeilisearchEngine, NullEngine, TypesenseEngine};
use PowerComponents\Turbine\Components\Filters\FilterInputText;
use PowerComponents\Turbine\DataSource\Processors\Scout\Pipelines\Filters;

class ScoutFilterDish extends Model
{
    use Searchable;

    /** @var class-string<Engine> */
    public static string $engine;

    protected $table = 'dishes';

    public function searchableUsing(): Engine
    {
        return (new ReflectionClass(self::$engine))->newInstanceWithoutConstructor();
    }
}

it('sends filter values in the form the engine expects', function (string $engine, string $value, string $sent) {
    ScoutFilterDish::$engine = $engine;

    $context = turbineContext(
        ['filters' => ['name' => ['type' => 'input_text', 'value' => $value]]],
        filters: [new FilterInputText('name')],
    );

    $builder = (new Filters($context))
        ->handle(new ScoutBuilder(new ScoutFilterDish(), ''), fn (ScoutBuilder $builder) => $builder);

    expect(array_column($builder->wheres, 'value', 'field'))->toBe(['name' => $sent]);
})->with([
    'Typesense, one word' => [TypesenseEngine::class, 'Pastel', 'Pastel'],
    'Typesense, number' => [TypesenseEngine::class, '-10.5', '-10.5'],
    'Typesense, free text' => [TypesenseEngine::class, 'Pastel de Nata (2)', '`Pastel de Nata (2)`'],
    'Typesense, text with a backtick' => [TypesenseEngine::class, 'Pastel ` Nata', '`Pastel  Nata`'],
    'other engine' => [NullEngine::class, 'Pastel de Nata (2)', 'Pastel de Nata (2)'],
]);

it('sends filter values to Meilisearch', function () {
    ScoutFilterDish::$engine = MeilisearchEngine::class;

    $context = turbineContext(
        ['filters' => ['name' => ['type' => 'input_text', 'value' => 'Pastel "de" \\ Nata']]],
        filters: [new FilterInputText('name')],
    );

    $builder = (new Filters($context))
        ->handle(new ScoutBuilder(new ScoutFilterDish(), ''), fn (ScoutBuilder $builder) => $builder);

    $filter = (new ReflectionMethod(MeilisearchEngine::class, 'filters'))->invoke($builder->model->searchableUsing(), $builder);

    expect($filter)->toBe('name="Pastel \"de\" \\\\ Nata"');
});

it('builds the conditions of the search', function () {
    ScoutFilterDish::$engine = NullEngine::class;

    $context = turbineContext(
        ['filters' => ['name' => ['type' => 'input_text', 'value' => 'Pizza']]],
        filters: [new FilterInputText('name')],
    );

    $builder = new ScoutBuilder(new ScoutFilterDish(), '');
    $builder->wheres = ['name' => 'Sushi'];

    expect((new Filters($context))->handle($builder, fn (ScoutBuilder $builder) => $builder)->wheres)->toBe(['name' => 'Sushi']);
});
