<?php

use App\Services\Processing\TabularStandardizer;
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
