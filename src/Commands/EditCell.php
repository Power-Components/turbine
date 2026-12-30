<?php

namespace PowerComponents\Turbine\Commands;

use Closure;
use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model};
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use PowerComponents\Turbine\{Column, Turbine};
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\ProcessDataSource;
use PowerComponents\Turbine\DataSource\Processors\Database\Pipelines\SoftDeletes;
use PowerComponents\Turbine\DataSource\Support\{Sql, UnionQuery};
use stdClass;
use Stringable;

final class EditCell
{
    public const array EDITORS = [
        'text', 'textarea', 'number', 'date', 'datetime', 'time', 'checkbox', 'toggle', 'dropdown', 'multiselect',
    ];

    public static function make(): self
    {
        return new self();
    }

    public function execute(Context $context, mixed $field = null, mixed $id = null, mixed $value = null): EditCellResult
    {
        $column = is_string($field) ? $this->handledColumn($context, $field) : null;
        $editor = $column !== null ? self::editorOf($column) : null;

        if ($column === null || $editor === null || ! is_scalar($id) || ! $this->isAcceptedShape($editor, $value)) {
            return EditCellResult::rejected((string) __('This value cannot be saved.'));
        }

        /** @var string $field */
        $query = $this->scopedQuery($context);
        $record = $this->scopedRecord($context, $query, (string) $id);

        if (! is_object($record) && ! is_array($record)) {
            return EditCellResult::rejected((string) __('This row cannot be edited.'));
        }

        $rulesRow = (object) ['__turbine_rules' => $context->prepareActionRulesForRows($record)];

        if ($record instanceof Model) {
            // Reload by key: a joined datasource may have filled the scoped model with another table's columns.
            // The datasource already returned the row, so the scopes of the model do not apply again.
            $key = $this->modelKey($context, $query, $record, (string) $id);
            $record = $key === null ? null : $record->newQueryWithoutScopes()->whereKey($key)->first();

            if ($record === null) {
                return EditCellResult::rejected((string) __('This row cannot be edited.'));
            }
        }

        if (! $this->canInlineEdit($column, $rulesRow, $record)) {
            return EditCellResult::rejected((string) __('This row cannot be edited.'));
        }

        $config = data_get($column, 'pluginData.inlineEdit');
        $config = is_array($config) ? $config : [];
        $value = $this->normalize($editor, $value);

        $validator = Validator::make(
            ['value' => $value],
            $this->validationRules($context, $editor, $config, $column, $record),
            [],
            ['value' => self::text(data_get($column, 'title')) ?: $field],
        );

        if ($validator->fails()) {
            return EditCellResult::rejected((string) $validator->errors()->first('value'));
        }

        $persisted = false;
        $saveUsing = $config['saveUsing'] ?? null;

        if ($saveUsing instanceof Closure) {
            $saveUsing($record, $value);
            $persisted = true;
        } elseif ($record instanceof Model) {
            $attribute = $this->modelAttribute($context, $field, $record);

            if ($attribute === null) {
                return EditCellResult::rejected((string) __('This value cannot be saved.'));
            }

            $record->setAttribute($attribute, $value);
            $record->save();
            $persisted = true;
        }

        $after = $config['after'] ?? null;

        if ($after instanceof Closure) {
            $after($record, $value);
        }

        return EditCellResult::succeeded(
            record: $record,
            field: $field,
            value: $value,
            persisted: $persisted,
            refreshRow: ($config['refreshRow'] ?? false) === true,
        );
    }

    /** @param  Column|array<string, mixed>|stdClass  $column */
    public static function editorOf(Column|array|stdClass $column): ?string
    {
        $editor = data_get($column, 'pluginData.inlineEdit.editor');

        return is_string($editor) && in_array($editor, self::EDITORS, true) ? $editor : null;
    }

    /** @return Column|array<string, mixed>|stdClass|null */
    private function handledColumn(Context $context, string $field): Column|array|stdClass|null
    {
        foreach ($context->declaredColumns() as $column) {
            if ($column instanceof Column || $column instanceof stdClass || is_array($column)) {
                /** @var Column|array<string, mixed>|stdClass $column */
                if (self::editorOf($column) !== null && data_get($column, 'dataField', data_get($column, 'field')) === $field) {
                    return $column;
                }
            }
        }

        return null;
    }

    private function scopedQuery(Context $context): mixed
    {
        $datasource = ProcessDataSource::make($context)->resolveDatasource();
        $query = Turbine::applyTransformQuery($context, is_array($datasource) ? collect($datasource) : $datasource);

        return $query instanceof EloquentBuilder || $query instanceof QueryBuilder
            ? app(Pipeline::class)->send($query)->through([new SoftDeletes($context)])->thenReturn()
            : $query;
    }

    /**
     * @return array<mixed>|object|null
     */
    private function scopedRecord(Context $context, mixed $query, string $id): array|object|null
    {
        if ($id === '' || str_contains($id, '.') || str_contains($id, '*')) {
            return null;
        }

        if ($query instanceof Collection) {
            $row = $query->first($this->hasKey($context, $id));
        } elseif ($query instanceof EloquentBuilder || $query instanceof QueryBuilder) {
            /** @var EloquentBuilder<Model>|QueryBuilder $query */
            $row = Sql::findRow($query, $context->state()->primaryKey, $id);
        } else {
            return null;
        }

        return is_object($row) || is_array($row) ? $row : null;
    }

    /** The key of the model behind the row. Null when there is not exactly one. */
    private function modelKey(Context $context, mixed $query, Model $record, string $id): mixed
    {
        $primaryKey = $context->state()->primaryKey;
        $keyName = $record->getKeyName();
        $isKey = in_array($primaryKey, [$keyName, $record->getQualifiedKeyName()], true);

        if ($query instanceof EloquentBuilder && ! $query->getQuery() instanceof UnionQuery) {
            // The query already has the condition on the row. A joined table can have a column with the name of the key.
            $keys = $isKey ? collect([$id]) : $query->toBase()
                ->cloneWithout(['columns', 'groups', 'havings', 'orders'])
                ->cloneWithoutBindings(['select', 'groupBy', 'having', 'order'])
                ->distinct()->limit(2)->pluck(Sql::tableName($query).'.'.$keyName);

            return $keys->count() === 1 ? $keys->first() : null;
        }

        if ($query instanceof Collection) {
            $rows = $query->filter($this->hasKey($context, $id));
        } else {
            /** @var EloquentBuilder<Model>|QueryBuilder $query */
            $union = Sql::baseQuery($query);
            $rows = $union instanceof UnionQuery && $union->selectsKeyOf($record) ? $query->get() : collect();
        }

        $keys = $rows->map(fn (mixed $row): mixed => $row instanceof Model ? $row->getRawOriginal($keyName) : data_get($row, $keyName))->unique();

        return $keys->count() === 1 ? $keys->first() ?? ($isKey ? $id : null) : null;
    }

    private function hasKey(Context $context, string $id): Closure
    {
        return function (mixed $row) use ($context, $id): bool {
            $key = data_get($row, $context->state()->realPrimaryKey());

            return is_scalar($key) && (string) $key === $id;
        };
    }

    /** @param  Column|array<string, mixed>|stdClass  $column */
    private function canInlineEdit(Column|array|stdClass $column, mixed $rulesRow, mixed $record): bool
    {
        $appliedRules = collect((array) data_get($rulesRow, '__turbine_rules'))->where('apply', true);

        if ($appliedRules->contains(fn ($rule) => (bool) data_get($rule, 'fieldHideEditOnClick'))
            || data_get($appliedRules->last(), 'editOnClickVisibility') === 'hide') {
            return false;
        }

        $when = data_get($column, 'pluginData.inlineEdit.when', true);

        return $when instanceof Closure ? (bool) $when($record) : (bool) $when;
    }

    private function isAcceptedShape(string $editor, mixed $value): bool
    {
        if ($editor === 'multiselect') {
            return $value === null || (is_array($value) && array_is_list($value) && collect($value)->every(fn ($item) => is_scalar($item)));
        }

        return $value === null || is_scalar($value);
    }

    private function normalize(string $editor, mixed $value): mixed
    {
        if ($value === '' && ! in_array($editor, ['text', 'textarea'], true)) {
            return null;
        }

        if (in_array($editor, ['checkbox', 'toggle'], true) && $value !== null) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $value;
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $config
     * @param  Column|array<string, mixed>|stdClass  $column
     * @return array<string, list<mixed>>
     */
    private function validationRules(Context $context, string $editor, array $config, Column|array|stdClass $column, mixed $record): array
    {
        $userRules = $config['rules'] ?? [];
        $userRules = $userRules instanceof Closure ? $userRules($record) : $userRules;
        $userRules = is_string($userRules) ? explode('|', $userRules) : array_values((array) $userRules);

        $editorRules = [];
        $itemRules = [];

        $format = ['datetime' => 'date_format:Y-m-d H:i', 'time' => 'date_format:H:i'][$editor] ?? null;

        if ($format !== null) {
            $editorRules[] = $format;
        }

        if (! ($config['withoutEditorRules'] ?? false)) {
            $allowed = fn () => collect($this->options($column))->pluck('value')
                ->merge(array_values(array_filter((array) data_get($record, $this->attributeName($context, self::text(data_get($column, 'dataField') ?: data_get($column, 'field')))), 'is_scalar')))
                ->map(fn ($value) => is_bool($value) ? (int) $value : $value)
                ->all();

            match ($editor) {
                'text', 'textarea' => $editorRules[] = 'string',
                'number' => $editorRules[] = 'numeric',
                'date' => $editorRules[] = 'date_format:Y-m-d',
                'checkbox', 'toggle' => $editorRules[] = 'boolean',
                'dropdown' => $editorRules[] = Rule::in($allowed()),
                'multiselect' => [$editorRules[] = 'array', $itemRules[] = Rule::in($allowed())],
                default => null,
            };
        }

        if ($editorRules === []) {
            return ['value' => $userRules];
        }

        $rules = ['value' => in_array('required', $userRules, true)
            ? [...$userRules, ...$editorRules]
            : [...$userRules, 'nullable', ...$editorRules]];

        if ($itemRules !== []) {
            $rules['value.*'] = $itemRules;
        }

        return $rules;
    }

    /**
     * @param  Column|array<string, mixed>|stdClass  $column
     * @return list<array{value: mixed, label: string}>
     */
    private function options(Column|array|stdClass $column): array
    {
        $options = data_get($column, 'pluginData.inlineEdit.options', []);
        $options = $options instanceof Closure ? $options() : $options;
        $options = is_iterable($options) ? collect($options) : collect();

        $isTyped = $options->isNotEmpty() && $options->every(fn ($option) => is_array($option) && array_key_exists('value', $option));

        $normalized = $isTyped
            ? $options->map(fn (array $option) => ['value' => $option['value'], 'label' => strval($option['label'] ?? $option['value'])])
            : $options->map(fn ($label, $value) => ['value' => $value, 'label' => strval($label)]);

        return array_values($normalized->all());
    }

    private function attributeName(Context $context, string $field): string
    {
        $table = $context->getCurrentTable();
        $prefix = $table !== '' ? $table.'.' : '';

        return $prefix !== '' && str_starts_with($field, $prefix) ? substr($field, strlen($prefix)) : $field;
    }

    private function modelAttribute(Context $context, string $field, Model $model): ?string
    {
        $prefix = $model->getTable().'.';
        $attribute = str_starts_with($field, $prefix) ? substr($field, strlen($prefix)) : $this->attributeName($context, $field);

        if ($attribute === '' || str_contains($attribute, '.') || $attribute === $model->getKeyName()) {
            return null;
        }

        return $attribute;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) || $value instanceof Stringable ? (string) $value : '';
    }
}
