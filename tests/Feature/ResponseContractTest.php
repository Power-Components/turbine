<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Pagination\{CursorPaginator, Paginator};
use Illuminate\Support\Facades\{DB, Schema};
use PowerComponents\Turbine\{Button, Column, Fields, Response};
use PowerComponents\Turbine\Components\Filters\{FilterBoolean, FilterDatePicker, FilterDateTimePicker, FilterInputText, FilterMultiSelect, FilterNumber, FilterSelect};
use PowerComponents\Turbine\Components\Rules\{RuleActions, RuleCheckbox};
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

function seedContractEventsTable(): void
{
    Schema::dropIfExists('contract_events');

    Schema::create('contract_events', function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->dateTime('event_date');
        $table->dateTime('event_at');
    });

    DB::table('contract_events')->insert([
        ['id' => 1, 'title' => 'Early Event', 'event_date' => '2026-01-05 12:00:00', 'event_at' => '2026-01-10 09:30:00'],
        ['id' => 2, 'title' => 'Mid Event', 'event_date' => '2026-01-12 18:00:00', 'event_at' => '2026-01-10 17:45:00'],
        ['id' => 3, 'title' => 'Late Event', 'event_date' => '2026-02-01 08:00:00', 'event_at' => '2026-01-11 10:00:00'],
    ]);
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function normalizeContractPayload(array $payload): array
{
    /** @var array<string, mixed> $normalized */
    $normalized = json_decode(json_encode($payload, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

    if (is_string($normalized['meta']['pagination']['next_cursor'] ?? null)) {
        $normalized['meta']['pagination']['next_cursor'] = '<cursor>';
    }

    if (is_string($normalized['meta']['pagination']['prev_cursor'] ?? null)) {
        $normalized['meta']['pagination']['prev_cursor'] = '<cursor>';
    }

    return $normalized;
}

/**
 * @return array<string, callable(): ArrayGridContext>
 */
function contractScenarios(): array
{
    $baseFields = fn (): Fields => (new Fields())->add('id')->add('name')->add('price')->add('in_stock');
    $baseColumns = fn (): array => [
        Column::make('Id', 'id')->sortable(),
        Column::make('Name', 'name')->searchable()->sortable(),
        Column::make('Price', 'price')->sortable(),
        Column::make('In stock', 'in_stock'),
    ];

    return [
        'simple' => fn (): ArrayGridContext => new ArrayGridContext(
            state: State::fromArray([
                'primaryKey' => 'id',
                'tableName' => 'dishes',
                'sortField' => 'id',
                'sortDirection' => 'asc',
                'setUp' => ['footer' => ['perPage' => 5, 'pageName' => 'page']],
            ]),
            datasourceResolver: fn () => Dish::query(),
            fields: $baseFields(),
            columns: $baseColumns(),
        ),
        'search' => fn (): ArrayGridContext => new ArrayGridContext(
            state: State::fromArray([
                'primaryKey' => 'id',
                'tableName' => 'dishes',
                'sortField' => 'id',
                'sortDirection' => 'asc',
                'search' => 'Pastel',
                'setUp' => ['footer' => ['perPage' => 5, 'pageName' => 'page']],
            ]),
            datasourceResolver: fn () => Dish::query(),
            fields: $baseFields(),
            columns: $baseColumns(),
        ),
        'sorting' => fn (): ArrayGridContext => new ArrayGridContext(
            state: State::fromArray([
                'primaryKey' => 'id',
                'tableName' => 'dishes',
                'sortField' => 'price',
                'sortDirection' => 'desc',
                'setUp' => ['footer' => ['perPage' => 5, 'pageName' => 'page']],
            ]),
            datasourceResolver: fn () => Dish::query(),
            fields: $baseFields(),
            columns: $baseColumns(),
        ),
        'pagination_standard' => function () use ($baseFields, $baseColumns): ArrayGridContext {
            Paginator::currentPageResolver(fn () => 2);

            return new ArrayGridContext(
                state: State::fromArray([
                    'primaryKey' => 'id',
                    'tableName' => 'dishes',
                    'sortField' => 'id',
                    'sortDirection' => 'asc',
                    'setUp' => ['footer' => ['perPage' => 2, 'pageName' => 'page']],
                ]),
                datasourceResolver: fn () => Dish::query(),
                fields: $baseFields(),
                columns: $baseColumns(),
            );
        },
        'pagination_cursor' => function () use ($baseFields, $baseColumns): ArrayGridContext {
            CursorPaginator::currentCursorResolver(fn () => null);

            return new ArrayGridContext(
                state: State::fromArray([
                    'primaryKey' => 'id',
                    'tableName' => 'dishes',
                    'sortField' => 'id',
                    'sortDirection' => 'asc',
                    'setUp' => ['footer' => ['perPage' => 2, 'pageName' => 'page', 'cursorPagination' => true]],
                ]),
                datasourceResolver: fn () => Dish::query(),
                fields: $baseFields(),
                columns: $baseColumns(),
            );
        },
        'filter_select' => fn (): ArrayGridContext => new ArrayGridContext(
            state: State::fromArray([
                'primaryKey' => 'id',
                'tableName' => 'dishes',
                'sortField' => 'id',
                'sortDirection' => 'asc',
                'filters' => ['name' => ['type' => 'select', 'value' => 'Sushi']],
                'setUp' => ['footer' => ['perPage' => 5, 'pageName' => 'page']],
            ]),
            datasourceResolver: fn () => Dish::query(),
            fields: $baseFields(),
            columns: $baseColumns(),
            filters: [
                (new FilterSelect('name'))
                    ->dataSource([
                        ['id' => 'Sushi', 'label' => 'Sushi (raw)', 'supplier_cost' => 12],
                        ['id' => 'Pizza', 'label' => 'Pizza (baked)', 'supplier_cost' => 9],
                    ])
                    ->optionValue('id')
                    ->optionLabel('label'),
            ],
        ),
        'filter_multi_select' => fn (): ArrayGridContext => new ArrayGridContext(
            state: State::fromArray([
                'primaryKey' => 'id',
                'tableName' => 'dishes',
                'sortField' => 'id',
                'sortDirection' => 'asc',
                'filters' => ['name' => ['type' => 'multi_select', 'value' => ['Sushi', 'Pizza']]],
                'setUp' => ['footer' => ['perPage' => 5, 'pageName' => 'page']],
            ]),
            datasourceResolver: fn () => Dish::query(),
            fields: $baseFields(),
            columns: $baseColumns(),
            filters: [new FilterMultiSelect('name')],
        ),
        'filter_boolean' => fn (): ArrayGridContext => new ArrayGridContext(
            state: State::fromArray([
                'primaryKey' => 'id',
                'tableName' => 'dishes',
                'sortField' => 'id',
                'sortDirection' => 'asc',
                'filters' => ['in_stock' => ['type' => 'boolean', 'value' => 'true']],
                'setUp' => ['footer' => ['perPage' => 5, 'pageName' => 'page']],
            ]),
            datasourceResolver: fn () => Dish::query(),
            fields: $baseFields(),
            columns: $baseColumns(),
            filters: [new FilterBoolean('in_stock')],
        ),
        'filter_number' => fn (): ArrayGridContext => new ArrayGridContext(
            state: State::fromArray([
                'primaryKey' => 'id',
                'tableName' => 'dishes',
                'sortField' => 'id',
                'sortDirection' => 'asc',
                'filters' => ['price' => ['type' => 'number', 'value' => ['start' => 10, 'end' => 20]]],
                'setUp' => ['footer' => ['perPage' => 5, 'pageName' => 'page']],
            ]),
            datasourceResolver: fn () => Dish::query(),
            fields: $baseFields(),
            columns: $baseColumns(),
            filters: [new FilterNumber('price')],
        ),
        'filter_date' => function (): ArrayGridContext {
            seedContractEventsTable();

            return new ArrayGridContext(
                state: State::fromArray([
                    'primaryKey' => 'id',
                    'tableName' => 'contract_events',
                    'sortField' => 'id',
                    'sortDirection' => 'asc',
                    'filters' => ['event_date' => [
                        'type' => 'date',
                        'value' => [
                            'start' => '2026-01-01 00:00:00',
                            'end' => '2026-01-15 23:59:59',
                            'formatted' => '2026-01-01 to 2026-01-15',
                        ],
                    ]],
                    'setUp' => ['footer' => ['perPage' => 5, 'pageName' => 'page']],
                ]),
                datasourceResolver: fn () => DB::table('contract_events'),
                fields: (new Fields())->add('id')->add('title')->add('event_date'),
                columns: [
                    Column::make('Id', 'id')->sortable(),
                    Column::make('Title', 'title'),
                    Column::make('Event Date', 'event_date'),
                ],
                filters: [new FilterDatePicker('event_date')],
            );
        },
        'filter_datetime' => function (): ArrayGridContext {
            seedContractEventsTable();

            return new ArrayGridContext(
                state: State::fromArray([
                    'primaryKey' => 'id',
                    'tableName' => 'contract_events',
                    'sortField' => 'id',
                    'sortDirection' => 'asc',
                    'filters' => ['event_at' => [
                        'type' => 'datetime',
                        'value' => [
                            'start' => '2026-01-10 08:00:00',
                            'end' => '2026-01-10 18:00:00',
                            'formatted' => '2026-01-10 08:00 to 2026-01-10 18:00',
                        ],
                    ]],
                    'setUp' => ['footer' => ['perPage' => 5, 'pageName' => 'page']],
                ]),
                datasourceResolver: fn () => DB::table('contract_events'),
                fields: (new Fields())->add('id')->add('title')->add('event_at'),
                columns: [
                    Column::make('Id', 'id')->sortable(),
                    Column::make('Title', 'title'),
                    Column::make('Event At', 'event_at'),
                ],
                filters: [new FilterDateTimePicker('event_at')],
            );
        },
        'filter_input_text' => fn (): ArrayGridContext => new ArrayGridContext(
            state: State::fromArray([
                'primaryKey' => 'id',
                'tableName' => 'dishes',
                'sortField' => 'id',
                'sortDirection' => 'asc',
                'filters' => ['name' => ['type' => 'input_text', 'value' => 'Pastel', 'op' => 'contains']],
                'setUp' => ['footer' => ['perPage' => 5, 'pageName' => 'page']],
            ]),
            datasourceResolver: fn () => Dish::query(),
            fields: $baseFields(),
            columns: $baseColumns(),
            filters: [new FilterInputText('name')],
        ),
        'actions_confirm' => fn (): ArrayGridContext => new ArrayGridContext(
            state: State::fromArray([
                'primaryKey' => 'id',
                'tableName' => 'dishes',
                'sortField' => 'id',
                'sortDirection' => 'asc',
                'setUp' => ['footer' => ['perPage' => 2, 'pageName' => 'page']],
            ]),
            datasourceResolver: fn () => Dish::query(),
            fields: $baseFields(),
            columns: $baseColumns(),
            actionsResolver: fn ($row) => [
                Button::add('delete')
                    ->slot('Delete')
                    ->confirm('Delete this dish?')
                    ->dispatch('deleteDish', ['id' => (int) $row->id]),
                Button::add('purge')
                    ->slot('Purge')
                    ->confirmPrompt('Type DELETE', 'DELETE'),
            ],
        ),
        'row_url' => fn (): ArrayGridContext => new ArrayGridContext(
            state: State::fromArray([
                'primaryKey' => 'id',
                'tableName' => 'dishes',
                'sortField' => 'id',
                'sortDirection' => 'asc',
                'setUp' => ['footer' => ['perPage' => 3, 'pageName' => 'page']],
            ]),
            datasourceResolver: fn () => Dish::query(),
            fields: $baseFields(),
            columns: $baseColumns(),
            rowUrlResolver: fn ($row) => $row->in_stock ? "/dishes/{$row->id}" : null,
        ),
        'selection' => fn (): ArrayGridContext => new ArrayGridContext(
            state: State::fromArray([
                'primaryKey' => 'id',
                'tableName' => 'dishes',
                'sortField' => 'id',
                'sortDirection' => 'asc',
                'setUp' => [
                    'checkbox' => ['attribute' => 'id'],
                    'footer' => ['perPage' => 2, 'pageName' => 'page'],
                ],
            ]),
            datasourceResolver: fn () => Dish::query(),
            fields: $baseFields(),
            columns: $baseColumns(),
            actionRulesResolver: fn ($row) => [
                (new RuleCheckbox())->when(fn ($r) => (int) $r->id === 1)->disable(),
            ],
        ),
        'bulk_actions' => fn (): ArrayGridContext => new ArrayGridContext(
            state: State::fromArray([
                'primaryKey' => 'id',
                'tableName' => 'dishes',
                'sortField' => 'id',
                'sortDirection' => 'asc',
                'setUp' => ['footer' => ['perPage' => 2, 'pageName' => 'page']],
            ]),
            datasourceResolver: fn () => Dish::query(),
            fields: $baseFields(),
            columns: $baseColumns(),
            actionRulesResolver: fn ($row) => [
                (new RuleCheckbox())->when(fn ($r) => (int) $r->id === 1)->disable(),
            ],
            bulkActions: [
                Button::add('restock')->slot('Restock'),
                Button::add('delete')->slot('Delete')->confirm('Delete the selected dishes?'),
            ],
        ),
    ];
}

it('matches the locked JSON response contract for scenario', function (string $scenario) {
    config()->set('app.timezone', 'UTC');

    $scenarios = contractScenarios();

    try {
        $context = $scenarios[$scenario]();
        $actual = normalizeContractPayload(Response::make($context)->toArray());
    } finally {
        Paginator::currentPageResolver(fn () => 1);
        CursorPaginator::currentCursorResolver(fn () => null);
    }

    $fixturePath = __DIR__."/../Fixtures/contracts/{$scenario}.json";

    expect(file_exists($fixturePath))->toBeTrue("Missing contract fixture: {$fixturePath}");

    /** @var array<string, mixed> $expected */
    $expected = json_decode((string) file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);

    expect($actual)->toBe($expected);
})->with([
    'simple' => ['simple'],
    'search' => ['search'],
    'sorting' => ['sorting'],
    'pagination_standard' => ['pagination_standard'],
    'pagination_cursor' => ['pagination_cursor'],
    'filter_select' => ['filter_select'],
    'filter_multi_select' => ['filter_multi_select'],
    'filter_boolean' => ['filter_boolean'],
    'filter_number' => ['filter_number'],
    'filter_date' => ['filter_date'],
    'filter_datetime' => ['filter_datetime'],
    'filter_input_text' => ['filter_input_text'],
    'actions_confirm' => ['actions_confirm'],
    'row_url' => ['row_url'],
    'selection' => ['selection'],
    'bulk_actions' => ['bulk_actions'],
]);

it('sends no confirmation for a button without one, nor for an action hidden by a rule', function () {
    $context = new ArrayGridContext(
        state: State::fromArray(['tableName' => 'dishes', 'setUp' => ['footer' => ['perPage' => 1]]]),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id'),
        columns: [Column::make('Id', 'id')],
        actionsResolver: fn ($row) => [
            Button::add('edit')->slot('Edit'),
            Button::add('delete')->slot('Delete')->confirm("Delete {$row->name}?"),
        ],
        actionRulesResolver: fn ($row) => [(new RuleActions('delete'))->when(fn () => true)->hide()],
    );

    [$edit, $delete] = Response::make($context)->envelope()->actions['1'];

    expect($edit->confirm)->toBeNull()
        ->and($delete->visible)->toBeFalse()
        ->and($delete->confirm)->toBeNull();
});
