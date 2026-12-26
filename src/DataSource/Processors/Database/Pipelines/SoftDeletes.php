<?php

namespace PowerComponents\Turbine\DataSource\Processors\Database\Pipelines;

use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Support\UnionQuery;

/** @internal */
class SoftDeletes
{
    public function __construct(protected Context $component) {}

    public function handle(mixed $query, Closure $next): mixed
    {
        if (! ($query instanceof EloquentBuilder || $query instanceof MorphToMany)) {
            return $next($query);
        }

        $softDeletes = $this->component->state()->softDeletes;

        if ($query instanceof EloquentBuilder && $query->getQuery() instanceof UnionQuery) {
            $query->getQuery()->eachPart(function (EloquentBuilder|QueryBuilder $part) use ($softDeletes): void {
                if ($part instanceof EloquentBuilder && $part->hasMacro('onlyTrashed')) {
                    $this->handle($part, fn (mixed $part): mixed => $part);
                } elseif ($softDeletes === 'onlyTrashed') {
                    $part->whereRaw('1 = 0');
                }
            });
        } elseif ($query instanceof EloquentBuilder) {
            if ($softDeletes === 'withTrashed') {
                /** @phpstan-ignore method.notFound */
                $query->withTrashed();
            } elseif ($softDeletes === 'onlyTrashed') {
                /** @phpstan-ignore method.notFound */
                $query->onlyTrashed();
            }
        }

        return $next($query);
    }
}
