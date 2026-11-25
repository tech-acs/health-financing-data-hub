<?php

use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\Processing\RawRecordReader;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\SimpleExcel\SimpleExcelWriter;
use Symfony\Component\HttpKernel\Exception\HttpException;

function parsingParityGrant(User $actor, array $configuration = []): SourceAuthorizationGrant
{
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation'],
    ]);
    $grant->authorizedUsers()->attach($actor);
    $grant->dataSource->ingestionPipelines()->firstOrFail()->steps()->firstOrFail()->update(['configuration' => $configuration]);

    return $grant;
}

function parsingParityInput(SourceAuthorizationGrant $grant): array
{
    return ['grant_id' => $grant->id, 'series_name' => 'Generic table', 'coverage' => '2024',
        'concept' => 'budget', 'period' => '2024', 'geography' => 'national'];
}

test('generic processing preserves legacy values mappings and original source locators', function (string $format) {
    Storage::fake('originals');
    Storage::fake('other');
    config(['filesystems.default' => 'originals']);
    $actor = User::factory()->create();
    $configuration = ['field_mapping' => ['label' => 'name']];
    if ($format === 'CSV') {
        $configuration['header_row'] = 2;
        $bytes = "Report\nid,name\n\n0007,\" Clinic\nA \"\n0008,Second\n";
        $expected = [
            ['record' => ['id' => '0007', 'name' => " Clinic\nA ", 'label' => " Clinic\nA "], 'locator' => 'csv:byte:16'],
            ['record' => ['id' => '0008', 'name' => 'Second', 'label' => 'Second'], 'locator' => 'csv:byte:34'],
        ];
    } elseif ($format === 'JSON') {
        $configuration['records_path'] = 'payload.items';
        $bytes = '{"payload":{"items":[{"id":"0007","name":" Clinic A ","value":0},{"id":"0008","name":null,"value":null}]}}';
        $expected = [
            ['record' => ['id' => '0007', 'name' => ' Clinic A ', 'value' => 0, 'label' => ' Clinic A '], 'locator' => 'json:payload.items:0'],
            ['record' => ['id' => '0008', 'name' => null, 'value' => null], 'locator' => 'json:payload.items:1'],
        ];
    } else {
        $configuration['sheet_name'] = 'Selected';
        $configuration['header_row'] = 2;
        $temporary = tempnam('/tmp/opencode', 'parsing-');
        $path = $temporary.'.xlsx';
        try {
            $writer = SimpleExcelWriter::create($path)->noHeaderRow();
            $writer->addRow(['Ignore this sheet']);
            $writer->addNewSheetAndMakeItCurrent('Selected');
            $writer->addRow(['Report']);
            $writer->addRow([' id ', ' name ']);
            $writer->addRow(['0007', ' Clinic A ']);
            $writer->addRow(['', '']);
            $writer->addRow(['0008', ' Second ']);
            $writer->close();
            $bytes = file_get_contents($path);
        } finally {
            @unlink($path);
            @unlink($temporary);
        }
        $expected = [
            ['record' => ['id' => '0007', 'name' => 'Clinic A', 'label' => 'Clinic A'], 'locator' => 'xlsx:Selected:row:3'],
            ['record' => ['id' => '0008', 'name' => 'Second', 'label' => 'Second'], 'locator' => 'xlsx:Selected:row:5'],
        ];
    }
    $grant = parsingParityGrant($actor, $configuration);
    $lake = app(WarehouseCollectionService::class);
    $version = $lake->collect($actor, parsingParityInput($grant), UploadedFile::fake()->createWithContent('table.'.strtolower($format), $bytes));
    $collectedState = $version->only(['status', 'preview', 'findings']);
    config(['filesystems.default' => 'other']);

    expect($lake->processingRecords($actor, $version))->toBe($expected)
        ->and($version->fresh()->only(['status', 'preview', 'findings']))->toBe($collectedState)
        ->and(Storage::disk('originals')->get($version->file_path))->toBe($bytes);
})->with(['CSV', 'JSON', 'XLSX']);

test('structurally invalid inputs remain preserved and cannot enter generic processing', function (string $filename, string $bytes) {
    Storage::fake(config('filesystems.default'));
    $actor = User::factory()->create();
    $grant = parsingParityGrant($actor);
    $lake = app(WarehouseCollectionService::class);
    $version = $lake->collect($actor, parsingParityInput($grant), UploadedFile::fake()->createWithContent($filename, $bytes));
    $collectedState = $version->only(['status', 'preview', 'findings']);

    expect(fn () => $lake->processingRecords($actor, $version))->toThrow(ValidationException::class)
        ->and($version->fresh()->only(['status', 'preview', 'findings']))->toBe($collectedState)
        ->and(Storage::get($version->file_path))->toBe($bytes);
})->with([
    'CSV width' => ['table.csv', "id,name\n1,A\n2\n"],
    'CSV duplicate header' => ['table.csv', "id,id\n1,A\n"],
    'JSON syntax' => ['table.json', '{"records":'],
    'JSON shape' => ['table.json', '{"records":[1,2]}'],
    'JSON column drift' => ['table.json', '[{"id":"1"},{"name":"A"}]'],
    'unreadable XLSX' => ['table.xlsx', 'not an archive'],
]);

test('generic processing rechecks operation rights and the original checksum', function () {
    Storage::fake(config('filesystems.default'));
    $actor = User::factory()->create();
    $grant = parsingParityGrant($actor);
    $lake = app(WarehouseCollectionService::class);
    $bytes = "id,name\n0007,Clinic\n";
    $version = $lake->collect($actor, parsingParityInput($grant), UploadedFile::fake()->createWithContent('table.csv', $bytes));

    expect(fn () => $lake->processingRecords(User::factory()->create(), $version))->toThrow(HttpException::class);
    $grant->update(['operations' => ['staging', 'access']]);
    expect(fn () => $lake->processingRecords($actor, $version))->toThrow(AuthorizationException::class);
    $grant->update(['operations' => ['staging', 'access', 'transformation']]);
    Storage::put($version->file_path, "id,name\n0007,Changed\n");
    expect(fn () => $lake->processingRecords($actor, $version))->toThrow(ValidationException::class, 'checksum');
    Storage::put($version->file_path, $bytes);
    expect($lake->processingRecords($actor, $version)[0]['record']['id'])->toBe('0007');
});

test('raw CSV reading retains blank records positional headers and whitespace for callers to interpret', function () {
    $records = iterator_to_array(app(RawRecordReader::class)->csv("id,id,\n\n0007,\" A\nB \",\n"));

    expect($records)->toBe([
        ['values' => ['id', 'id', ''], 'record' => 1, 'offset' => 0],
        ['values' => [null], 'record' => 2, 'offset' => 7],
        ['values' => ['0007', " A\nB ", ''], 'record' => 3, 'offset' => 8],
    ]);
});

test('legacy XLSX previews retain whitespace while raw reading retains blank rows and duplicate labels', function () {
    Storage::fake('local');
    $actor = User::factory()->administrator()->create();
    $grant = parsingParityGrant($actor);
    $pipeline = $grant->dataSource->ingestionPipelines()->firstOrFail();
    $temporary = tempnam('/tmp/opencode', 'raw-');
    $path = $temporary.'.xlsx';
    try {
        $writer = SimpleExcelWriter::create($path)->noHeaderRow();
        $writer->addRow([' id ', ' name ', ' name ']);
        $writer->addRow(['', '', '']);
        $writer->addRow(['0007', ' Original ', ' Last ']);
        $writer->close();
        $bytes = file_get_contents($path);
    } finally {
        @unlink($path);
        @unlink($temporary);
    }

    $raw = iterator_to_array(app(RawRecordReader::class)->xlsx($bytes));
    expect($raw[0]['values'])->toBe([' id ', ' name ', ' name '])
        ->and($raw[1]['empty'])->toBeTrue()
        ->and($raw[2]['row'])->toBe(3)
        ->and($raw[2]['values'])->toBe(['0007', ' Original ', ' Last ']);

    $version = app(WarehouseCollectionService::class)->collectWithPipeline($actor, $pipeline,
        ['series_name' => 'Historical preview', 'coverage' => '2024'],
        UploadedFile::fake()->createWithContent('table.xlsx', $bytes));
    expect($version->preview)->toBe([[' id ' => '0007', ' name ' => ' Last ']])
        ->and(Storage::disk('local')->get($version->file_path))->toBe($bytes);
});
