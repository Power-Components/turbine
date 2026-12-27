<?php

use PowerComponents\Turbine\{Button, Fields};
use PowerComponents\Turbine\Components\Rules\{RuleActions, RuleManager};
use PowerComponents\Turbine\Support\Actions\ActionsResolver;
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};

it('determines if a row is selectable based on turbine rules', function () {
    $context = new ArrayGridContext(
        state: new State(),
        datasourceResolver: fn () => [],
        fields: new Fields()
    );

    $resolver = new ActionsResolver($context);

    $selectableRow = (object) [
        'id' => 1,
        '__turbine_rules' => [],
    ];

    expect($resolver->isRowSelectable($selectableRow, RuleManager::TYPE_CHECKBOX))->toBeTrue();

    $hiddenRow = (object) [
        'id' => 2,
        '__turbine_rules' => [
            [
                'forAction' => RuleManager::TYPE_CHECKBOX,
                'apply' => true,
                'hide' => true,
            ],
        ],
    ];

    expect($resolver->isRowSelectable($hiddenRow, RuleManager::TYPE_CHECKBOX))->toBeFalse();

    $disabledRow = (object) [
        'id' => 3,
        '__turbine_rules' => [
            [
                'forAction' => RuleManager::TYPE_CHECKBOX,
                'apply' => true,
                'disable' => true,
            ],
        ],
    ];

    expect($resolver->isRowSelectable($disabledRow, RuleManager::TYPE_CHECKBOX))->toBeFalse();
});

it('tells the client which buttons are disabled', function () {
    $context = new ArrayGridContext(
        state: new State(),
        datasourceResolver: fn () => [],
        fields: new Fields(),
        actionsResolver: fn () => [
            Button::add('always')->slot('Always')->disable(),
            Button::add('never')->slot('Never')->disable(false),
            Button::add('by_rule')->slot('By rule'),
        ],
        actionRulesResolver: fn () => [
            (new RuleActions('by_rule'))->when(fn ($row) => $row->id === 1)->setAttribute('disabled', 'disabled'),
        ],
        bulkActions: [Button::add('archive')->slot('Archive')->disable()],
    );

    $resolver = new ActionsResolver($context);
    $disabled = fn (int $id) => collect($resolver->forRow((object) ['id' => $id]))->pluck('disabled', 'id')->all();

    expect($disabled(1))->toBe(['always' => true, 'never' => false, 'by_rule' => true])
        ->and($disabled(2))->toBe(['always' => true, 'never' => false, 'by_rule' => false])
        ->and($resolver->forSelection()[0]->disabled)->toBeTrue()
        ->and($resolver->forRow((object) ['id' => 1])[0]->attributes)->not->toHaveKey('disabled');
});
