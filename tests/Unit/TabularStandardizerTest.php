<?php

use App\Services\Processing\TabularStandardizer;
use App\Services\Processing\TabularValueConverter;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

test('standardizes selected columns in the declared order and retains source coordinates', function () {
    $rows = app(TabularStandardizer::class)->standardize([
        ['values' => ['0007', 'Clinic', '12.50'], 'locator' => 'csv:2'],
    ], [
        ['position' => 2, 'name' => 'name', 'meaning' => 'Facility name', 'type' => 'text'],
        ['position' => 1, 'name' => 'id', 'meaning' => 'Facility identifier', 'type' => 'text'],
        ['position' => 3, 'name' => 'amount', 'meaning' => 'Amount', 'type' => 'decimal', 'scale' => 2],
    ]);

    expect($rows)->toBe([[
        'data' => ['name' => 'Clinic', 'id' => '0007', 'amount' => '12.50'],
        'source_states' => ['name' => 'present', 'id' => 'present', 'amount' => 'present'],
        'lineage' => ['source' => 'csv:2'],
    ]]);
});

test('rejects the whole table when a selected value is invalid', function () {
    app(TabularStandardizer::class)->standardize([
        ['values' => ['10'], 'locator' => 'csv:2'],
        ['values' => ['not a number'], 'locator' => 'csv:3'],
    ], [
        ['position' => 1, 'name' => 'amount', 'meaning' => 'Amount', 'type' => 'integer'],
    ]);
})->throws(ValidationException::class, 'csv:3');

test('rejects duplicate output names and empty tables', function () {
    $column = ['position' => 1, 'name' => 'id', 'meaning' => 'Identifier', 'type' => 'text'];

    expect(fn () => app(TabularStandardizer::class)->standardize([], [$column, $column]))->toThrow(ValidationException::class)
        ->and(fn () => app(TabularStandardizer::class)->standardize([], [$column]))->toThrow(ValidationException::class, 'no data rows');
});

test('preview uses the same conversion as execution and reports invalid values without hiding other rows', function () {
    $records = [
        ['values' => [' 0007 ', '12.50', 'unused'], 'locator' => 'csv:2'],
        ['values' => [' 0008 ', 'unknown', 'unused'], 'locator' => 'csv:3'],
    ];
    $columns = [
        ['position' => 1, 'name' => 'Identifier', 'meaning' => 'ID', 'type' => 'text', 'trim' => true],
        ['position' => 2, 'name' => 'Amount', 'meaning' => 'Amount', 'type' => 'decimal', 'scale' => 2],
    ];
    $preview = app(TabularStandardizer::class)->preview($records, $columns);

    expect($preview['rows'][0]['data'])->toBe(['Identifier' => '0007', 'Amount' => '12.50'])
        ->and($preview['rows'][1]['source_states']['Amount'])->toBe('invalid')
        ->and($preview['errors'])->toHaveCount(1)
        ->and($preview['errors'][0])->toContain('csv:3', 'Amount')
        ->and(app(TabularStandardizer::class)->standardize([$records[0]], $columns))->toBe([$preview['rows'][0]]);
});

test('xlsx numeric cells have identical preview and execution values', function () {
    $records = [['values' => ['A', 42], 'locator' => 'xlsx:Sheet1:row:2']];
    $columns = [
        ['position' => 1, 'name' => 'Code', 'meaning' => 'Code', 'type' => 'text'],
        ['position' => 2, 'name' => 'Amount', 'meaning' => 'Amount', 'type' => 'decimal', 'scale' => 2],
    ];

    expect(app(TabularStandardizer::class)->preview($records, $columns, 'XLSX')['rows'])
        ->toBe(app(TabularStandardizer::class)->standardize($records, $columns, 'XLSX'))
        ->and(app(TabularStandardizer::class)->standardize($records, $columns, 'XLSX')[0]['data']['Amount'])->toBe('42.00');
});

test('spreadsheet numeric cells declared as text keep their numbers in both preview and execution', function (string $format) {
    $records = [
        ['values' => [42.5, 0], 'locator' => strtolower($format).':Sheet1:row:3'],
    ];
    $columns = [
        ['position' => 1, 'name' => '2010', 'meaning' => '2010', 'type' => 'text', 'required' => true],
        ['position' => 2, 'name' => '2011', 'meaning' => '2011', 'type' => 'text', 'required' => true],
    ];
    $standardizer = app(TabularStandardizer::class);

    expect($standardizer->preview($records, $columns, $format)['errors'])->toBe([])
        ->and($standardizer->standardize($records, $columns, $format)[0]['data'])
        ->toBe(['2010' => '42.5', '2011' => '0']);
})->with(['XLS', 'XLSX']);

test('standardization rounds selected decimals half up without weakening strict tabular preparation', function () {
    $records = [
        ['values' => ['42.125'], 'locator' => 'csv:2'],
        ['values' => ['-1.235'], 'locator' => 'csv:3'],
        ['values' => ['0.000'], 'locator' => 'csv:4'],
    ];
    $columns = [['position' => 1, 'name' => '2010', 'meaning' => '2010', 'type' => 'decimal', 'scale' => 2]];
    $preview = app(TabularStandardizer::class)->preview($records, $columns, 'CSV');

    expect(array_column(array_column($preview['rows'], 'data'), '2010'))->toBe(['42.13', '-1.24', '0.00'])
        ->and($preview['warnings'])->toHaveCount(2)
        ->and($preview['errors'])->toBe([])
        ->and(app(TabularStandardizer::class)->standardize($records, $columns, 'CSV'))->toBe($preview['rows'])
        ->and(app(TabularValueConverter::class)->convert('42.125', true, [
            'type' => 'decimal', 'group_separator' => '', 'decimal_separator' => '.', 'scale' => 2, 'precision' => 1000,
        ])['state'])->toBe('invalid');
});

test('decimal rounding does not bypass declared precision or convert invalid text', function () {
    $columns = [['position' => 1, 'name' => 'Amount', 'meaning' => 'Amount',
        'type' => 'decimal', 'scale' => 2, 'precision' => 4]];
    $preview = app(TabularStandardizer::class)->preview([
        ['values' => ['99.999'], 'locator' => 'csv:2'],
        ['values' => ['not a number'], 'locator' => 'csv:3'],
    ], $columns);

    expect($preview['errors'])->toHaveCount(2)
        ->and($preview['rows'][0]['source_states']['Amount'])->toBe('invalid')
        ->and($preview['rows'][1]['source_states']['Amount'])->toBe('invalid')
        ->and($preview['warnings'])->toBe([]);
});
