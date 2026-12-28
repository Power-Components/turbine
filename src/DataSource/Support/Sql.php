<?php

namespace PowerComponents\Turbine\DataSource\Support;

use Exception;
use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model};
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\{Builder as QueryBuilder, Expression};
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{DB, Schema};

/** @internal */
class Sql
{
    /**
     * @var array<int,string>|string[]
     */
    private static array $sortStringNumberTypes = ['string', 'varchar', 'char'];

    /**
     * The name that qualifies the columns of the main table: `dishes as d` is only known as `d`.
     * A subquery has no name to read here, so null means "leave the column unqualified", except in
     * a model, where the subquery usually takes the name of the table.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function tableName(EloquentBuilder|QueryBuilder $query): ?string
    {
        $from = $query instanceof QueryBuilder ? $query->from : $query->getQuery()->from;

        return match (true) {
            is_string($from) => Arr::last(preg_split('/\s+as\s+/i', $from) ?: []),
            $query instanceof EloquentBuilder => $query->getModel()->getTable(),
            default => null,
        };
    }

    /**
     * @throws Exception
     */
    /** @param  EloquentBuilder<Model>|QueryBuilder|null  $query */
    public static function like(EloquentBuilder|QueryBuilder|null $query = null): string
    {
        if ($query) {
            /** @phpstan-ignore-next-line  */
            $driverName = $query->getConnection()->getConfig('driver');
        }

        if (! isset($driverName) or ! is_string($driverName)) {
            $driverName = self::getDatabaseDriverName();
        }

        /*
        |--------------------------------------------------------------------------
        |  Search 'LIKE' (drivers)
        |--------------------------------------------------------------------------
        | Turbine needs to sort with "case-insensitive".
        | Here, we adapt the 'LIKE' syntax for each database driver.
        */

        $likeSyntax = [
            'pgsql' => 'ILIKE',
        ];

        return $likeSyntax[$driverName] ?? 'LIKE';
    }

    /**
     * The pattern of a LIKE whose wildcards were escaped with a backslash. SQLite only reads the backslash
     * when an ESCAPE clause names it, so there the pattern goes in the SQL, quoted by the driver.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function likeValue(EloquentBuilder|QueryBuilder $query, string $pattern): string|Expression // @phpstan-ignore missingType.generics
    {
        $connection = $query->getConnection();

        if (! str_contains($pattern, '\\') || ! $connection instanceof SQLiteConnection) {
            return $pattern;
        }

        // The driver refuses to quote a null byte or broken UTF-8.
        $pattern = mb_scrub(str_replace("\0", '', $pattern), 'UTF-8');

        return new Expression($connection->escape($pattern).' escape char(92)'); // @phpstan-ignore argument.type
    }

    private static function sanitizeIdentifier(string $identifier): string
    {
        return trim(strval(preg_replace('/[^A-Za-z0-9_.]/', '', $identifier)), '.');
    }

    /**
     * @throws Exception
     */
    public static function sortStringAsNumber(string $sortField): string
    {
        $driverName = self::getDatabaseDriverName();
        $driverVersion = self::getDatabaseVersion();

        return self::getSortSqlByDriver($sortField, $driverName, $driverVersion);
    }

    /**
     * @throws Exception
     */
    public static function getSortSqlByDriver(string $sortField, string $driverName = '', string $driverVersion = ''): string
    {
        if (empty($sortField) || empty($driverName) || empty($driverVersion)) {
            throw new Exception('sortField, driverName and driverVersion must be informed');
        }

        $sortField = self::sanitizeIdentifier($sortField);

        if ($sortField === '') {
            throw new Exception('sortField must be a valid SQL identifier');
        }

        /*
        |--------------------------------------------------------------------------
        |  Supported Databases (drivers)
        |--------------------------------------------------------------------------
        | Turbine needs to sort string as number. I.e: Rooms  1, 1a, 1b, 2, 3... 10.
        | Here, we adapt the SQL sorting syntax between databases and versions.
        |  0     => default,
        |  x.x.x => version which the syntax was implemented.
        */

        $default = "$sortField+0 {sortDirection}"; // default, fallback

        $supportedVersions = [
            'mysql' => [
                '0' => $default,
                '8.0.4' => "CAST(NULLIF(REGEXP_REPLACE($sortField, '[[:alpha:]]+', ''), '') AS SIGNED INTEGER) {sortDirection}",
            ],
            'sqlite' => [
                '0' => "CAST($sortField AS INTEGER) {sortDirection}",
            ],
            'pgsql' => [
                '0' => "CAST(NULLIF(REGEXP_REPLACE($sortField, '\D', '', 'g'), '') AS INTEGER) {sortDirection}",
            ],
            'sqlsrv' => [
                '0' => "CAST(SUBSTRING($sortField, PATINDEX('%[a-z]%', $sortField), LEN($sortField)-PATINDEX('%[a-z]%', $sortField)) AS INT) {sortDirection}",
            ],
        ];

        if (! isset($supportedVersions[$driverName])) {
            return $default;
        }

        $syntax = collect($supportedVersions[$driverName])
            ->filter(function ($syntax, $version) use ($driverVersion) {
                /** @var string $version */
                return version_compare($version, $driverVersion, '<=');
            })
            ->last();

        return is_null($syntax) === true ? $default : $syntax;
    }

    public static function isValidSortFieldType(?string $sortFieldType): bool
    {
        if (is_null($sortFieldType)) {
            return false;
        }

        return in_array($sortFieldType, self::$sortStringNumberTypes);
    }

    /**
     * Restrict a sort direction to a strict "asc"/"desc" allowlist.
     *
     * The direction keyword is interpolated verbatim into raw ORDER BY clauses
     * (it cannot be a bound parameter), so anything outside the allowlist must
     * be normalized to prevent SQL injection. Defaults to "asc".
     */
    public static function sanitizeSortDirection(?string $direction): string
    {
        $direction = strtolower(trim((string) $direction));

        return in_array($direction, ['asc', 'desc'], true) ? $direction : 'asc';
    }

    /**
     * @throws Exception
     */
    public static function getSortFieldType(string $sortField): ?string
    {
        $data = explode('.', $sortField);

        if (! isset($data[1])) {
            return null;
        }

        $tableName = $data[0];
        $column = $data[1];

        if (! Schema::hasColumn($data[0], $data[1])) {
            throw new Exception("There is no column with name '$column' on table '$tableName'.");
        }

        return Schema::getColumnType($tableName, $column);
    }

    /**
     * @throws Exception
     */
    public static function getDatabaseDriverName(): string
    {
        $driverName = DB::getDriverName();

        if (! is_string($driverName)) {
            throw new Exception('Could not get Database version');
        }

        return $driverName;
    }

    /**
     * @throws Exception
     */
    public static function getDatabaseVersion(): string
    {
        $version = DB::getPdo()->getAttribute(intval(constant('PDO::ATTR_SERVER_VERSION')));

        if (! is_string($version)) {
            throw new Exception('Could not get Database version');
        }

        return $version;
    }

    /** @param  EloquentBuilder<Model>|QueryBuilder|Relation<Model, Model, mixed>  $query */
    public static function baseQuery(EloquentBuilder|QueryBuilder|Relation $query): QueryBuilder
    {
        return match (true) {
            $query instanceof QueryBuilder => $query,
            $query instanceof Relation => $query->getBaseQuery(),
            default => $query->getQuery(),
        };
    }

    /**
     * The same rows, read as a table that keeps its name. Conditions then reach the groups of a GROUP BY,
     * or the rows of every part of a UNION, which can also be changed through the result.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder|Relation<Model, Model, mixed>  $query
     * @return EloquentBuilder<Model>|QueryBuilder|Relation<Model, Model, mixed>
     */
    public static function asTable(EloquentBuilder|QueryBuilder|Relation $query, string $key = 'id'): EloquentBuilder|QueryBuilder|Relation
    {
        $builder = $query instanceof Relation ? $query->getQuery() : $query;
        $alias = self::tableName($builder) ?? 'grid';
        $base = self::baseQuery($builder);

        $outer = $base->unions
            ? UnionQuery::make($builder, $alias, $key)
            : $base->newQuery()->fromSub(clone ($builder instanceof QueryBuilder ? $builder : $builder->toBase()), $alias);

        if ($builder instanceof QueryBuilder) {
            return $outer;
        }

        // The global scopes are already inside.
        $builder->setQuery($outer)->withoutGlobalScopes();

        return $query;
    }

    /**
     * The row with this key, among the ones of the query.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function findRow(EloquentBuilder|QueryBuilder $query, string $key, string $id): ?object
    {
        $query->where($key, $id);
        $base = self::baseQuery($query);

        return $base instanceof UnionQuery ? $base->row($query) : $query->first();
    }

    /**
     * Turns the conditions of the query into one group. With a loose orWhere() among them, a condition
     * added later would only apply to the last one.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder|Relation<Model, Model, mixed>  $query
     */
    public static function groupWheres(EloquentBuilder|QueryBuilder|Relation $query): void
    {
        $base = self::baseQuery($query);
        $group = $base->forNestedWhere();
        $group->mergeWheres($base->wheres, $base->getRawBindings()['where']);
        $base->wheres = [];
        $base->setBindings([])->addNestedWhereQuery($group);
    }
}
