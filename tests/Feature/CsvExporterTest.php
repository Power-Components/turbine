<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Generator;
use OpenSpout\Reader\CSV\{Options as CsvReaderOptions, Reader as CsvReader};
use PowerComponents\Turbine\Components\SetUp\Exportable;
use PowerComponents\Turbine\Export\Drivers\CsvExporter;
use ReflectionClass;

it('writes headers and streamed rows to CSV using default options', function () {
    $path = storage_path('test-csv-exporter-'.uniqid().'.csv');

    $rows = (function (): Generator {
        yield [1, 'Pastel de Nata', '10.00'];
        yield [2, 'Sushi, Roll', '30.00'];
    })();

    try {
        (new CsvExporter())->build($path, ['ID', 'Name', 'Price'], $rows, []);

        expect(file_exists($path))->toBeTrue();

        $parsed = [];
        $reader = new CsvReader();
        $reader->open($path);
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $parsed[] = $row->toArray();
            }
        }
        $reader->close();

        expect($parsed)->toBe([
            ['ID', 'Name', 'Price'],
            ['1', 'Pastel de Nata', '10.00'],
            ['2', 'Sushi, Roll', '30.00'],
        ]);
    } finally {
        @unlink($path);
    }
})->skip(! class_exists(CsvReader::class), 'Requires openspout/openspout');

it('respects custom csvSeparator, csvDelimiter, Exportable options, and empty row streams', function () {
    $path = storage_path('test-csv-exporter-custom-'.uniqid().'.csv');

    $exportable = (new Exportable('dishes'))
        ->csvSeparator(';')
        ->csvDelimiter("'");

    try {
        (new CsvExporter())->build(
            $path,
            ['ID', 'Note'],
            [['1', 'A;B'], ['2', "Line1\nLine2"]],
            $exportable,
        );

        $refClass = new ReflectionClass(CsvReaderOptions::class);
        $constructor = $refClass->getConstructor();

        if ($constructor !== null && $constructor->getNumberOfParameters() > 0) {
            /** @var CsvReaderOptions $readerOptions */
            $readerOptions = $refClass->newInstance(false, ';', "'");
        } else {
            $readerOptions = new CsvReaderOptions();
            $readerOptions->FIELD_DELIMITER = ';';
            $readerOptions->FIELD_ENCLOSURE = "'";
        }

        $reader = new CsvReader($readerOptions);
        $reader->open($path);
        $parsed = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $parsed[] = $row->toArray();
            }
        }
        $reader->close();

        expect($parsed)->toBe([
            ['ID', 'Note'],
            ['1', 'A;B'],
            ['2', "Line1\nLine2"],
        ]);

        // Empty dataset still writes the header row cleanly.
        (new CsvExporter())->build($path, ['ID', 'Note'], [], []);
        $raw = (string) file_get_contents($path);
        expect(ltrim(trim($raw), "\xEF\xBB\xBF"))->toBe('ID,Note');
    } finally {
        @unlink($path);
    }
})->skip(! class_exists(CsvReader::class), 'Requires openspout/openspout');
