<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use PowerComponents\Turbine\Components\Filters\{FilterBoolean, FilterDatePicker, FilterInputText, FilterMultiSelect, FilterNumber, FilterSelect};
use PowerComponents\Turbine\DataSource\ProcessDataSource;
use PowerComponents\Turbine\Support\PowerSearch;
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

/**
 * Fixture (dishes): Sushi 30 in-stock, Pastel de Nata 10 in-stock,
 * Pastel de Belém 20 out, Pizza 45 in-stock, Coxinha 8 out.
 */
function powerSearchFilters(): array
{
    return [
        (new FilterInputText('name'))->searchKey('name'),
        (new FilterNumber('price'))->searchKey('price'),
        (new FilterBoolean('in_stock'))->searchKey('stock'),
    ];
}

/** @return list<string> */
function powerSearchNames(string $search, ?array $filters = null, ?callable $datasource = null): array
{
    $context = turbineContext(['search' => $search], $datasource, $filters ?? powerSearchFilters());

    return collect(ProcessDataSource::make($context)->get()['results']->items())
        ->map(fn ($row) => data_get($row, 'name'))
        ->sort()
        ->values()
        ->all();
}

it('splits declared keys from the free text', function () {
    $parsed = PowerSearch::parse('pastel price:>=10 color:red', powerSearchFilters());

    expect($parsed->text)->toBe('pastel color:red')
        ->and($parsed->conditions)->toHaveCount(1)
        ->and($parsed->conditions[0]['type'])->toBe('number')
        ->and($parsed->conditions[0]['atoms'])->toBe([['start' => '10']]);
});

it('keeps the term untouched when no filter declares a search key', function () {
    expect(PowerSearch::parse('  status:active  ', [new FilterSelect('status')])->text)->toBe('  status:active  ')
        ->and(PowerSearch::parse('price:>10', [new FilterNumber('price')])->conditions)->toBe([]);
});

it('matches keys case-insensitively', function () {
    expect(powerSearchNames('PRICE:45'))->toBe(['Pizza']);
});

it('applies comparisons', function (string $search, array $names) {
    expect(powerSearchNames($search))->toBe($names);
})->with([
    'greater than' => ['price:>20', ['Pizza', 'Sushi']],
    'greater or equal' => ['price:>=20', ['Pastel de Belém', 'Pizza', 'Sushi']],
    'less than' => ['price:<10', ['Coxinha']],
    'less or equal' => ['price:<=10', ['Coxinha', 'Pastel de Nata']],
    'equal' => ['price:30', ['Sushi']],
]);

it('applies ranges, open on either side', function (string $search, array $names) {
    expect(powerSearchNames($search))->toBe($names);
})->with([
    'closed' => ['price:10..20', ['Pastel de Belém', 'Pastel de Nata']],
    'open end' => ['price:30..', ['Pizza', 'Sushi']],
    'open start' => ['price:..8', ['Coxinha']],
]);

it('applies exclusions', function () {
    expect(powerSearchNames('-name:pastel'))->toBe(['Coxinha', 'Pizza', 'Sushi'])
        ->and(powerSearchNames('-price:10..30'))->toBe(['Coxinha', 'Pizza'])
        ->and(powerSearchNames('-stock:yes'))->toBe(['Coxinha', 'Pastel de Belém']);
});

it('reads quoted values literally', function () {
    expect(powerSearchNames('name:"de Nata"'))->toBe(['Pastel de Nata'])
        ->and(PowerSearch::parse('name:"a,b..c"', powerSearchFilters())->conditions[0]['atoms'])
        ->toBe([['selected' => 'contains', 'value' => 'a,b..c']]);
});

it('treats a comma list as any of', function () {
    expect(powerSearchNames('price:8,45'))->toBe(['Coxinha', 'Pizza'])
        ->and(powerSearchNames('-price:8,45'))->toBe(['Pastel de Belém', 'Pastel de Nata', 'Sushi']);
});

it('combines tokens with the free text and with each other', function () {
    expect(powerSearchNames('pastel stock:true'))->toBe(['Pastel de Nata'])
        ->and(powerSearchNames('stock:true price:>=30'))->toBe(['Pizza', 'Sushi']);
});

it('leaves unknown keys and values a type cannot express in the free text', function () {
    expect(PowerSearch::parse('color:red name:>3 stock:maybe price:abc price:', powerSearchFilters()))
        ->text->toBe('color:red name:>3 stock:maybe price:abc price:')
        ->conditions->toBe([])
        ->and(powerSearchNames('color:red'))->toBe([]);
});

it('caps the values it applies across all tokens', function () {
    $list = fn (int $count) => 'price:'.implode(',', range(1, $count));

    expect(PowerSearch::parse($list(21), powerSearchFilters())->conditions)->toBe([])
        ->and(PowerSearch::parse($list(20), powerSearchFilters())->conditions[0]['atoms'])->toHaveCount(20);

    $split = PowerSearch::parse($list(15).' '.$list(5).' price:>1', powerSearchFilters());

    expect($split->conditions)->toHaveCount(2)
        ->and($split->text)->toBe('price:>1');
});

it('binds hostile values instead of running them', function () {
    expect(powerSearchNames('name:"\' OR 1=1 --"'))->toBe([])
        ->and(powerSearchNames('-name:"x\'); DROP TABLE dishes; --"'))->toHaveCount(5)
        ->and(Dish::query()->count())->toBe(5);
});

it('rejects a search key the parser cannot read', function () {
    (new FilterSelect('status'))->searchKey('st atus');
})->throws(InvalidArgumentException::class);

it('applies select, multi select and the filter builder closure', function () {
    $filters = [
        (new FilterSelect('name'))->searchKey('dish'),
        (new FilterMultiSelect('name', 'name'))->searchKey('dishes'),
        (new FilterNumber('price'))->searchKey('cheap')->builder(fn ($query, $values) => $query->where('price', '<', 15)),
    ];

    expect(powerSearchNames('dish:Pizza', $filters))->toBe(['Pizza'])
        ->and(powerSearchNames('dishes:Sushi,Pizza', $filters))->toBe(['Pizza', 'Sushi'])
        ->and(powerSearchNames('cheap:1', $filters))->toBe(['Coxinha', 'Pastel de Nata']);
});

it('compares dates by whole day', function () {
    Schema::create('orders', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->dateTime('placed_at');
    });

    DB::table('orders')->insert([
        ['name' => 'A', 'placed_at' => '2026-01-10 08:00:00'],
        ['name' => 'B', 'placed_at' => '2026-01-10 23:30:00'],
        ['name' => 'C', 'placed_at' => '2026-01-11 00:00:00'],
        ['name' => 'D', 'placed_at' => '2026-02-01 12:00:00'],
    ]);

    $filters = [(new FilterDatePicker('placed_at'))->searchKey('placed')];
    $orders = fn () => DB::table('orders');

    expect(powerSearchNames('placed:2026-01-10', $filters, $orders))->toBe(['A', 'B'])
        ->and(powerSearchNames('placed:>2026-01-10', $filters, $orders))->toBe(['C', 'D'])
        ->and(powerSearchNames('placed:<2026-01-11', $filters, $orders))->toBe(['A', 'B'])
        ->and(powerSearchNames('placed:2026-01-11..2026-01-31', $filters, $orders))->toBe(['C'])
        ->and(powerSearchNames('-placed:..2026-01-31', $filters, $orders))->toBe(['D'])
        ->and(powerSearchNames('placed:not-a-date', $filters, $orders))->toBe([]);
});

it('applies power search to collection datasources', function () {
    $rows = fn () => collect([
        ['id' => 1, 'name' => 'Sushi', 'price' => 30, 'in_stock' => true],
        ['id' => 2, 'name' => 'Pastel de Nata', 'price' => 10, 'in_stock' => true],
        ['id' => 3, 'name' => 'Coxinha', 'price' => 8, 'in_stock' => false],
    ]);

    expect(powerSearchNames('price:>8', datasource: $rows))->toBe(['Pastel de Nata', 'Sushi'])
        ->and(powerSearchNames('-name:sushi stock:true', datasource: $rows))->toBe(['Pastel de Nata'])
        ->and(powerSearchNames('nata price:8,10', datasource: $rows))->toBe(['Pastel de Nata']);
});

it('lists keys with examples for the help panel', function () {
    $filters = [
        ...powerSearchFilters(),
        (new FilterSelect('status'))->dataSource([['id' => 'active']])->optionValue('id')->searchKey('status'),
        (new FilterNumber('logins'))->searchKey('logins', ['logins:>2000']),
    ];

    expect(collect(PowerSearch::keys($filters))->keyBy('key')->map->examples->all())->toBe([
        'name' => ['name:text', 'name:"two words"', '-name:text'],
        'price' => ['price:>100', 'price:10..50'],
        'stock' => ['stock:true', 'stock:false'],
        'status' => ['status:active', '-status:active'],
        'logins' => ['logins:>2000'],
    ]);
});
