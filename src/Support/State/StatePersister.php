<?php

namespace PowerComponents\Turbine\Support\State;

use Illuminate\Support\Facades\{Cache, Cookie, Session};

class StatePersister
{
    public function getPersistKeyName(
        string $tableName,
        string $prefix = '',
        string $namespace = 'pg',
        bool $scopeUser = true,
    ): string {
        $base = $prefix !== ''
            ? $namespace.':'.$prefix.'-'.$tableName
            : $namespace.':'.$tableName;

        if (! $scopeUser) {
            return $base;
        }

        $principal = auth()->id();

        if ($principal === null || $principal === '') {
            $sessionId = session()->getId();
            $principal = is_string($sessionId) && $sessionId !== '' ? $sessionId : 'shared';
        }

        return $base.'-u'.(string) $principal;
    }

    /**
     * @param  list<string>  $persistItems
     * @param  array<int, mixed>  $columns
     * @param  array<string, mixed>  $filters
     * @param  list<array<string, mixed>>  $enabledFilters
     * @param  array<string, mixed>  $filterBuilder
     * @param  array<string, string>  $sortArray
     * @param  list<string>  $columnOrder
     * @param  array<string, mixed>  $columnWidths
     */
    public function serializeState(
        array $persistItems,
        string $tableItem,
        array $columns,
        array $filters,
        array $enabledFilters,
        array $filterBuilder,
        ?string $sortField,
        ?string $sortDirection,
        array $sortArray,
        bool $multiSort,
        bool $persistFilterBuilder = false,
        array $columnOrder = [],
        array $columnWidths = [],
    ): string {
        return PersistedState::serializePayload(
            persistItems: $persistItems,
            tableItem: $tableItem,
            columns: $columns,
            filters: $filters,
            enabledFilters: $enabledFilters,
            filterBuilder: $filterBuilder,
            sortField: $sortField,
            sortDirection: $sortDirection,
            sortArray: $sortArray,
            multiSort: $multiSort,
            persistFilterBuilder: $persistFilterBuilder,
            columnOrder: $columnOrder,
            columnWidths: $columnWidths,
        );
    }

    public function save(
        string $key,
        string $jsonState,
        ?string $driver = null,
        ?string $store = null
    ): void {
        $driver ??= config('turbine.persist_driver', 'cookies');
        $storeName = $store ?? config('turbine.persist_driver_store');
        $storeNameStr = is_string($storeName) ? $storeName : null;

        match ($driver) {
            'session' => Session::put($key, $jsonState),
            'cache' => Cache::store($storeNameStr)->put($key, $jsonState),
            default => Cookie::queue($key, $jsonState, 60 * 24 * 365 * 5),
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    public function retrieve(
        string $key,
        ?string $driver = null,
        ?string $store = null
    ): ?array {
        $driver ??= config('turbine.persist_driver', 'cookies');
        $storeName = $store ?? config('turbine.persist_driver_store');
        $storeNameStr = is_string($storeName) ? $storeName : null;

        /** @var string|null $storage */
        $storage = match ($driver) {
            'session' => Session::get($key),
            'cache' => Cache::store($storeNameStr)->get($key),
            default => Cookie::get($key),
        };

        if ($storage === null || $storage === '') {
            return null;
        }

        $decoded = json_decode($storage, true);

        /** @var array<string, mixed>|null $result */
        $result = is_array($decoded) ? $decoded : null;

        return $result;
    }

    public function retrieveTyped(
        string $key,
        ?string $driver = null,
        ?string $store = null,
    ): ?PersistedState {
        $state = $this->retrieve($key, $driver, $store);

        return $state === null ? null : PersistedState::fromArray($state);
    }
}
