<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Illuminate\Support\Collection;
use Mockery;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\DataTransformer;
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

function countingStateContext(int &$stateCalls, array $statePayload = []): Context
{
    $state = turbineContext($statePayload)->state();

    $context = Mockery::mock(Context::class);
    $context->allows('state')->andReturnUsing(function () use (&$stateCalls, $state) {
        $stateCalls++;

        return $state;
    });
    $context->allows('fields')->andReturn(turbineFields());
    $context->allows('shouldCollectActions')->andReturn(false);
    $context->allows('prepareActionRulesForRows')->andReturn([]);

    return $context;
}

function dishRows(): Collection
{
    return collect([
        (new Dish())->forceFill(['id' => 1, 'name' => 'a', 'price' => 1, 'in_stock' => true]),
        (new Dish())->forceFill(['id' => 2, 'name' => 'b', 'price' => 2, 'in_stock' => false]),
        (new Dish())->forceFill(['id' => 3, 'name' => 'c', 'price' => 3, 'in_stock' => true]),
    ]);
}

it('resolves the grid state once per transformer, not once per row', function () {
    $stateCalls = 0;
    $transformer = new DataTransformer(countingStateContext($stateCalls));

    $displayed = $transformer->transform(dishRows())->getCollection();
    $exported = $transformer->transformForExport(dishRows())->all();

    expect($stateCalls)->toBe(1)
        ->and($displayed)->toHaveCount(3)
        ->and($displayed->first())->toBeInstanceOf(Dish::class)
        ->and($exported)->toHaveCount(3)
        ->and($exported[0])->toBeInstanceOf(Dish::class);
});

it('returns plain rows when the state disables model support', function () {
    $stateCalls = 0;
    $transformer = new DataTransformer(countingStateContext($stateCalls, ['supportModel' => false]));

    $displayed = $transformer->transform(dishRows())->getCollection();
    $exported = $transformer->transformForExport(dishRows())->all();

    expect($displayed->first())->not->toBeInstanceOf(Dish::class)
        ->and($displayed->pluck('name')->all())->toBe(['a', 'b', 'c'])
        ->and($exported[0])->not->toBeInstanceOf(Dish::class);
});
