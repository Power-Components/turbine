<?php

namespace PowerComponents\Turbine\DataSource;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\{Collection as BaseCollection, LazyCollection};
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\ManageLoops;

final class DataTransformer
{
    private RowTransformer $rowTransformer;

    private ActionProcessor $actionProcessor;

    private string $primaryKey;

    private bool $supportModel;

    public function __construct(protected Context $component)
    {
        $this->rowTransformer = new RowTransformer($component->fields());
        $this->actionProcessor = new ActionProcessor($component);
        $state = $component->state();

        $this->primaryKey = $state->primaryKey;
        $this->supportModel = $state->supportModel;
    }

    /** @param  BaseCollection<int, mixed>  $collection */
    public function transform(BaseCollection $collection): TransformResult
    {
        $actionsByRow = [];

        $loopInstance = app(ManageLoops::class);
        $loopInstance->addLoop($collection);

        $collectActions = $this->component->shouldCollectActions();

        $transformedCollection = $collection->map(function ($row, $index) use ($loopInstance, &$actionsByRow, $collectActions) {
            $loopInstance->incrementLoopIndices();

            $rowObject = (object) $row;

            $transformedData = $this->rowTransformer->transform($rowObject);

            $loopVars = $loopInstance->getLastLoop();

            $transformedData->__turbine_loop = $loopVars;
            $transformedData->__turbine_rules = $this->component->prepareActionRulesForRows($row, $loopVars);

            if ($collectActions) {
                $processedActions = $this->actionProcessor->process($rowObject);
                $transformedData->__turbine_actions = $processedActions;

                $primaryKeyValue = data_get($row, $this->primaryKey);

                if ($primaryKeyValue && is_scalar($primaryKeyValue) && ! empty($processedActions)) {
                    $actionsByRow[(string) $primaryKeyValue] = $processedActions;
                }
            }

            if ($this->supportModel && $row instanceof Model) {
                return (clone $row)->forceFill((array) $transformedData);
            }

            return $transformedData;
        });

        $loopInstance->popLoop();

        /** @var array<int|string, list<array<string, mixed>>> $actionsByRow */
        /** @var BaseCollection<int, mixed> $transformedCollection */
        return new TransformResult($transformedCollection, $actionsByRow);
    }

    /**
     * Lazily transform rows for export: applies the same field closures as the
     * display path (and force-fills the model so both transformed fields and raw
     * attributes stay available), but one row at a time so a cursor-backed source
     * is never fully materialized in memory. Actions/rules/loop bookkeeping — not
     * used by the export writer — are skipped.
     *
     * @param  iterable<int, mixed>  $rows
     * @return LazyCollection<int, mixed>
     */
    public function transformForExport(iterable $rows): LazyCollection
    {
        return LazyCollection::make(function () use ($rows) {
            foreach ($rows as $row) {
                $transformedData = $this->rowTransformer->transform((object) $row);

                if ($this->supportModel && $row instanceof Model) {
                    yield (clone $row)->forceFill((array) $transformedData);

                    continue;
                }

                yield $transformedData;
            }
        });
    }
}
