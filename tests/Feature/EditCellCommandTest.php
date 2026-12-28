<?php

namespace PowerComponents\Turbine\Tests\Feature;

use PowerComponents\Turbine\{Column, Fields};
use PowerComponents\Turbine\Commands\{EditCell, EditCellResult};
use PowerComponents\Turbine\Components\Rules\{BaseRule, RuleEditOnClick, RuleRows};
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

it('executes EditCell headlessly to update an Eloquent model', function () {
    $dish = Dish::query()->firstOrFail();

    $column = Column::make('Name', 'name');
    $column->pluginData['inlineEdit'] = [
        'editor' => 'text',
        'rules' => ['required', 'min:3'],
    ];

    $context = new ArrayGridContext(
        state: State::fromArray(['primaryKey' => 'id', 'tableName' => 'dishes']),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id')->add('name'),
        columns: [$column],
    );

    $result = EditCell::make()->execute($context, 'name', $dish->id, 'Updated Dish');

    expect($result)->toBeInstanceOf(EditCellResult::class)
        ->and($result->ok)->toBeTrue()
        ->and($result->persisted)->toBeTrue()
        ->and($result->value)->toBe('Updated Dish')
        ->and($dish->fresh()->name)->toBe('Updated Dish');
});

it('rejects invalid format, validation errors, and denied permissions in EditCell', function () {
    $dish = Dish::query()->firstOrFail();
    $originalName = $dish->name;

    $nameColumn = Column::make('Name', 'name');
    $nameColumn->pluginData['inlineEdit'] = [
        'editor' => 'text',
        'rules' => ['required', 'min:5'],
    ];

    $priceColumn = Column::make('Price', 'price');
    $priceColumn->pluginData['inlineEdit'] = [
        'editor' => 'number',
        'when' => fn () => false,
    ];

    $context = new ArrayGridContext(
        state: State::fromArray(['primaryKey' => 'id', 'tableName' => 'dishes']),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id')->add('name')->add('price'),
        columns: [$nameColumn, $priceColumn],
    );

    $rejectedFormat = EditCell::make()->execute($context, 'name', $dish->id, ['invalid-array']);
    $rejectedValidation = EditCell::make()->execute($context, 'name', $dish->id, 'ab');
    $rejectedPermission = EditCell::make()->execute($context, 'price', $dish->id, 100);
    $rejectedScope = EditCell::make()->execute($context, 'name', 999999, 'Valid Name');

    expect($rejectedFormat->ok)->toBeFalse()
        ->and($rejectedFormat->error)->toBe('This value cannot be saved.')
        ->and($rejectedValidation->ok)->toBeFalse()
        ->and($rejectedValidation->error)->not->toBeEmpty()
        ->and($rejectedPermission->ok)->toBeFalse()
        ->and($rejectedPermission->error)->toBe('This row cannot be edited.')
        ->and($rejectedScope->ok)->toBeFalse()
        ->and($rejectedScope->error)->toBe('This row cannot be edited.')
        ->and($dish->fresh()->name)->toBe($originalName);
});

it('supports saveUsing and collection datasources in EditCell', function () {
    $saved = null;

    $column = Column::make('Name', 'name');
    $column->pluginData['inlineEdit'] = [
        'editor' => 'text',
        'saveUsing' => function ($row, $value) use (&$saved) {
            $saved = [$row['id'], $value];
        },
        'refreshRow' => true,
    ];

    $collectionContext = new ArrayGridContext(
        state: State::fromArray(['primaryKey' => 'id']),
        datasourceResolver: fn () => collect([['id' => 1, 'name' => 'Alpha']]),
        fields: (new Fields())->add('id')->add('name'),
        columns: [$column],
    );

    $result = EditCell::make()->execute($collectionContext, 'name', 1, 'Beta');

    expect($result->ok)->toBeTrue()
        ->and($result->persisted)->toBeTrue()
        ->and($result->refreshRow)->toBeTrue()
        ->and($saved)->toBe([1, 'Beta']);
});

it('does not save a cell that a rule locks', function (BaseRule $rule) {
    $column = Column::make('Name', 'name');
    $column->pluginData['inlineEdit'] = ['editor' => 'text'];

    $context = new ArrayGridContext(
        state: State::fromArray(['primaryKey' => 'id', 'tableName' => 'dishes']),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id')->add('name', fn (Dish $dish): string => strtoupper($dish->name)),
        columns: [$column],
        actionRulesResolver: fn () => [$rule],
    );

    $locked = EditCell::make()->execute($context, 'name', 4, 'Calzone');
    $open = EditCell::make()->execute($context, 'name', 1, 'Sashimi');

    expect($locked->ok)->toBeFalse()
        ->and($locked->error)->toBe('This row cannot be edited.')
        ->and($open->ok)->toBeTrue()
        ->and(Dish::query()->findMany([1, 4])->pluck('name')->all())->toBe(['Sashimi', 'Pizza']);
})->with([
    'the column' => [fn () => (new RuleEditOnClick('name'))->when(fn (Dish $dish) => $dish->name === 'Pizza')->disable()],
    'the whole row' => [fn () => (new RuleRows())->unless(fn (Dish $dish) => $dish->name !== 'Pizza')->disableEditOnClick()],
]);
