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
        /** @var list<array{value: bool|float|int|string, label: string}>|null null when the filter has no list of options */
        public ?array $options = null,
        /** @var list<string>|null null when the filter takes no operator */
        public ?array $operators = null,
        /** @var array{min?: string, max?: string}|string|null */
        public array|string|null $placeholder = null,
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
            'options' => $this->options,
            'operators' => $this->operators,
            'placeholder' => $this->placeholder,
        ];
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->jsonSerialize();
    }
}
