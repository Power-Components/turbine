<?php

namespace PowerComponents\Turbine\Commands;

final readonly class EditCellResult
{
    public function __construct(
        public bool $ok,
        public ?string $error = null,
        public mixed $record = null,
        public ?string $field = null,
        public mixed $value = null,
        public bool $persisted = false,
        public bool $refreshRow = false,
    ) {}

    public static function rejected(string $error): self
    {
        return new self(ok: false, error: $error);
    }

    public static function succeeded(
        mixed $record,
        string $field,
        mixed $value,
        bool $persisted,
        bool $refreshRow = false,
    ): self {
        return new self(
            ok: true,
            record: $record,
            field: $field,
            value: $value,
            persisted: $persisted,
            refreshRow: $refreshRow,
        );
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public function toArray(): array
    {
        if (! $this->ok) {
            return ['ok' => false, 'error' => $this->error ?? ''];
        }

        return ['ok' => true];
    }
}
