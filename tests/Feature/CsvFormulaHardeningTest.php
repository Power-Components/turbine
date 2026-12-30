<?php

namespace PowerComponents\Turbine\Tests\Feature;

use PowerComponents\Turbine\Export\Drivers\CsvExporter;
use ReflectionClass;

uses()->group('security');

function parseCsvRfc(string $line): array
{
    $out = [];
    $cell = '';
    $quoted = false;
    $n = strlen($line);
    for ($i = 0; $i < $n; $i++) {
        $ch = $line[$i];
        if ($quoted) {
            if ($ch === '"') {
                if (($line[$i + 1] ?? '') === '"') {
                    $cell .= '"';
                    $i++;
                } else {
                    $quoted = false;
                }
            } else {
                $cell .= $ch;
            }
        } elseif ($ch === '"' && $cell === '') {
            $quoted = true;
        } elseif ($ch === ',') {
            $out[] = $cell;
            $cell = '';
        } else {
            $cell .= $ch;
        }
    }
    $out[] = $cell;

    return $out;
}

it('keeps a value with quotes and a comma in a single cell in the native CSV writer', function () {
    $path = storage_path('csv-hardening-'.uniqid().'.csv');
    $exporter = new CsvExporter();
    $build = (new ReflectionClass($exporter))->getMethod('buildNativeCsv');
    $build->setAccessible(true);

    $build->invoke($exporter, $path, ['name'], [['a\\"b,c']], ',', '"');

    $dataLine = explode("\n", trim(file_get_contents($path)))[1];
    @unlink($path);

    expect(parseCsvRfc($dataLine))->toHaveCount(1);
})->group('security');
