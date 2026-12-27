<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Illuminate\Http\Request;
use PowerComponents\Turbine\{Button, Column, Fields, Response};
use PowerComponents\Turbine\Components\Filters\FilterInputText;
use PowerComponents\Turbine\Components\Rules\RuleActions;
use PowerComponents\Turbine\Response\GridResponse;
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

function responseContext(array $statePayload = []): ArrayGridContext
{
    return new ArrayGridContext(
        state: State::fromArray(array_merge([
            'primaryKey' => 'id',
            'tableName' => 'dishes',
            'sortField' => 'id',
            'sortDirection' => 'asc',
            'setUp' => ['footer' => ['perPage' => 5, 'pageName' => 'page']],
        ], $statePayload)),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id')->add('name')->add('price'),
        columns: [
            Column::add()->title('Id')->field('id')->sortable(),
            Column::add()->title('Name')->field('name')->searchable()->sortable(),
        ],
        filters: [new FilterInputText('name')],
        actionsResolver: fn ($row) => [editButton((int) $row->id)],
    );
}

function editButton(int $id): Button
{
    $button = Button::add('edit')->slot('Edit');
    $button->eventMeta = ['type' => 'dispatch', 'event' => 'editDish', 'params' => ['id' => $id]];

    return $button;
}

it('builds a JSON envelope with data, meta, columns and filters', function () {
    $envelope = Response::make(responseContext())->envelope();

    expect($envelope->data)->toBeArray()->not->toBeEmpty()
        ->and($envelope->data[0])->toHaveKeys(['id', 'name'])
        ->and($envelope->meta->pagination->perPage)->toBe(5)
        ->and($envelope->meta->pagination->total)->toBe(Dish::query()->count())
        ->and($envelope->meta->pagination->currentPage)->toBe(1)
        ->and($envelope->meta->sort->field)->toBe('id')
        ->and($envelope->columns)->toHaveCount(2)
        ->and($envelope->columns[0]->all())->toMatchArray(['field' => 'id', 'sortable' => true, 'searchable' => false])
        ->and($envelope->columns[1]->all())->toMatchArray(['field' => 'name', 'searchable' => true, 'sticky' => null])
        ->and($envelope->filters[0]->key)->toBe('input_text')
        ->and($envelope->filters[0]->field)->toBe('name');
});

it('keys resolved action descriptors by primary key', function () {
    $envelope = Response::make(responseContext())->envelope();

    $firstId = (int) $envelope->data[0]['id'];

    expect($envelope->actions)->toHaveKey((string) $firstId)
        ->and($envelope->actions[(string) $firstId][0]->all())->toMatchArray([
            'id' => 'edit',
            'label' => 'Edit',
        ]);
});

it('echoes search state and narrows data in the envelope', function () {
    $envelope = Response::make(responseContext(['search' => 'Pastel']))->envelope();

    expect($envelope->meta->search)->toBe('Pastel')
        ->and($envelope->meta->pagination->total)->toBe(2);
});

it('produces a JSON response', function () {
    $response = Response::make(responseContext())->toResponse();

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('content-type'))->toContain('application/json');
});

it('omits filters and actions keys when they are empty', function () {
    $context = new ArrayGridContext(
        state: State::fromArray([
            'primaryKey' => 'id',
            'tableName' => 'dishes',
        ]),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id')->add('name'),
        columns: [
            Column::add()->title('Id')->field('id'),
        ],
        filters: [],
        actionsResolver: fn ($row) => [],
    );

    $envelope = Response::make($context)->envelope();

    expect($envelope->filters)->toBeNull()
        ->and($envelope->actions)->toBeNull()
        ->and($envelope->data)->toBeArray()
        ->and($envelope->meta)->not->toBeNull()
        ->and($envelope->columns)->toBeArray();
});

it('never sends a row address that would run code', function (string $url, bool $sent) {
    $context = new ArrayGridContext(
        state: State::fromArray(['primaryKey' => 'id', 'tableName' => 'dishes']),
        datasourceResolver: fn () => collect([['id' => 1]]),
        fields: (new Fields())->add('id'),
        columns: [Column::make('Id', 'id')],
        rowUrlResolver: fn () => $url,
    );

    expect(Response::make($context)->envelope()->rowUrls)->toBe($sent ? [1 => $url] : null);
})->with([
    ['/dishes/1?at=10:30', true],
    ['dishes/1', true],
    ['?dish=1', true],
    ['//example.com/1', true],
    ['HTTPS://example.com/1', true],
    ['http://localhost:8000/dishes/1', true],
    ['', false],
    ['JavaScript:alert(1)', false],
    [" \u{1}javascript:alert(1)", false],
    ["java\n\tscript:alert(1)", false],
    ['javascript:///%0aalert(1)', false],
    ['data:text/html,<script>alert(1)</script>', false],
    ['vbscript:x', false],
    ['mailto:a@example.com', false],
]);

it('exposes only the declared path of a dotted relation column', function () {
    $dish = (new Dish(['id' => 1, 'name' => 'Pastel']))
        ->setRelation('chef', new Dish(['name' => 'Ana', 'price' => 99.0, 'in_stock' => false]));

    $context = new ArrayGridContext(
        state: State::fromArray([
            'primaryKey' => 'id',
            'tableName' => 'dishes',
            'setUp' => ['footer' => ['perPage' => 5, 'pageName' => 'page']],
        ]),
        datasourceResolver: fn () => collect([$dish]),
        fields: (new Fields())->add('id')->add('chef_name', fn ($row) => $row->chef->name),
        columns: [Column::make('Chef', 'chef_name', 'chef.name')],
    );

    $row = Response::make($context)->envelope()->data[0];

    expect($row['chef'])->toBe(['name' => 'Ana'])
        ->and($row['chef_name'])->toBe('Ana')
        ->and($row)->not->toHaveKey('name');
});

it('omits actions denied by can and strips the payload of hidden ones', function () {
    $context = new ArrayGridContext(
        state: State::fromArray([
            'primaryKey' => 'id',
            'tableName' => 'dishes',
            'setUp' => ['footer' => ['perPage' => 5, 'pageName' => 'page']],
        ]),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id'),
        columns: [Column::make('Id', 'id')],
        actionsResolver: fn ($row) => [
            Button::add('delete')->slot('Delete')
                ->can(fn ($r) => (int) $r->id !== 1)
                ->dispatch('deleteDish', ['id' => (int) $row->id]),
            Button::add('edit')->slot('Edit')->dispatch('editDish', ['id' => (int) $row->id]),
        ],
        actionRulesResolver: fn ($row) => [
            (new RuleActions('edit'))->when(fn ($r) => (int) $r->id === 1)->hide(),
        ],
    );

    $actions = Response::make($context)->envelope()->actions;

    expect(array_column(array_map(fn ($a) => $a->all(), $actions['1']), 'id'))->toBe(['edit'])
        ->and($actions['1'][0]->all())->toMatchArray(['visible' => false, 'attributes' => []])
        ->and($actions['2'][1]->all()['attributes']['event'])->toMatchArray(['event' => 'editDish', 'params' => ['id' => 2]]);
});

it('does not let the request widen the output via primaryKey on the low-level API', function () {
    $request = Request::create('/grid', 'GET', ['turbine' => [
        'primaryKey' => 'price',
        'primaryKeyAlias' => 'in_stock',
        'columns' => [],
    ]]);

    $context = new ArrayGridContext(
        state: State::fromRequest($request),
        datasourceResolver: fn () => Dish::query(),
        fields: (new Fields())->add('id')->add('name'),
        columns: [Column::make('Name', 'name')->searchable()],
    );

    $row = Response::make($context)->envelope()->data[0];

    expect(array_keys($row))->toEqualCanonicalizing(['id', 'name']);
});

it('exposes sticky columns in the column schema', function () {
    $context = responseContext();
    $context->declaredColumns()[0]->sticky();
    $context->declaredColumns()[1]->sticky('right');

    expect(Response::make($context)->envelope()->columns[0]->all())->toMatchArray(['field' => 'id', 'sticky' => 'left'])
        ->and(Response::make($context)->envelope()->columns[1]->all())->toMatchArray(['field' => 'name', 'sticky' => 'right']);
});

it('names each column after the key of its cell when the SQL name differs', function () {
    $grid = fn (string $sortField): GridResponse => Response::make(new ArrayGridContext(
        state: State::fromArray([
            'primaryKey' => 'id',
            'tableName' => 'dishes',
            'sortField' => $sortField,
            'sortDirection' => 'desc',
            'setUp' => ['footer' => ['perPage' => 5, 'pageName' => 'page']],
        ]),
        datasourceResolver: fn () => Dish::query()->select('dishes.id', 'dishes.name as dish_name'),
        fields: (new Fields())->add('id')->add('dish_name'),
        columns: [Column::make('Dish', 'dish_name', 'dishes.name')->sortable()],
    ))->envelope();

    $field = $grid('id')->columns[0]->field;

    expect($grid('id')->data[0])->toHaveKey($field)
        ->and($grid($field)->data[0])->toMatchArray(['dish_name' => 'Sushi'])
        ->and($grid($field)->data)->toBe($grid('dishes.name')->data);
});
