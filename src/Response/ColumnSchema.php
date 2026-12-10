<?php

namespace PowerComponents\Turbine\Response;

final readonly class ColumnSchema implements \JsonSerializable
{
    public function __construct(
        public string $field,
        public string $title,
        public bool $sortable,
        public bool $searchable,
        public bool $hidden,
        public ?string $sticky = null,
    ) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'field' => $this->field,
            'title' => $this->title,
            'sortable' => $this->sortable,
            'searchable' => $this->searchable,
            'hidden' => $this->hidden,
            'sticky' => $this->sticky,
        ];
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->jsonSerialize();
    }
}
