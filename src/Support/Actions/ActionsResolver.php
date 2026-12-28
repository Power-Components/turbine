<?php

namespace PowerComponents\Turbine\Support\Actions;

use Closure;
use PowerComponents\Turbine\Button;
use PowerComponents\Turbine\Components\Rules\{BaseRule, RuleManager};
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\Response\ActionDescriptor;

class ActionsResolver
{
    public function __construct(private Context $context) {}

    /** @return list<ActionDescriptor> */
    public function forRow(object $row): array
    {
        if (! method_exists($this->context, 'actions')) {
            return [];
        }

        /** @var list<Button> $buttons */
        $buttons = (array) $this->context->actions($row);

        $rules = $this->rules($row);
        $descriptors = [];

        foreach ($buttons as $button) {
            if (! $button instanceof Button) {
                continue;
            }

            // `can` is authorization: a denied action must not reach the client
            // at all, not even its event payload or link.
            $can = $button->can;

            if (! ($can instanceof Closure ? $can($row) : $can)) {
                continue;
            }

            $descriptors[] = $this->createDescriptor(
                $this->describe($button, $row, $rules),
            );
        }

        return $descriptors;
    }

    /** @return list<ActionDescriptor> */
    public function forSelection(): array
    {
        if (! method_exists($this->context, 'bulkActions')) {
            return [];
        }

        $descriptors = [];

        foreach ((array) $this->context->bulkActions() as $button) {
            if ($button instanceof Button && ($button->can instanceof Closure ? ($button->can)() : $button->can)) {
                $descriptors[] = $this->createDescriptor($this->describe($button, new \stdClass(), []));
            }
        }

        return $descriptors;
    }

    /** Whether the checkbox rules let the user select the row. Null when there is no such rule. */
    public function canSelect(object $row): ?bool
    {
        // A row of the page brings its rules: fields() may have changed the values they were evaluated on.
        $rules = data_get($row, '__turbine_rules') ?? $this->context->prepareActionRulesForRows($row);

        return collect((array) $rules)->contains('forAction', RuleManager::TYPE_CHECKBOX)
            ? $this->isRowSelectable(['__turbine_rules' => $rules], RuleManager::TYPE_CHECKBOX)
            : null;
    }

    /**
     * The rules of one record, in the shape isRowSelectable() and EditCell read.
     *
     * @return list<array{forAction: string, apply: bool, hide: bool, disable: bool, editOnClickVisibility: mixed, fieldHideEditOnClick: bool}>
     */
    public function evaluateRules(object $record): array
    {
        return array_map(function (BaseRule $rule) use ($record): array {
            $apply = $this->conditionPasses($rule, $record);

            return [
                'forAction' => $rule->forAction,
                'apply' => $apply,
                'hide' => $apply && (bool) data_get($rule->rule, 'hide'),
                'disable' => $apply && (bool) data_get($rule->rule, 'disable'),
                'editOnClickVisibility' => $apply ? data_get($rule->rule, 'editOnClickVisibility') : null,
                'fieldHideEditOnClick' => $apply && (bool) data_get($rule->rule, 'fieldHideEditOnClick'),
            ];
        }, $this->rules($record));
    }

    public function isRowSelectable(mixed $row, string $forAction = 'checkbox'): bool
    {
        $rules = (array) data_get($row, '__turbine_rules', []);
        $rule = collect($rules)
            ->where('apply', true)
            ->where('forAction', $forAction)
            ->last();

        if ($rule === null) {
            return true;
        }

        return ! ((bool) data_get($rule, 'hide') || (bool) data_get($rule, 'disable'));
    }

    protected function createDescriptor(DescriptorData $desc): ActionDescriptor
    {
        return new ActionDescriptor(
            id: $desc->id,
            label: $desc->label,
            icon: $desc->icon,
            tag: $desc->tag,
            visible: $desc->visible,
            disabled: $desc->disabled,
            attributes: $desc->attributes,
            confirm: $desc->confirm,
        );
    }

    /** @param  list<BaseRule>  $rules */
    protected function describe(Button $button, object $row, array $rules): DescriptorData
    {
        $visible = true;

        $attributes = $button->attributes;
        $label = $button->slot;

        foreach ($rules as $rule) {
            if ($rule->forAction !== $button->action || ! $this->conditionPasses($rule, $row)) {
                continue;
            }

            if (data_get($rule->rule, 'hide')) {
                $visible = false;
            }

            $slot = data_get($rule->rule, 'slot');

            if (is_string($slot)) {
                $label = $slot;
            }

            foreach ((array) data_get($rule->rule, 'setAttribute', []) as $set) {
                $attribute = data_get($set, 'attribute');

                if (is_string($attribute)) {
                    $attributes[$attribute] = data_get($set, 'value');
                }
            }
        }

        // Read before publicAttributes() takes it out: the client gets it as `disabled`, not as an attribute.
        $disabled = ($attributes['disabled'] ?? false) !== false;
        $attributes = $this->publicAttributes($attributes);

        if ($button->eventMeta !== []) {
            $attributes['event'] = $button->eventMeta;
        }

        // A hidden action keeps its slot so the UI stays stable, but carries no
        // payload (event params, links, ids) that the viewer cannot use.
        if (! $visible) {
            $attributes = [];
        }

        return new DescriptorData(
            id: $button->action,
            label: $label,
            icon: $button->icon ?: null,
            tag: $button->tag,
            visible: $visible,
            disabled: $disabled,
            attributes: $attributes,
            confirm: $visible && $button->confirm !== null
                ? ['message' => $button->confirm, 'prompt' => $button->confirmValue]
                : null,
        );
    }

    /** @return list<BaseRule> */
    private function rules(object $row): array
    {
        return method_exists($this->context, 'actionRules')
            ? array_values(array_filter((array) $this->context->actionRules($row), fn ($rule) => $rule instanceof BaseRule))
            : [];
    }

    private function conditionPasses(BaseRule $rule, object $row): bool
    {
        $when = data_get($rule->rule, 'when');

        if ($when instanceof Closure) {
            return (bool) $when($row);
        }

        $unless = data_get($rule->rule, 'unless');

        if ($unless instanceof Closure) {
            return ! (bool) $unless($row);
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function publicAttributes(array $attributes): array
    {
        $stripped = [];

        foreach ($attributes as $key => $value) {
            $key = (string) $key;

            if (in_array($key, ['href', 'target', 'disabled'], true) || str_starts_with($key, 'wire:')) {
                continue;
            }

            $stripped[$key] = $value;
        }

        return $stripped;
    }
}
