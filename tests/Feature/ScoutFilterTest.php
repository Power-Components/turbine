<?php

use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\{Builder as ScoutBuilder, Searchable};
use Laravel\Scout\Engines\{Engine, NullEngine, TypesenseEngine};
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
