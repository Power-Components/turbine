<?php

namespace PowerComponents\Turbine\Concerns\State;

use PowerComponents\Turbine\Support\ColumnDefinition;

trait ResolvesSummaries
{
    public function hasSummarizeInColumns(): bool
    {
        if (! $this->hasResolvedColumns()) {
            return false;
        }

        foreach (ColumnDefinition::fromList($this->declaredColumns()) as $column) {
            if (! empty($column->properties['summarize'] ?? null)) {
                return true;
            }
        }

        return false;
    }
}
