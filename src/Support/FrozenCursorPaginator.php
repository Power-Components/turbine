<?php

namespace PowerComponents\Turbine\Support;

use Illuminate\Pagination\{Cursor, CursorPaginator};
use Illuminate\Support\Collection;

/**
 * Laravel builds the next/previous cursor from the page items when asked. Grids replace those items
 * with transformed rows that may lack the sort columns, so the cursors are read once from the raw rows.
 *
 * @template TKey of array-key
 * @template TValue
 *
 * @extends CursorPaginator<TKey, TValue>
 */
final class FrozenCursorPaginator extends CursorPaginator
{
    private ?Cursor $frozenNext = null;

    private ?Cursor $frozenPrevious = null;

    /**
     * @param  CursorPaginator<TKey, TValue>  $paginator
     * @return self<TKey, TValue>
     */
    public static function from(CursorPaginator $paginator): self
    {
        /** @var self<TKey, TValue> $frozen */
        $frozen = new self($paginator->items(), $paginator->perPage(), $paginator->cursor(), $paginator->getOptions());
        // The constructor reverses items of a "previous" cursor page; these are already in order.
        /** @var Collection<TKey, TValue> $items */
        $items = $paginator->getCollection();
        $frozen->items = $items;
        $frozen->hasMore = $paginator->hasMorePages();
        $frozen->frozenNext = $paginator->nextCursor();
        $frozen->frozenPrevious = $paginator->previousCursor();

        return $frozen;
    }

    public function nextCursor(): ?Cursor
    {
        return $this->frozenNext;
    }

    public function previousCursor(): ?Cursor
    {
        return $this->frozenPrevious;
    }
}
