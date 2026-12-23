<?php

namespace PowerComponents\Turbine\Tests\Feature;

use Generator;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use PowerComponents\Turbine\Components\SetUp\Exportable;
use PowerComponents\Turbine\Export\Drivers\XlsExporter;

it('writes headers and streamed rows to XLSX using default options', function () {
    $path = storage_path('test-xls-exporter-'.uniqid().'.xlsx');

    $rows = (function (): Generator {
        yield [1, 'Pastel de Nata', 10.0];
        yield [2, 'Pizza', 45.5];
    })();

    try {
        (new XlsExporter())->build($path, ['ID', 'Name', 'Price'], $rows, []);

        expect(file_exists($path))->toBeTrue();

        $parsed = [];
        $reader = new XlsxReader();
        $reader->open($path);
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $parsed[] = $row->toArray();
            }
        }
        $reader->close();

        expect($parsed)->toBe([
            ['ID', 'Name', 'Price'],
            [1, 'Pastel de Nata', 10],
            [2, 'Pizza', 45.5],
        ]);
    } finally {
        @unlink($path);
    }
})->skip(! class_exists(XlsxReader::class), 'Requires openspout/openspout');

it('handles striped styling, column widths, Exportable options, and skips empty rows', function () {
    $path = storage_path('test-xls-exporter-styled-'.uniqid().'.xlsx');

    $exportable = (new Exportable('dishes'))
        ->striped('EEEEEE')
        ->columnWidth([0 => 15, 1 => 30]);

    try {
        (new XlsExporter())->build(
            $path,
            ['ID', 'Name'],
            [
                [1, 'Row 1'],
                [], // skipped by XlsExporter
                [2, 'Row 2'],
            ],
            $exportable,
        );

        $parsed = [];
        $reader = new XlsxReader();
        $reader->open($path);
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $parsed[] = $row->toArray();
            }
        }
        $reader->close();

        expect($parsed)->toBe([
            ['ID', 'Name'],
            [1, 'Row 1'],
            [2, 'Row 2'],
        ]);
    } finally {
        @unlink($path);
    }
})->skip(! class_exists(XlsxReader::class), 'Requires openspout/openspout');
