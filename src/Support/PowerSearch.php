<?php

namespace PowerComponents\Turbine\Support;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\{Builder as EloquentBuilder, Model};
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use PowerComponents\Turbine\Components\Filters\FilterBase;
use PowerComponents\Turbine\Contracts\Context;
use PowerComponents\Turbine\DataSource\Builders\{Boolean, DatePicker, DateTimePicker, InputText, MultiSelect, Number, Select};
use Throwable;

/**
 * Filters typed straight into the search field: `status:active logins:>2000`.
 *
 * Only keys declared with FilterBase::searchKey() are read. Each token becomes a
 * condition applied through that filter's own builder (so its custom builder
 * closure, relation and bindings apply); everything else stays global search.
 *
 *  key:value        equals (input text: contains)
 *  key:a,b          any of
 *  key:>n key:>=n   comparison (number, date, datetime)
 *  key:a..b         inclusive range, either side may be empty
 *  -key:value       exclusion
 *  key:"two words"  quoted value, taken literally
 *
 * @phpstan-type Condition array{filter: FilterBase, type: string, negate: bool, atoms: list<array<array-key, mixed>|string>}
 */
final readonly class PowerSearch
{
    private const string TOKENS = '/-?[A-Za-z0-9_.]+:(?:>=|<=|>|<)?"[^"]*"|"[^"]*"|\S+/u';

    private const string KEY = '/^[A-Za-z0-9_.]+$/';

    private const string DATE_MIN = '0001-01-01 00:00:00';

    private const string DATE_MAX = '9999-12-31 23:59:59';

    // Each value adds a nested where to the query; tokens past this total stay free text.
    private const int MAX_ATOMS = 20;

    /** @param  list<Condition>  $conditions */
    public function __construct(
        public string $text,
        public array $conditions = [],
    ) {}

    public static function for(Context $component): self
    {
        return self::parse($component->state()->search, $component->declaredFilters());
    }

    public static function isValidKey(string $key): bool
    {
        return preg_match(self::KEY, $key) === 1;
    }

    /** @param  array<int, FilterBase>  $filters */
    public static function parse(string $search, array $filters): self
    {
        $keyed = self::keyed($filters);

        if ($keyed === [] || ! str_contains($search, ':')) {
            return new self($search);
        }

        preg_match_all(self::TOKENS, $search, $matches);

        $text = [];
        $conditions = [];
        $atoms = 0;

        foreach ($matches[0] as $token) {
            $condition = self::condition($token, $keyed);

            if ($condition === null || $atoms + count($condition['atoms']) > self::MAX_ATOMS) {
                $text[] = $token;
            } else {
                $conditions[] = $condition;
                $atoms += count($condition['atoms']);
            }
        }

        // Nothing consumed: keep the term exactly as typed.
        return $conditions === [] ? new self($search) : new self(implode(' ', $text), $conditions);
    }

    /**
     * Keys the help panel lists, with clickable examples.
     *
     * @param  array<int, FilterBase>  $filters
     * @return list<array{key: string, type: string, examples: list<string>}>
     */
    public static function keys(array $filters): array
    {
        $keys = [];

        foreach (self::keyed($filters) as $key => $filter) {
            $keys[] = [
                'key' => $key,
                'type' => self::type($filter),
                'examples' => self::examples($filter),
            ];
        }

        return $keys;
    }

    /** @return list<string> */
    public static function examples(FilterBase $filter): array
    {
        $examples = data_get($filter, 'searchExamples');

        if (is_array($examples) && $examples !== []) {
            return array_values(array_filter($examples, 'is_string'));
        }

        $key = (string) $filter->searchKey;

        return match (self::type($filter)) {
            'boolean' => ["$key:true", "$key:false"],
            'number' => ["$key:>100", "$key:10..50"],
            'date', 'datetime' => ["$key:>=".now()->startOfMonth()->toDateString(), "$key:".now()->subMonth()->toDateString().'..'.now()->toDateString()],
            'select', 'multi_select' => ["$key:".self::firstOption($filter), "-$key:".self::firstOption($filter)],
            default => ["$key:text", "$key:\"two words\"", "-$key:text"],
        };
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @return EloquentBuilder<Model>|QueryBuilder
     */
    public function apply(Context $component, EloquentBuilder|QueryBuilder $query): EloquentBuilder|QueryBuilder
    {
        foreach ($this->conditions as $condition) {
            $field = self::field($condition['filter']);
            $method = $condition['negate'] ? 'whereNot' : 'where';

            $query->{$method}(function (EloquentBuilder|QueryBuilder $group) use ($component, $condition, $field) {
                foreach ($condition['atoms'] as $atom) {
                    $group->orWhere(function (EloquentBuilder|QueryBuilder $query) use ($component, $condition, $field, $atom) {
                        self::builder($component, $condition)->builder($query, $field, self::withMorphs($component, $condition, $atom));
                    });
                }
            });
        }

        return $query;
    }

    /**
     * @param  Collection<int, mixed>  $collection
     * @return Collection<int, mixed>
     */
    public function applyCollection(Context $component, Collection $collection): Collection
    {
        foreach ($this->conditions as $condition) {
            $field = self::field($condition['filter']);
            $matched = new Collection();

            foreach ($condition['atoms'] as $atom) {
                $matched = $matched->union(self::builder($component, $condition)->collection($collection, $field, self::withMorphs($component, $condition, $atom)));
            }

            $collection = $condition['negate'] ? $collection->diffKeys($matched) : $collection->intersectByKeys($matched);
        }

        return $collection;
    }

    /**
     * @param  array<string, FilterBase>  $keyed
     * @return Condition|null
     */
    private static function condition(string $token, array $keyed): ?array
    {
        if (preg_match('/^(-?)([A-Za-z0-9_.]+):(>=|<=|>|<)?(.*)$/su', $token, $parts) !== 1) {
            return null;
        }

        [, $negate, $key, $operator, $raw] = $parts;

        $filter = $keyed[strtolower($key)] ?? null;

        if ($filter === null) {
            return null;
        }

        $quoted = strlen($raw) >= 2 && str_starts_with($raw, '"') && str_ends_with($raw, '"');
        $value = $quoted ? substr($raw, 1, -1) : trim($raw, '"');

        if ($value === '') {
            return null;
        }

        if (! $quoted && $operator === '' && str_contains($value, '..')) {
            [$start, $end] = explode('..', $value, 2);
            $atoms = self::range($filter, $start, $end);
        } elseif (! $quoted && $operator === '' && str_contains($value, ',')) {
            $items = array_filter(explode(',', $value), fn (string $item) => $item !== '');

            if (count($items) > self::MAX_ATOMS) {
                return null;
            }

            $atoms = [];

            foreach ($items as $item) {
                $atom = self::atom($filter, '=', $item);

                if ($atom === null) {
                    return null;
                }

                $atoms[] = $atom;
            }
        } else {
            $atom = self::atom($filter, $operator ?: '=', $value);
            $atoms = $atom === null ? [] : [$atom];
        }

        if ($atoms === []) {
            return null;
        }

        return [
            'filter' => $filter,
            'type' => self::type($filter),
            'negate' => $negate === '-',
            'atoms' => $atoms,
        ];
    }

    /**
     * The value one filter builder takes for a single comparison, or null when the type cannot express it.
     *
     * @return array<array-key, mixed>|string|null
     */
    private static function atom(FilterBase $filter, string $operator, string $value): array|string|null
    {
        $type = self::type($filter);

        if ($operator !== '=' && ! in_array($type, ['number', 'date', 'datetime'], true)) {
            return null;
        }

        return match ($type) {
            'input_text' => ['selected' => 'contains', 'value' => $value],
            'select' => $value,
            'multi_select' => [$value],
            'boolean' => self::boolean($value),
            'number' => self::number($operator, $value),
            'date', 'datetime' => self::date($type, $operator, $value),
            default => null,
        };
    }

    /** @return list<array<string, string>> */
    private static function range(FilterBase $filter, string $start, string $end): array
    {
        $type = self::type($filter);

        if ($start === '' && $end === '') {
            return [];
        }

        if ($type === 'number') {
            if (($start !== '' && ! is_numeric($start)) || ($end !== '' && ! is_numeric($end))) {
                return [];
            }

            return [array_filter(['start' => $start, 'end' => $end], fn (string $bound) => $bound !== '')];
        }

        if ($type === 'date' || $type === 'datetime') {
            $from = $start === '' ? self::DATE_MIN : self::moment($start, startOfDay: true);
            $to = $end === '' ? self::DATE_MAX : self::moment($end, startOfDay: false);

            return $from === null || $to === null ? [] : [['start' => $from, 'end' => $to]];
        }

        return [];
    }

    /** @return array{start?: string, end?: string, startExclusive?: true, endExclusive?: true}|null */
    private static function number(string $operator, string $value): ?array
    {
        if (! is_numeric($value)) {
            return null;
        }

        return match ($operator) {
            '>' => ['start' => $value, 'startExclusive' => true],
            '>=' => ['start' => $value],
            '<' => ['end' => $value, 'endExclusive' => true],
            '<=' => ['end' => $value],
            default => ['start' => $value, 'end' => $value],
        };
    }

    /** @return array{start: string, end: string}|null */
    private static function date(string $type, string $operator, string $value): ?array
    {
        $start = self::moment($value, startOfDay: true);
        $end = self::moment($value, startOfDay: false);

        if ($start === null || $end === null) {
            return null;
        }

        $second = fn (string $moment, int $shift) => Carbon::parse($moment)->addSeconds($shift)->format('Y-m-d H:i:s');

        return match ($operator) {
            '>' => ['start' => $second($end, 1), 'end' => self::DATE_MAX],
            '>=' => ['start' => $start, 'end' => self::DATE_MAX],
            '<' => ['start' => self::DATE_MIN, 'end' => $second($start, -1)],
            '<=' => ['start' => self::DATE_MIN, 'end' => $end],
            default => ['start' => $start, 'end' => $end],
        };
    }

    /** A date alone spans its whole day; a date with a time is that exact moment. */
    private static function moment(string $value, bool $startOfDay): ?string
    {
        try {
            $moment = Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }

        if (preg_match('/\d{1,2}:\d{2}/', $value) !== 1) {
            $moment = $startOfDay ? $moment->startOfDay() : $moment->endOfDay();
        }

        return $moment->format('Y-m-d H:i:s');
    }

    private static function boolean(string $value): ?string
    {
        return match (strtolower($value)) {
            'true', 'yes', '1', 'on' => 'true',
            'false', 'no', '0', 'off' => 'false',
            default => null,
        };
    }

    /**
     * @param  array<int, FilterBase>  $filters
     * @return array<string, FilterBase>
     */
    private static function keyed(array $filters): array
    {
        $keyed = [];

        foreach ($filters as $filter) {
            $key = data_get($filter, 'searchKey');

            if (is_string($key) && self::isValidKey($key)) {
                $keyed[strtolower($key)] = $filter;
            }
        }

        return $keyed;
    }

    private static function type(FilterBase $filter): string
    {
        return FilterBag::normalizeType(FilterValue::text(data_get($filter, 'key')));
    }

    private static function field(FilterBase $filter): string
    {
        return FilterBag::sqlField($filter, $filter->column);
    }

    private static function firstOption(FilterBase $filter): string
    {
        $options = data_get($filter, 'dataSource');
        $first = is_array($options) || $options instanceof Collection ? collect($options)->first() : null;
        $value = is_scalar($first) ? $first : data_get($first, FilterValue::text(data_get($filter, 'optionValue')));

        return is_scalar($value) && (string) $value !== '' ? (string) $value : 'value';
    }

    /**
     * @param  Condition  $condition
     * @param  array<array-key, mixed>|string  $atom
     * @return array<array-key, mixed>|string
     */
    private static function withMorphs(Context $component, array $condition, array|string $atom): array|string
    {
        return $condition['type'] === 'input_text' && is_array($atom)
            ? [...$atom, 'searchMorphs' => $component->searchMorphs()]
            : $atom;
    }

    /** @param  Condition  $condition */
    private static function builder(Context $component, array $condition): Boolean|DatePicker|DateTimePicker|InputText|MultiSelect|Number|Select
    {
        $filter = $condition['filter'];

        return match ($condition['type']) {
            'boolean' => new Boolean($component, $filter),
            'date' => new DatePicker($component, $filter),
            'datetime' => new DateTimePicker($component, $filter),
            'input_text' => new InputText($component, $filter),
            'multi_select' => new MultiSelect($component, $filter),
            'number' => new Number($component, $filter),
            default => new Select($component, $filter),
        };
    }
}
