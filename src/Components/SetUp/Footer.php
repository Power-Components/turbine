<?php

namespace PowerComponents\Turbine\Components\SetUp;

use PowerComponents\Turbine\Contracts\Definition;

class Footer implements Definition
{
    public string $name = 'footer';

    public int $perPage;

    /** @var list<int> */
    public array $perPageValues = [];

    public string $recordCount = '';

    public ?string $pagination = null;

    public string $includeViewOnTop = '';

    public string $includeViewOnBottom = '';

    public string $pageName = 'page';

    public bool $cursorPagination = false;

    /** @param  list<int>  $perPageValues */
    public function showPerPage(int $perPage = 10, array $perPageValues = [10, 25, 50, 100, 0]): Footer
    {
        if (! in_array($perPage, $perPageValues, true)) {
            $hasZero = in_array(0, $perPageValues, true);

            if ($hasZero) {
                $perPageValues = array_filter($perPageValues);
            }

            $perPageValues[] = $perPage;
            sort($perPageValues);

            if ($hasZero) {
                $perPageValues[] = 0;
            }
        }

        $this->perPage = $perPage;
        $this->perPageValues = $perPageValues;

        return $this;
    }

    /**
     * default full. other: short, min
     */
    public function showRecordCount(string $mode = 'full'): Footer
    {
        $this->recordCount = $mode;

        return $this;
    }

    /**
     * Paginates by cursor: no COUNT query and no OFFSET, so deep pages stay fast on large tables.
     * Only previous/next navigation; the primary key is appended as a tie-breaker to the sort.
     * Collection and Scout datasources keep the regular pagination.
     */
    public function cursorPagination(bool $enabled = true): Footer
    {
        $this->cursorPagination = $enabled;

        return $this;
    }

    /**
     * Custom pagination
     */
    public function pagination(string $viewPath): Footer
    {
        $this->pagination = $viewPath;

        return $this;
    }

    /**
     * Include custom view on top
     */
    public function includeViewOnTop(string $viewPath): Footer
    {
        $this->includeViewOnTop = $viewPath;

        return $this;
    }

    /**
     * Include custom view on bottom
     */
    public function includeViewOnBottom(string $viewPath): Footer
    {
        $this->includeViewOnBottom = $viewPath;

        return $this;
    }

    public function pageName(string $pageName = 'page'): Footer
    {
        $pageName = (string) preg_replace('/[^a-z0-9]/i', '', $pageName);

        if (trim($pageName) === '') {
            $pageName = 'page';
        }

        $this->pageName = $pageName;

        return $this;
    }
}
