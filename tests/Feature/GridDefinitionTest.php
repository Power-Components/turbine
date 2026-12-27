<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use PowerComponents\Turbine\{Button, Column, Fields, GridDefinition, Turbine};
use PowerComponents\Turbine\Components\Filters\FilterInputText;
use PowerComponents\Turbine\Components\Rules\RuleActions;
use PowerComponents\Turbine\Components\SetUp\Footer;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

class DishGrid extends GridDefinition
{
    public string $tableName = 'dishes';

    public int $perPage = 5;

    public function datasource(): mixed
    {
        return Dish::query();
    }

    public function fields(): Fields
    {
        return (new Fields())->add('id')->add('name')->add('price');
    }

    public function columns(): array
    {
        return [
            Column::make('Id', 'id')->sortable(),
            Column::make('Name', 'name')->searchable()->sortable(),
        ];
    }

    public function filters(): array
    {
        return [new FilterInputText('name')];
    }

    public function actions(object $row): array
    {
        return [
            Button::add('edit')->slot('Edit')->dispatch('editDish', ['id' => (int) $row->id]),
        ];
    }

    public function actionRules(object $row): array
    {
        return [
            (new RuleActions('edit'))->when(fn ($r) => (int) $r->id === 1)->hide(),
        ];
    }
}

function equivalentTurbine(array $state = []): Turbine
{
    return Turbine::make()
        ->datasource(fn () => Dish::query())
        ->fields((new Fields())->add('id')->add('name')->add('price'))
        ->columns(fn () => [
            Column::make('Id', 'id')->sortable(),
            Column::make('Name', 'name')->searchable()->sortable(),
        ])
        ->filters([new FilterInputText('name')])
        ->actions(fn ($row) => [
            Button::add('edit')->slot('Edit')->dispatch('editDish', ['id' => (int) $row->id]),
        ])
        ->actionRules(fn ($row) => [
            (new RuleActions('edit'))->when(fn ($r) => (int) $r->id === 1)->hide(),
        ])
        ->tableName('dishes')
        ->perPage(5)
        ->state($state);
}

describe('GridDefinition', function () {
    it('produces the same envelope as the equivalent Turbine chain', function () {
        $request = Request::create('/grid', 'GET');

        $fromDefinition = (new DishGrid())->envelope($request);
        $fromBuilder = equivalentTurbine()->envelope();

        expect($fromDefinition->all())->toEqual($fromBuilder->all());
    });

    it('produces the full JSON envelope', function () {
        $response = (new DishGrid())->envelope(Request::create('/grid', 'GET'));

        expect($response->data)->toHaveCount(5)
            ->and($response->data[0])->toHaveKeys(['id', 'name', 'price'])
            ->and($response->meta->pagination->perPage)->toBe(5)
            ->and($response->columns)->toHaveCount(2)
            ->and($response->filters[0]->all())->toMatchArray(['key' => 'input_text', 'field' => 'name']);
    });

    it('flows request state through the definition', function () {
        $response = (new DishGrid())->envelope(Request::create('/grid', 'GET', ['search' => 'Pastel']));

        expect($response->meta->search)->toBe('Pastel')
            ->and($response->meta->pagination->total)->toBe(2);
    });

    it('resolves actions and action rules per row', function () {
        $response = (new DishGrid())->envelope(Request::create('/grid', 'GET'));

        expect($response->actions['1'][0]->all())->toMatchArray(['id' => 'edit', 'visible' => false])
            ->and($response->actions['2'][0]->all())->toMatchArray(['id' => 'edit', 'visible' => true]);
    });

    it('produces a paginator with transformed rows', function () {
        $paginator = (new DishGrid())->toPaginator(Request::create('/grid', 'GET'));

        expect($paginator)->toBeInstanceOf(LengthAwarePaginator::class)
            ->and($paginator->perPage())->toBe(5)
            ->and($paginator->items()[0])->toBeArray()
            ->and($paginator->items()[0])->toHaveKeys(['id', 'name', 'price']);
    });

    it('exposes a context for exporting', function () {
        $context = (new DishGrid())->context(Request::create('/grid', 'GET'));

        expect($context)->toBeInstanceOf(Context::class)
            ->and($context->state()->tableName)->toBe('dishes');
    });

    it('produces a JSON response', function () {
        $response = (new DishGrid())->toResponse(Request::create('/grid', 'GET'));

        expect($response->getStatusCode())->toBe(200)
            ->and($response->headers->get('content-type'))->toContain('application/json');
    });

    it('serializes setUp declared on the definition', function () {
        $grid = new class() extends DishGrid
        {
            public function setUp(): array
            {
                return [
                    (new Footer())->showPerPage(50, [50, 100]),
                ];
            }
        };

        $response = $grid->envelope(Request::create('/grid', 'GET'));

        expect($response->meta->setup['footer'])
            ->toMatchArray(['perPage' => 50, 'perPageValues' => [50, 100]]);
    });

    it('starts in the order the definition says, until the request names another field', function (array $query, string $field, string $direction, array $ids) {
        $grid = new class() extends DishGrid
        {
            public string $sortField = 'price';

            public string $sortDirection = 'DESC';

            public function columns(): array
            {
                return [...parent::columns(), Column::make('Price', 'price')->hidden()];
            }
        };

        $envelope = $grid->envelope(Request::create('/grid', 'GET', $query));

        expect([$envelope->meta->sort->field, $envelope->meta->sort->direction])->toBe([$field, $direction])
            ->and(array_column($envelope->data, 'id'))->toBe($ids);
    })->with([
        'no sort' => [[], 'price', 'desc', [4, 1, 3, 2, 5]],
        'another search' => [['turbine' => ['search' => 'Pastel']], 'price', 'desc', [3, 2]],
        'another field, with no direction' => [['turbine' => ['sortField' => 'id']], 'id', 'asc', [1, 2, 3, 4, 5]],
        'another field, short form' => [['sortField' => 'id', 'sortDirection' => 'desc'], 'id', 'desc', [5, 4, 3, 2, 1]],
        'another direction' => [['turbine' => ['sortDirection' => 'asc']], 'price', 'asc', [5, 2, 3, 1, 4]],
    ]);

    it('sends the address of the rows that have one', function () {
        $grid = new class() extends DishGrid
        {
            public function rowUrl(object $row): ?string
            {
                return $row->in_stock ? "/dishes/{$row->id}" : null;
            }
        };

        expect($grid->envelope(Request::create('/grid', 'GET'))->rowUrls)->toBe([1 => '/dishes/1', 2 => '/dishes/2', 4 => '/dishes/4'])
            ->and((new DishGrid())->envelope(Request::create('/grid', 'GET'))->all())->not->toHaveKey('rowUrls');
    });
});
