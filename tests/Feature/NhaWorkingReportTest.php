<?php

use App\Models\ExchangeDataset;
use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\NationalReportRenderer;
use Database\Seeders\IchaCodeListSeeder;
use Illuminate\Support\Facades\Storage;

function nhaReportDataset(array $rows, array $metadata = []): ExchangeDataset
{
    return ExchangeDataset::create([
        'country_code' => config('health_financing.instance.country_code'),
        'version_number' => 1, 'output_name' => 'table',
        'records' => array_map(fn (array $row): array => ['data' => $row], $rows),
        'metadata' => [
            'name' => 'Synthetic classified NHA input',
            'fields' => array_map(fn (string $field): array => ['name' => $field, 'type' => $field === 'value' ? 'decimal' : 'string', 'meaning' => $field],
                ['period', 'geography', 'expenditure_type', 'value', 'currency', 'HC', 'HC_version', 'HF', 'HF_version']),
            'quality' => ['status' => 'PASSED'], 'access_conditions' => [],
            ...$metadata,
        ],
    ]);
}

function nhaSampleRows(): array
{
    $file = fopen(base_path('sample_data/synthetic-nha-report-ready.csv'), 'r');
    $headers = fgetcsv($file);
    $rows = [];
    while (($values = fgetcsv($file)) !== false) {
        $rows[] = array_combine($headers, $values);
    }
    fclose($file);

    return $rows;
}

beforeEach(function () {
    $this->seed(IchaCodeListSeeder::class);
    $this->actor = User::factory()->administrator()->create();
});

test('the importable synthetic dataset generates two labeled SHA tables without counting capital as current', function () {
    $dataset = nhaReportDataset(nhaSampleRows());

    $this->actingAs($this->actor)->get(route('applications.nha.report', ['dataset' => $dataset->id]))
        ->assertSuccessful()
        ->assertSee('Inpatient curative care')
        ->assertSee('Household out-of-pocket payment')
        ->assertSee('150.00')
        ->assertSee('200.00')
        ->assertSee('15.00')
        ->assertSee('not included in current expenditure')
        ->assertSee('warehouse ID '.$dataset->id)
        ->assertSeeInOrder(['Show report', 'Only accessible datasets with the required SHA fields are listed.']);

    expect($dataset->fresh()->records)->toHaveCount(5);
});

test('an HC-only input shows one table and preserves zero as a valid amount', function () {
    $rows = nhaSampleRows();
    $rows = array_map(function (array $row): array {
        unset($row['HF'], $row['HF_version']);

        return $row;
    }, $rows);
    $rows[] = [...$rows[0], 'HC' => 'HC.2', 'value' => '0.00'];
    $fields = array_map(fn (string $name): array => ['name' => $name, 'type' => $name === 'value' ? 'decimal' : 'string', 'meaning' => $name], array_keys($rows[0]));
    $dataset = nhaReportDataset($rows, ['fields' => $fields]);

    $this->actingAs($this->actor)->get(route('applications.nha.report', ['dataset' => $dataset->id]))
        ->assertSuccessful()->assertSee('Inpatient curative care')->assertSee('Rehabilitative care')->assertSee('0.00')
        ->assertDontSee('Current expenditure by financing scheme');
});

test('unknown codes, mixed scope and overlapping parent codes fail closed', function () {
    $cases = [
        ['HC' => 'HC.999', 'message' => 'absent from the declared classification'],
        ['HF' => 'HF.999', 'message' => 'absent from the declared classification'],
        ['currency' => 'USD', 'message' => 'different period, geography or currency'],
        ['HC' => 'HC.1', 'message' => 'could overlap'],
    ];
    foreach ($cases as $case) {
        $rows = nhaSampleRows();
        $rows[1][array_key_first($case)] = reset($case);
        $dataset = nhaReportDataset($rows);
        $this->actingAs($this->actor)->get(route('applications.nha.report', ['dataset' => $dataset->id]))
            ->assertSuccessful()->assertSee($case['message'])->assertDontSee('Total current expenditure');
    }
});

test('missing amounts and partially classified financing schemes cannot create misleading totals', function () {
    foreach ([['value' => 'not available', 'message' => 'non-negative numeric value'], ['HF' => '', 'message' => 'needs an HF code']] as $case) {
        $rows = nhaSampleRows();
        $rows[1][array_key_first($case)] = reset($case);
        $dataset = nhaReportDataset($rows);

        $this->actingAs($this->actor)->get(route('applications.nha.report', ['dataset' => $dataset->id]))
            ->assertSuccessful()->assertSee($case['message'])->assertDontSee('Total current expenditure');
    }
});

test('modeled or incomplete datasets are not offered as report inputs', function () {
    $dataset = nhaReportDataset(nhaSampleRows(), ['data_type' => 'MODELED']);

    $this->actingAs($this->actor)->get(route('applications.nha.report'))->assertSuccessful()->assertSee('No report-ready datasets');
    $this->actingAs($this->actor)->get(route('applications.nha.report', ['dataset' => $dataset->id]))
        ->assertSuccessful()->assertSee('admitted, observed SHA table');
});

test('warehouse access and source reuse are rechecked when viewing the report', function () {
    $other = User::factory()->create();
    $other->assignRole('administrator');
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'],
        'operations' => ['access', 'reuse'],
    ]);
    $grant->authorizedUsers()->attach($this->actor->id);
    $dataset = nhaReportDataset(nhaSampleRows(), [
        'access_conditions' => [['grant_id' => $grant->id, 'scope' => ['concept' => 'budget', 'period' => '2024', 'geography' => 'national'], 'terms' => 'Synthetic test data']],
    ]);
    $url = route('applications.nha.report', ['dataset' => $dataset->id]);
    $this->actingAs($this->actor)->get($url)->assertSuccessful()->assertSee('Inpatient curative care');
    $this->actingAs($other)->get($url)->assertForbidden();
    $grant->update(['operations' => ['access']]);
    $this->actingAs($this->actor)->get($url)->assertForbidden();
});

test('the downloadable CSV contains the report tables, scope and working-report provenance', function () {
    $dataset = nhaReportDataset(nhaSampleRows());
    $page = $this->actingAs($this->actor)->get(route('applications.nha.report', ['dataset' => $dataset->id]));
    $page->assertSee('Download CSV')->assertSee('Download PDF');

    $response = $this->get(route('applications.nha.report.csv', $dataset));
    $response->assertSuccessful()->assertDownload("nha-working-report-dataset-{$dataset->id}-v1.csv");
    $rows = array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\n", trim($response->streamedContent())));
    expect($rows[0])->toBe(['section', 'code', 'label', 'amount', 'currency', 'classification_version', 'period', 'geography', 'warehouse_dataset_id', 'warehouse_version', 'dataset_name', 'report_status'])
        ->and(collect($rows)->first(fn (array $row): bool => $row[1] === 'HC.1.1')[3])->toBe('100.00')
        ->and(collect($rows)->first(fn (array $row): bool => $row[0] === 'HF' && $row[1] === '')[3])->toBe('200.00')
        ->and(collect($rows)->first(fn (array $row): bool => $row[0] === 'CAPITAL')[3])->toBe('15.00')
        ->and($rows[1][8])->toBe((string) $dataset->id)
        ->and($rows[1][11])->toContain('not an approved statistical release');
});

test('an HC-only CSV omits financing schemes and neutralizes spreadsheet formulas in metadata', function () {
    $rows = array_map(function (array $row): array {
        unset($row['HF'], $row['HF_version']);

        return $row;
    }, nhaSampleRows());
    $fields = array_map(fn (string $name): array => ['name' => $name], array_keys($rows[0]));
    $dataset = nhaReportDataset($rows, ['fields' => $fields, 'name' => '=BAD()']);

    $content = $this->actingAs($this->actor)->get(route('applications.nha.report.csv', $dataset))
        ->assertSuccessful()->streamedContent();
    expect($content)->not->toContain('HF,')
        ->and($content)->toContain("'=BAD()");
});

test('the PDF download uses the working-report content without creating a published artifact', function () {
    Storage::fake('local');
    $dataset = nhaReportDataset(nhaSampleRows());
    $this->mock(NationalReportRenderer::class)
        ->shouldReceive('render')->once()
        ->andReturnUsing(function (string $html, string $id, string $path) use ($dataset): string {
            expect($html)->toContain('Working report')
                ->toContain('not an approved statistical release')
                ->toContain('Inpatient curative care')
                ->toContain('Household out-of-pocket payment')
                ->toContain('Capital expenditure')
                ->toContain('warehouse dataset #'.$dataset->id);
            Storage::disk('local')->put($path, '%PDF-1.4 test document');

            return hash('sha256', '%PDF-1.4 test document');
        });

    $this->actingAs($this->actor)->get(route('applications.nha.report.pdf', $dataset))
        ->assertSuccessful()->assertDownload("nha-working-report-dataset-{$dataset->id}-v1.pdf")
        ->assertHeader('Content-Type', 'application/pdf');
    $this->assertDatabaseCount('national_report_artifacts', 0);
});

test('the configured browser produces a downloadable working-report PDF', function () {
    $binary = config('health_financing.report.chromium_binary', 'google-chrome');
    if (! is_executable($binary) && ! is_executable('/usr/bin/'.$binary)) {
        $this->markTestSkipped('The configured PDF browser is not installed.');
    }
    $dataset = nhaReportDataset(nhaSampleRows());
    $response = $this->actingAs($this->actor)->get(route('applications.nha.report.pdf', $dataset))
        ->assertSuccessful()->assertDownload("nha-working-report-dataset-{$dataset->id}-v1.pdf");
    $path = $response->baseResponse->getFile()->getPathname();
    try {
        expect(file_get_contents($path, false, null, 0, 8))->toStartWith('%PDF-');
    } finally {
        @unlink($path);
    }
});

test('downloads recheck export capability and source grant before generating either format', function () {
    $dataset = nhaReportDataset(nhaSampleRows());
    $viewer = User::factory()->create();
    $viewer->givePermissionTo('view:exchange-datasets');
    $this->actingAs($viewer)->get(route('applications.nha.report', ['dataset' => $dataset->id]))
        ->assertSuccessful()->assertDontSee('Download CSV')->assertDontSee('Download PDF');
    foreach (['csv', 'pdf'] as $format) {
        $this->get(route('applications.nha.report.'.$format, $dataset))->assertForbidden();
    }

    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'],
        'operations' => ['access', 'reuse'],
    ]);
    $grant->authorizedUsers()->attach($this->actor->id);
    $protected = nhaReportDataset(nhaSampleRows(), [
        'access_conditions' => [['grant_id' => $grant->id, 'scope' => ['concept' => 'budget', 'period' => '2024', 'geography' => 'national'], 'terms' => 'Synthetic test data']],
    ]);
    $this->actingAs($this->actor)->get(route('applications.nha.report', ['dataset' => $protected->id]))
        ->assertSuccessful()->assertDontSee('Download CSV');
    foreach (['csv', 'pdf'] as $format) {
        $this->get(route('applications.nha.report.'.$format, $protected))->assertForbidden();
    }

    $grant->update(['operations' => ['access', 'reuse', 'export']]);
    $this->get(route('applications.nha.report.csv', $protected))->assertSuccessful()->assertDownload();
    $grant->update(['operations' => ['access', 'reuse']]);
    foreach (['csv', 'pdf'] as $format) {
        $this->get(route('applications.nha.report.'.$format, $protected))->assertForbidden();
    }
});

test('invalid and inaccessible datasets cannot be exported', function () {
    $invalid = nhaReportDataset(nhaSampleRows(), ['data_type' => 'MODELED']);
    $other = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'],
        'operations' => ['access', 'reuse', 'export'],
    ]);
    $grant->authorizedUsers()->attach($this->actor->id);
    $restricted = nhaReportDataset(nhaSampleRows(), [
        'access_conditions' => [['grant_id' => $grant->id, 'scope' => ['concept' => 'budget', 'period' => '2024', 'geography' => 'national'], 'terms' => 'Synthetic test data']],
    ]);
    foreach (['csv', 'pdf'] as $format) {
        $this->actingAs($this->actor)->get(route('applications.nha.report.'.$format, $invalid))
            ->assertSessionHasErrors('dataset');
        $this->actingAs($other)->get(route('applications.nha.report.'.$format, $restricted))
            ->assertForbidden();
    }
});
