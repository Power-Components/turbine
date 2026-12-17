<?php

namespace PowerComponents\Turbine\Concerns\State;

use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\Support\ColumnDefinition;

/** @phpstan-require-implements Context */
trait ResolvesGridSorting
{
    public function resolveSortField(string $sortField): string
    {
        foreach (ColumnDefinition::fromList($this->declaredColumns()) as $column) {
            if ($column->field === $sortField) {
                if ($column->dataField !== '' && $column->dataField !== $sortField) {
                    return $column->dataField;
                }

                break;
            }
        }

        if (str_contains($sortField, '.') || $this->state()->ignoreTablePrefix) {
            return $sortField;
        }

        return $this->getCurrentTable().'.'.$sortField;
    }

    public function isValidSortField(string $sortField): bool
    {
        if (! $this->hasResolvedColumns()) {
            if (array_key_exists($sortField, $this->fields()->fields)) {
                return true;
            }
        }

        // Accept either the friendly `field` (sent by the header) or the
        // `dataField` (backward compatible with direct sortField assignments).
        return collect(ColumnDefinition::fromList($this->declaredColumns()))
            ->flatMap(fn (ColumnDefinition $column) => [$column->field, $column->dataField])
            ->filter()
            ->contains($sortField);
    }

    public function getSortCallback(string $field): ?\Closure
    {
        if (! $this->hasResolvedColumns()) {
            return null;
        }

        foreach (ColumnDefinition::fromList($this->declaredColumns()) as $column) {
            $matches = $column->dataField === $field || $column->field === $field;

            if ($matches && $column->sortCallback !== null) {
                return $column->sortCallback;
            }
        }

        return null;
    }
}
