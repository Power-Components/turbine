<?php

namespace PowerComponents\Turbine\Response;

final readonly class FilterSchema implements \JsonSerializable
{
    public function __construct(
        public string $key,
        public string $field,
        public string $column,
        public ?string $title = null,
        public ?string $searchKey = null,
        /** @var list<string> */
        public array $searchExamples = [],
    ) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'key' => $this->key,
            'field' => $this->field,
            'column' => $this->column,
            'title' => $this->title,
            'searchKey' => $this->searchKey,
            'searchExamples' => $this->searchExamples,
        ];
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->jsonSerialize();
    }
}
