<?php

use App\Enums\GeographyImportStatus;
use App\Jobs\ImportGeographies;
use App\Models\DataSource;
use App\Models\Geography;
use App\Models\GeographyImport;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceOwner;
use App\Models\User;
use App\Services\GeographyImportService;
use App\Services\SourceAuthorizationGrantService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelWriter;

test('catalogues are seeded and scoped to the configured country', function () {
    expect(Geography::query()->where('code', 'national')->value('name'))->toBe('Ethiopia')
        ->and(Geography::query()->where('country_code', 'KEN')->count())->toBe(0);

    $administrator = User::factory()->administrator()->create();
    $this->actingAs($administrator)->get('/administration/geographies')->assertSuccessful()->assertSee('Geographies');
    $this->actingAs($administrator)->get('/administration/geographies')->assertSee('flex items-center justify-end gap-2', false);
    $this->actingAs(User::factory()->create())->get('/administration/geographies')->assertForbidden();
});

test('an administrator can create, archive, and reactivate a geography', function () {
    $administrator = User::factory()->administrator()->create();
    $national = Geography::query()->where('code', 'national')->firstOrFail();

    Livewire::actingAs($administrator)->test('pages::administration.geographies.index')
        ->set('name', 'Amhara')->set('level', 'region')->set('parentId', $national->id)
        ->assertSet('code', 'amhara')->call('saveGeography')->assertRedirect('/administration/geographies?saved=1');
    $region = Geography::query()->where('code', 'amhara')->firstOrFail();
    Livewire::actingAs($administrator)->test('pages::administration.geographies.index')->call('archiveGeography', $region->id)->assertRedirect('/administration/geographies?archived=1');
    Livewire::actingAs($administrator)->test('pages::administration.geographies.index')->call('reactivateGeography', $region->id)->assertRedirect('/administration/geographies?reactivated=1');

});

test('active geography children block archiving and archived parents block reactivation', function () {
    $administrator = User::factory()->administrator()->create();
    $national = Geography::query()->where('code', 'national')->firstOrFail();
    $region = Geography::factory()->create(['code' => 'test_region', 'level' => 'region', 'parent_id' => $national->id]);
    $woreda = Geography::factory()->create(['code' => 'test_woreda', 'level' => 'woreda', 'parent_id' => $region->id]);

    Livewire::actingAs($administrator)->test('pages::administration.geographies.index')->call('archiveGeography', $region->id)->assertHasErrors('archive');
    $region->update(['is_active' => false]);
    Livewire::actingAs($administrator)->test('pages::administration.geographies.index')->call('reactivateGeography', $woreda->id)->assertHasErrors('archive');
});

test('grant creation exposes only active catalogue selectors', function () {
    $administrator = User::factory()->administrator()->create();
    $this->actingAs($administrator)->get('/administration/authorization-grants/create')
        ->assertSuccessful()
        ->assertSee('Select active places from the geography catalogue.')
        ->assertDontSee('Type a geography and press Enter.');

});

test('grant service accepts active geography codes', function () {
    $administrator = User::factory()->administrator()->create();
    $owner = SourceOwner::factory()->create();
    $dataSource = DataSource::factory()->create(['source_owner_id' => $owner->id]);
    $grant = app(SourceAuthorizationGrantService::class)->create($administrator, [
        'data_source_id' => $dataSource->id, 'name' => 'Archived scope',
        'concepts' => ['total_health_expenditure'], 'periods' => ['FY 2024/25'],
        'geographies' => ['national'], 'operations' => ['access'],
        'authorized_user_ids' => [$administrator->id], 'data_usage_terms' => 'Retain for seven years.',
        'effective_from' => '2024-01-01',
    ]);

    expect($grant)->toBeInstanceOf(SourceAuthorizationGrant::class);
});

test('geography import column presets tolerate header formatting and require contiguous levels', function () {
    $service = app(GeographyImportService::class);
    $headers = ['Region Code', 'REGION NAME', 'zone-id', 'Zone'];

    expect($service->suggestedMapping($headers))->toMatchArray([
        'region' => ['code' => 'Region Code', 'name' => 'REGION NAME'],
        'zone' => ['code' => 'zone-id', 'name' => 'Zone'],
    ]);

    expect(fn () => $service->validateMapping($headers, [
        'region' => ['code' => 'Region Code', 'name' => 'REGION NAME'],
        'zone' => ['code' => '', 'name' => ''],
        'woreda' => ['code' => 'zone-id', 'name' => 'Zone'],
    ]))->toThrow(ValidationException::class);
});

test('geography import reads xlsx headers', function () {
    Storage::fake('local');
    $path = Storage::disk('local')->path('geographies.xlsx');
    SimpleExcelWriter::create($path)->addRow(['Region Code' => 'AA', 'Region Name' => 'Addis Ababa'])->close();

    expect(app(GeographyImportService::class)->headers($path, 'xlsx'))
        ->toBe(['Region Code', 'Region Name']);
});

test('an administrator can map and queue a geography spreadsheet', function () {
    Storage::fake('local');
    Queue::fake();
    $administrator = User::factory()->administrator()->create();
    $file = UploadedFile::fake()->createWithContent(
        'geographies.csv',
        "Region Code,Region Name,Zone Code,Zone Name\nAA,Addis Ababa,AA-1,Central\n",
    );

    Livewire::withQueryParams(['modal' => 'import'])
        ->actingAs($administrator)
        ->test('pages::administration.geographies.index')
        ->set('importFile', $file)
        ->call('prepareGeographyImport')
        ->assertSet('importStep', 'mapping')
        ->assertSet('importMapping.region.code', 'Region Code')
        ->assertSet('importMapping.zone.name', 'Zone Name')
        ->call('queueGeographyImport')
        ->assertRedirect('/administration/geographies?import_queued=1');

    $import = GeographyImport::query()->sole();
    expect($import->status)->toBe(GeographyImportStatus::Queued)
        ->and($import->column_mapping)->toHaveKeys(['region', 'zone']);
    Storage::disk('local')->assertExists($import->file_path);
    Queue::assertPushed(ImportGeographies::class, fn (ImportGeographies $job): bool => $job->importId === $import->id);
    expect((new ImportGeographies($import->id))->middleware()[0]->key)->toBe('geography-import-ETH');
});

test('geography import requires an active national geography', function () {
    Storage::fake('local');
    $administrator = User::factory()->administrator()->create();
    Geography::query()->where('level', 'national')->update(['is_active' => false]);
    $file = UploadedFile::fake()->createWithContent('geographies.csv', "Region Code,Region Name\nAA,Addis Ababa\n");

    Livewire::withQueryParams(['modal' => 'import'])
        ->actingAs($administrator)
        ->test('pages::administration.geographies.index')
        ->set('importFile', $file)
        ->call('prepareGeographyImport')
        ->assertHasErrors('importFile');

    expect(GeographyImport::query()->count())->toBe(0);
});

test('one geography import job keeps valid rows and reports invalid rows', function () {
    Storage::fake('local');
    $administrator = User::factory()->administrator()->create();
    $national = Geography::query()->where('code', 'national')->firstOrFail();
    $existing = Geography::factory()->create([
        'code' => 'aa',
        'name' => 'Old Addis',
        'level' => 'region',
        'parent_id' => $national->id,
        'is_active' => false,
    ]);
    $path = 'geography-imports/geographies.csv';
    Storage::disk('local')->put($path, implode("\n", [
        'Region Code,Region Name,Zone Code,Zone Name',
        'AA,Addis Ababa,AA-1,Central',
        'OR,Oromia,OR-1,East Shewa',
        'TG,Tigray,,',
        'SN,Somali,SN-1,',
    ]));
    $import = GeographyImport::factory()->create([
        'submitted_by_user_id' => $administrator->id,
        'file_path' => $path,
        'column_mapping' => [
            'region' => ['code' => 'Region Code', 'name' => 'Region Name'],
            'zone' => ['code' => 'Zone Code', 'name' => 'Zone Name'],
        ],
    ]);

    (new ImportGeographies($import->id))->handle(app(GeographyImportService::class));

    $import->refresh();
    expect($import->status)->toBe(GeographyImportStatus::CompletedWithErrors)
        ->and($import->rows_processed)->toBe(4)
        ->and($import->rows_imported)->toBe(3)
        ->and($import->rows_rejected)->toBe(1)
        ->and($import->geographies_inserted)->toBe(4)
        ->and($import->geographies_updated)->toBe(1)
        ->and($import->row_errors[0]['row'])->toBe(5)
        ->and($existing->refresh()->name)->toBe('Addis Ababa')
        ->and($existing->is_active)->toBeFalse()
        ->and(Geography::query()->where('code', 'aa_1')->value('parent_id'))->toBe($existing->id)
        ->and(Geography::query()->where('code', 'sn')->exists())->toBeFalse()
        ->and($national->refresh()->name)->toBe('Ethiopia');
});

test('geography import rejects hierarchy gaps and conflicting repeated codes without undoing valid rows', function () {
    Storage::fake('local');
    $administrator = User::factory()->administrator()->create();
    $path = 'geography-imports/conflicts.csv';
    Storage::disk('local')->put($path, implode("\n", [
        'Region Code,Region Name,Zone Code,Zone Name,Woreda Code,Woreda Name',
        'AA,Addis Ababa,AA-1,Central,AA-1-1,Arada',
        'AA,Different Addis,AA-1,Central,AA-1-2,Kirkos',
        'OR,Oromia,,,OR-1-1,Adama',
    ]));
    $import = GeographyImport::factory()->create([
        'submitted_by_user_id' => $administrator->id,
        'file_path' => $path,
        'column_mapping' => [
            'region' => ['code' => 'Region Code', 'name' => 'Region Name'],
            'zone' => ['code' => 'Zone Code', 'name' => 'Zone Name'],
            'woreda' => ['code' => 'Woreda Code', 'name' => 'Woreda Name'],
        ],
    ]);

    (new ImportGeographies($import->id))->handle(app(GeographyImportService::class));

    $import->refresh();
    expect($import->rows_imported)->toBe(1)
        ->and($import->rows_rejected)->toBe(2)
        ->and($import->row_errors)->toHaveCount(2)
        ->and(Geography::query()->where('code', 'aa_1_1')->exists())->toBeTrue()
        ->and(Geography::query()->where('code', 'aa_1_2')->exists())->toBeFalse()
        ->and(Geography::query()->where('code', 'or')->exists())->toBeFalse();
});

test('a corrected geography spreadsheet safely updates records on reimport', function () {
    Storage::fake('local');
    $administrator = User::factory()->administrator()->create();
    $mapping = ['region' => ['code' => 'Region Code', 'name' => 'Region Name']];

    foreach (['first.csv' => 'AA,Addis', 'corrected.csv' => 'AA,Addis Ababa'] as $filename => $row) {
        $path = 'geography-imports/'.$filename;
        Storage::disk('local')->put($path, "Region Code,Region Name\n{$row}\n");
        $import = GeographyImport::factory()->create([
            'submitted_by_user_id' => $administrator->id,
            'file_path' => $path,
            'original_filename' => $filename,
            'column_mapping' => $mapping,
        ]);
        (new ImportGeographies($import->id))->handle(app(GeographyImportService::class));
    }

    expect(Geography::query()->where('code', 'aa')->count())->toBe(1)
        ->and(Geography::query()->where('code', 'aa')->value('name'))->toBe('Addis Ababa')
        ->and($import->refresh()->geographies_updated)->toBe(1)
        ->and($import->status)->toBe(GeographyImportStatus::Completed);
});

test('geography import processing is pinned to the recorded country', function () {
    Storage::fake('local');
    $kenyanAdministrator = User::factory()->administrator()->create(['country_code' => 'KEN']);
    $national = Geography::query()->withoutInstanceScope()->create([
        'country_code' => 'KEN',
        'code' => 'national',
        'name' => 'Kenya',
        'level' => 'national',
        'is_active' => true,
    ]);
    $path = 'geography-imports/kenya.csv';
    Storage::disk('local')->put($path, "Region Code,Region Name\nNRB,Nairobi\n");
    $import = GeographyImport::query()->withoutInstanceScope()->create([
        'country_code' => 'KEN',
        'submitted_by_user_id' => $kenyanAdministrator->id,
        'storage_disk' => 'local',
        'file_path' => $path,
        'original_filename' => 'kenya.csv',
        'column_mapping' => ['region' => ['code' => 'Region Code', 'name' => 'Region Name']],
    ]);

    (new ImportGeographies($import->id))->handle(app(GeographyImportService::class));

    $nairobi = Geography::query()->withoutInstanceScope()->where('country_code', 'KEN')->where('code', 'nrb')->firstOrFail();
    expect($nairobi->parent_id)->toBe($national->id)
        ->and(Geography::query()->where('code', 'nrb')->exists())->toBeFalse()
        ->and($import->refresh()->status)->toBe(GeographyImportStatus::Completed);
});
