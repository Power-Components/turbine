<?php

use PowerComponents\Turbine\Column;
use PowerComponents\Turbine\Components\Filters\{FilterManager, FilterSelect};
use PowerComponents\Turbine\Support\State\{PersistedState, StatePersister};

it('serializes state and generates correct key name', function () {
    $persister = new StatePersister();

    $key = $persister->getPersistKeyName('users_table', 'custom');
    expect($key)->toContain('pg:custom-users_table');

    $json = $persister->serializeState(
        persistItems: ['columns', 'filters', 'sorting'],
        tableItem: '',
        columns: [Column::make('Name', 'name')],
        filters: ['select' => ['status' => 'active']],
        enabledFilters: [['field' => 'status', 'label' => 'Status']],
        filterBuilder: [],
        sortField: 'name',
        sortDirection: 'asc',
        sortArray: [],
        multiSort: false
    );

    $decoded = json_decode($json, true);

    expect($decoded)->toHaveKeys(['columns', 'filters', 'sortField', 'sortDirection'])
        ->and($decoded)->not->toHaveKey('enabledFilters')
        ->and($decoded['sortField'])->toBe('name')
        ->and($decoded['filters']['select']['status'])->toBe('active');
});

it('applies default filters using FilterManager', function () {
    $manager = new FilterManager();

    $filter = (new FilterSelect('Status', 'status'))
        ->default('active');

    $filters = [];

    $applied = $manager->applyDefaults(
        declaredFilters: [$filter],
        filters: $filters,
    );

    expect($applied)->toBeTrue()
        ->and($filters['status'])->toMatchArray(['type' => 'select', 'value' => 'active']);
});

it('serializes and hydrates typed PersistedState payloads and supports custom key namespaces', function () {
    $persister = new StatePersister();

    expect($persister->getPersistKeyName('dishes', 'v7', namespace: 'pg7', scopeUser: false))
        ->toBe('pg7:v7-dishes');

    $json = PersistedState::serializePayload(
        persistItems: ['columns', 'filters', 'sorting'],
        tableItem: '',
        columns: [Column::make('Name', 'name')->hidden()],
        filters: ['name' => ['type' => 'input_text', 'value' => 'Pastel']],
        enabledFilters: [],
        filterBuilder: ['match' => 'and', 'rows' => [['column' => 'name', 'operator' => 'contains', 'value' => 'Nata']]],
        sortField: 'name',
        sortDirection: 'desc',
        sortArray: ['name' => 'desc'],
        multiSort: true,
        columnOrder: ['name'],
        columnWidths: ['name' => 220],
    );

    /** @var array<string, mixed> $decoded */
    $decoded = json_decode($json, true);
    $decoded['enabledFilters'] = [['field' => 'name', 'label' => 'Dish'], ['field' => '', 'label' => 'Invalid']];
    $decoded['sortDirection'] = 'invalid; DROP TABLE';

    $typed = PersistedState::fromArray($decoded);

    expect($typed->hasColumns)->toBeTrue()
        ->and($typed->columns)->toBe(['name' => true])
        ->and($typed->columnOrder)->toBe(['name'])
        ->and($typed->columnWidths)->toBe(['name' => 220])
        ->and($typed->hasFilters)->toBeTrue()
        ->and($typed->filters['name']['value'])->toBe('Pastel')
        ->and($typed->enabledFilters)->toBe([['field' => 'name', 'label' => 'Dish']])
        ->and($typed->hasFilterBuilder)->toBeTrue()
        ->and($typed->filterBuilder['rows'][0]['value'])->toBe('Nata')
        ->and($typed->hasSorting)->toBeTrue()
        ->and($typed->sortField)->toBe('name')
        ->and($typed->sortDirection)->toBe('asc')
        ->and($typed->sortArray)->toBe(['name' => 'desc'])
        ->and($typed->multiSort)->toBeTrue();
});
