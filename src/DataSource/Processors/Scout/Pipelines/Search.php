<?php

namespace PowerComponents\Turbine\DataSource\Processors\Scout\Pipelines;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Builder as ScoutBuilder;
use PowerComponents\Turbine\Contracts\Context;

final class Search
{
    public function __construct(protected Context $component) {}

    /** @param  ScoutBuilder<Model>  $builder
     * @return ScoutBuilder<Model> */
    public function handle(ScoutBuilder $builder, Closure $next): ScoutBuilder
    {
        $search = $this->component->state()->search;

        if (blank($search)) {
            return $next($builder);
        }

        // Engines that compare the text as it is, like `database`, would look for a trailing comma.
        $builder->query = filled($builder->query) ? $search.','.$builder->query : $search;

        return $next($builder);
    }
}
