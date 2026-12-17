<?php

namespace PowerComponents\Turbine\Tests\Feature;

use PowerComponents\Turbine\Column;
use PowerComponents\Turbine\Support\ColumnDefinition;
use stdClass;

it('normalizes a Column object into ColumnDefinition', function () {
    $sortCallback = fn ($query, $direction) => $query;
    $summaryCallback = fn ($values) => $values->sum();

    $column = Column::make('Price', 'price_formatted', 'price')
        ->searchable()
        ->sortable()
        ->hidden(isHidden: true, isForceHidden: false)
        ->visibleInExport(true)
        ->sticky('right')
        ->headerAttribute('text-right', 'color: red')
        ->bodyAttribute('font-bold')
        ->contentClasses('bg-green-100');

    $column->enableSort = true;
    $column->index = true;
    $column->isAction = false;
    $column->rawQueries = [['method' => 'whereRaw', 'sql' => 'price > 0', 'bindings' => []]];
    $column->properties = ['summarize' => ['sum' => ['footer' => true]]];
    $column->pluginData = ['inlineEdit' => ['enabled' => true]];
    $column->summaryCallbacks = ['total' => $summaryCallback];
    $column->sortCallback = $sortCallback;

    $def = ColumnDefinition::from($column);

    expect($def)->toBeInstanceOf(ColumnDefinition::class)
        ->and($def->title)->toBe('Price')
        ->and($def->field)->toBe('price_formatted')
        ->and($def->dataField)->toBe('price')
        ->and($def->dataFieldOrField())->toBe('price')
        ->and($def->searchable)->toBeTrue()
        ->and($def->sortable)->toBeTrue()
        ->and($def->enableSort)->toBeTrue()
        ->and($def->hidden)->toBeTrue()
        ->and($def->forceHidden)->toBeFalse()
        ->and($def->visibleInExport)->toBeTrue()
        ->and($def->isAction)->toBeFalse()
        ->and($def->sticky)->toBe('right')
        ->and($def->index)->toBeTrue()
        ->and($def->rawQueries)->toBe([['method' => 'whereRaw', 'sql' => 'price > 0', 'bindings' => []]])
        ->and($def->properties)->toBe(['summarize' => ['sum' => ['footer' => true]]])
        ->and($def->pluginData)->toBe(['inlineEdit' => ['enabled' => true]])
        ->and($def->summaryCallbacks)->toBe(['total' => $summaryCallback])
        ->and($def->sortCallback)->toBe($sortCallback);
});

it('normalizes an array into ColumnDefinition with defaults', function () {
    $def = ColumnDefinition::from([
        'field' => 'name',
        'title' => 'Dish Name',
        'searchable' => true,
        'sortable' => true,
        'sticky' => 'left',
        'headerClass' => 'ignored-presentation-field',
    ]);

    expect($def->field)->toBe('name')
        ->and($def->dataField)->toBe('')
        ->and($def->dataFieldOrField())->toBe('name')
        ->and($def->title)->toBe('Dish Name')
        ->and($def->searchable)->toBeTrue()
        ->and($def->sortable)->toBeTrue()
        ->and($def->enableSort)->toBeFalse()
        ->and($def->hidden)->toBeFalse()
        ->and($def->forceHidden)->toBeFalse()
        ->and($def->visibleInExport)->toBeNull()
        ->and($def->isAction)->toBeFalse()
        ->and($def->sticky)->toBe('left')
        ->and($def->index)->toBeFalse()
        ->and($def->rawQueries)->toBe([])
        ->and($def->properties)->toBe([])
        ->and($def->pluginData)->toBe([])
        ->and($def->summaryCallbacks)->toBe([])
        ->and($def->sortCallback)->toBeNull();
});

it('normalizes a stdClass into ColumnDefinition', function () {
    $column = new stdClass();
    $column->field = 'action';
    $column->title = 'Actions';
    $column->isAction = true;
    $column->forceHidden = true;
    $column->visibleInExport = false;

    $def = ColumnDefinition::from($column);

    expect($def->field)->toBe('action')
        ->and($def->title)->toBe('Actions')
        ->and($def->isAction)->toBeTrue()
        ->and($def->forceHidden)->toBeTrue()
        ->and($def->visibleInExport)->toBeFalse();
});

it('handles uninitialized typed properties on a dehydrated Column', function () {
    $column = Column::make('Name', 'name');
    unset($column->rawQueries, $column->properties, $column->pluginData, $column->summaryCallbacks, $column->sortCallback);

    $def = ColumnDefinition::from($column);

    expect($def->field)->toBe('name')
        ->and($def->rawQueries)->toBe([])
        ->and($def->properties)->toBe([])
        ->and($def->pluginData)->toBe([])
        ->and($def->summaryCallbacks)->toBe([])
        ->and($def->sortCallback)->toBeNull();
});
