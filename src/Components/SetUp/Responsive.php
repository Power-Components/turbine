<?php

namespace PowerComponents\Turbine\Components\SetUp;

use PowerComponents\Turbine\Contracts\Definition;
use PowerComponents\Turbine\Support\ColumnDefinition;

/** @codeCoverageIgnore */
final class Responsive implements Definition
{
    public string $name = 'responsive';

    public const ACTIONS_COLUMN_NAME = 'actions';

    public const CHECKBOX_COLUMN_NAME = 'checkbox';

    /** @var list<string> */
    public array $fixedColumns = ['id', self::CHECKBOX_COLUMN_NAME, self::ACTIONS_COLUMN_NAME];

    /** @var array<string, int> */
    public array $sortOrder = [];

    public function fixedColumns(string ...$columnNames): static
    {
        $this->fixedColumns = array_values($columnNames);

        return $this;
    }

    /** @param  string|list<string>  ...$columnNames */
    public function sortOrder(string|array ...$columnNames): static
    {
        if (is_array(data_get($columnNames, '0'))) {
            $columnNames = $columnNames[0];
        }

        foreach ((array) $columnNames as $key => $column) {
            if (is_int($key)) {
                /** @var string $column */
                $this->sortOrder[$column] = $key + 1;

                continue;
            }

            $this->sortOrder[$key] = intval($column);
        }

        return $this;
    }

    /**
     * True when the column should stay visible. Matches `field`, `dataField`,
     * the actions sentinel, and `fixedOnResponsive()`.
     *
     * @param  array<int, string>  $fixedColumns
     */
    public static function isColumnFixed(mixed $column, array $fixedColumns): bool
    {
        $definition = ColumnDefinition::tryFrom($column);

        if ($definition !== null) {
            if ($definition->field !== '' && in_array($definition->field, $fixedColumns, true)) {
                return true;
            }

            if ($definition->dataFieldOrField() !== '' && in_array($definition->dataFieldOrField(), $fixedColumns, true)) {
                return true;
            }

            if ($definition->isAction && in_array(self::ACTIONS_COLUMN_NAME, $fixedColumns, true)) {
                return true;
            }
        }

        return (bool) data_get($column, 'fixedOnResponsive');
    }

    /**
     * @param  array<string, int>  $sortOrder
     */
    public static function columnSortOrder(mixed $column, array $sortOrder): ?int
    {
        $definition = ColumnDefinition::tryFrom($column);

        if ($definition === null) {
            return null;
        }

        foreach ([$definition->field, $definition->dataFieldOrField()] as $key) {
            if ($key !== '' && array_key_exists($key, $sortOrder)) {
                return (int) $sortOrder[$key];
            }
        }

        return null;
    }
}
