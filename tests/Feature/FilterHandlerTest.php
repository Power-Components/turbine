<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use PowerComponents\Turbine\Components\Filters\FilterBase;
use PowerComponents\Turbine\Components\Filters\{FilterBoolean, FilterDatePicker, FilterDateTimePicker, FilterInputText, FilterMultiSelect, FilterNumber, FilterSelect};
use PowerComponents\Turbine\DataSource\Processors\Database\Handlers\FilterHandler;
use PowerComponents\Turbine\Fields;
use PowerComponents\Turbine\Support\State\{ArrayGridContext, State};
use PowerComponents\Turbine\Tests\Fixtures\Models\Dish;

function filterHandlerContext(array $filtersState, array $filterDefinitions, ?callable $datasource = null, string $tableName = 'dishes'): ArrayGridContext
{
    return new ArrayGridContext(
        state: State::fromArray([
            'primaryKey' => 'id',
            'tableName' => $tableName,
            'filters' => $filtersState,
        ]),
        datasourceResolver: $datasource ?? fn () => Dish::query(),
        fields: new Fields(),
        filters: $filterDefinitions,
    );
}

it('applies select, multi_select, boolean, number, and input_text filters directly', function () {
    $select = (new FilterHandler(filterHandlerContext(
        ['name' => ['type' => 'select', 'value' => 'Sushi']],
        [new FilterSelect('name')],
    )))->apply(Dish::query())->pluck('name')->all();

    $multi = (new FilterHandler(filterHandlerContext(
        ['name' => ['type' => 'multi_select', 'value' => ['Sushi', 'Pizza']]],
        [new FilterMultiSelect('name')],
    )))->apply(Dish::query())->pluck('name')->all();

    $bool = (new FilterHandler(filterHandlerContext(
        ['in_stock' => ['type' => 'boolean', 'value' => 'false']],
        [new FilterBoolean('in_stock')],
    )))->apply(Dish::query())->pluck('name')->all();

    $number = (new FilterHandler(filterHandlerContext(
        ['price' => ['type' => 'number', 'value' => ['start' => 10, 'end' => 20]]],
        [new FilterNumber('price')],
    )))->apply(Dish::query())->pluck('name')->all();

    $inputText = (new FilterHandler(filterHandlerContext(
        ['name' => ['type' => 'input_text', 'value' => 'Pastel', 'op' => 'starts_with']],
        [new FilterInputText('name')],
    )))->apply(Dish::query())->pluck('name')->all();

    expect($select)->toBe(['Sushi'])
        ->and($multi)->toBe(['Sushi', 'Pizza'])
        ->and($bool)->toBe(['Pastel de Belém', 'Coxinha'])
        ->and($number)->toBe(['Pastel de Nata', 'Pastel de Belém'])
        ->and($inputText)->toBe(['Pastel de Nata', 'Pastel de Belém']);
});

it('applies date and datetime filters directly', function () {
    Schema::dropIfExists('handler_events');
    Schema::create('handler_events', function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->dateTime('event_date');
        $table->dateTime('event_at');
    });

    DB::table('handler_events')->insert([
        ['id' => 1, 'title' => 'First', 'event_date' => '2026-01-05 10:00:00', 'event_at' => '2026-01-10 09:00:00'],
        ['id' => 2, 'title' => 'Second', 'event_date' => '2026-01-15 10:00:00', 'event_at' => '2026-01-10 17:00:00'],
        ['id' => 3, 'title' => 'Third', 'event_date' => '2026-02-01 10:00:00', 'event_at' => '2026-01-11 09:00:00'],
    ]);

    $dateTitles = (new FilterHandler(filterHandlerContext(
        ['event_date' => ['type' => 'date', 'value' => ['start' => '2026-01-01 00:00:00', 'end' => '2026-01-20 23:59:59']]],
        [new FilterDatePicker('event_date')],
        fn () => DB::table('handler_events'),
        'handler_events',
    )))->apply(DB::table('handler_events'))->pluck('title')->all();

    $dateTimeTitles = (new FilterHandler(filterHandlerContext(
        ['event_at' => ['type' => 'datetime', 'value' => ['start' => '2026-01-10 08:00:00', 'end' => '2026-01-10 18:00:00']]],
        [new FilterDateTimePicker('event_at')],
        fn () => DB::table('handler_events'),
        'handler_events',
    )))->apply(DB::table('handler_events'))->pluck('title')->all();

    expect($dateTitles)->toBe(['First', 'Second'])
        ->and($dateTimeTitles)->toBe(['First', 'Second']);
});

it('skips empty definitions, malformed records, inactive records, unknown types, and enforces allowed input operators', function () {
    $noDefinitions = (new FilterHandler(filterHandlerContext(
        ['name' => ['type' => 'select', 'value' => 'Sushi']],
        [],
    )))->apply(Dish::query())->count();

    $malformedAndInactive = (new FilterHandler(filterHandlerContext(
        [
            'name' => 'not-a-record',
            'price' => ['type' => 'number', 'value' => ['start' => null, 'end' => null]],
            'undeclared' => ['type' => 'select', 'value' => 'Sushi'],
        ],
        [new FilterSelect('name'), new FilterNumber('price')],
    )))->apply(Dish::query())->count();

    $unknownFilter = new class('name') extends FilterBase
    {
        public string $key = 'custom_unknown';
    };

    $unknownTypeCount = (new FilterHandler(filterHandlerContext(
        ['name' => ['type' => 'custom_unknown', 'value' => 'Sushi']],
        [$unknownFilter],
    )))->apply(Dish::query())->count();

    $fallbackOpNames = (new FilterHandler(filterHandlerContext(
        ['name' => ['type' => 'input_text', 'value' => 'Pastel', 'op' => 'is']],
        [(new FilterInputText('name'))->operators(['contains'])],
    )))->apply(Dish::query())->pluck('name')->all();

    expect($noDefinitions)->toBe(5)
        ->and($malformedAndInactive)->toBe(5)
        ->and($unknownTypeCount)->toBe(5)
        ->and($fallbackOpNames)->toBe(['Pastel de Nata', 'Pastel de Belém']);
});
