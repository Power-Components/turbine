<?php

namespace PowerComponents\Turbine\Tests\Feature;

use PowerComponents\Turbine\Button;
use PowerComponents\Turbine\Components\Rules\RuleManager;
use PowerComponents\Turbine\Support\Actions\ButtonMacros;

it('returns only framework-neutral modifiers in standalone Turbine', function () {
    $modifiers = RuleManager::applicableModifiers();

    expect($modifiers)->toContain(
        'disable',
        'hide',
        'redirect',
        'rowClasses',
        'setAttribute',
        'toggleDetailVisibility',
    )->not->toContain(
        'bladeComponent',
        'detailView',
        'dispatch',
        'dispatchTo',
        'emit',
        'loop',
        'slot',
    );
});

it('always registers framework-agnostic Button macros in standalone Turbine', function () {
    ButtonMacros::register();

    foreach ([
        'link', 'class', 'id', 'tooltip', 'can', 'disable',
        'call', 'dispatch', 'dispatchTo', 'dispatchSelf', 'parent',
        'openModal', 'toggleDetail', 'route', 'confirm', 'confirmPrompt',
    ] as $macro) {
        expect(Button::hasMacro($macro))->toBeTrue();
    }

    $button = Button::make('edit')->dispatch('edit-row', ['id' => 1]);

    expect($button->eventMeta)->toBe(['type' => 'dispatch', 'event' => 'edit-row', 'params' => ['id' => 1]])
        ->and($button->attributes)->not->toHaveKey('wire:click');
});
