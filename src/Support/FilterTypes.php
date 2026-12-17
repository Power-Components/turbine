<?php

namespace PowerComponents\Turbine\Support;

use PowerComponents\Turbine\Components\Filters\Types\{
    BooleanFilterType,
    DateFilterType,
    DateTimeFilterType,
    FilterType,
    InputTextFilterType,
    MultiSelectFilterType,
    NumberFilterType,
    SelectFilterType
};

final class FilterTypes
{
    /** @var array<string, FilterType>|null */
    private static ?array $types = null;

    public static function for(string $key): ?FilterType
    {
        $normalized = FilterBag::normalizeType($key);

        return self::all()[$normalized] ?? null;
    }

    public static function register(FilterType $type): void
    {
        self::boot();
        self::$types[$type->key()] = $type;
    }

    public static function acceptsArray(string $key, bool $isList): bool
    {
        return self::for($key)?->acceptsArray($isList) ?? false;
    }

    /**
     * @return array<string, FilterType>
     */
    public static function all(): array
    {
        self::boot();

        /** @var array<string, FilterType> $types */
        $types = self::$types;

        return $types;
    }

    public static function reset(): void
    {
        self::$types = null;
    }

    private static function boot(): void
    {
        if (self::$types !== null) {
            return;
        }

        self::$types = [];

        foreach ([
            new SelectFilterType(),
            new MultiSelectFilterType(),
            new BooleanFilterType(),
            new NumberFilterType(),
            new DateFilterType(),
            new DateTimeFilterType(),
            new InputTextFilterType(),
        ] as $type) {
            self::$types[$type->key()] = $type;
        }
    }
}
