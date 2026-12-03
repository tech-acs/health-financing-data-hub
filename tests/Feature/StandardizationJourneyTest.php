<?php

use App\Jobs\StandardizeDataset;
use App\Models\BuiltInPipelineRun;
use App\Models\ExchangeAdmissionReview;
use App\Models\ExchangeDataset;
use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\Processing\RawRecordReader;
use App\Services\Processing\StandardizationService;
use App\Services\Processing\TabularStandardizer;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use Spatie\SimpleExcel\SimpleExcelWriter;
use Symfony\Component\HttpKernel\Exception\HttpException;

function standardizationScenario(string $format = 'CSV', ?string $bytes = null): array
{
    Storage::fake('local');
    Queue::fake();
    $executor = User::factory()->administrator()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('approver');
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'],
        'operations' => ['staging', 'access', 'transformation', 'reuse', 'export'],
    ]);
    $grant->authorizedUsers()->attach([$executor->id, $reviewer->id]);
    if ($format === 'XLS' && $bytes === null) {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A1', 'id');
        $sheet->setCellValue('B1', 'amount');
        $sheet->setCellValueExplicit('A2', '0007', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('B2', '12.50', DataType::TYPE_STRING);
        $path = tempnam('/tmp/opencode', 'standardization-xls-');
        try {
            (new Xls($spreadsheet))->save($path);
            $bytes = file_get_contents($path);
        } finally {
            $spreadsheet->disconnectWorksheets();
            @unlink($path);
        }
    } elseif ($format === 'XLSX' && $bytes === null) {
        $path = tempnam('/tmp/opencode', 'standardization-').'.xlsx';
        try {
            $writer = SimpleExcelWriter::create($path)->noHeaderRow();
            $writer->addRow(['id', 'amount']);
            $writer->addRow(['0007', '12.50']);
            $writer->close();
            $bytes = file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }
    $bytes ??= "id,amount\n0007,12.50\n";
    $input = app(WarehouseCollectionService::class)->collect($executor,
        ['grant_id' => $grant->id, 'series_name' => 'Budget table', 'coverage' => '2024',
            'concept' => 'budget', 'period' => '2024', 'geography' => 'national'],
        UploadedFile::fake()->createWithContent('source.'.strtolower($format), $bytes));

    return [$executor, $reviewer, $grant, $input, $bytes];
}

function standardizationOptions(): array
{
    return ['target_series' => 'budget-table', 'description' => 'Budget table with exact values',
        'delimiter' => ',', 'sheet' => null, 'columns' => [
            ['position' => 1, 'name' => 'identifier', 'meaning' => 'Text identifier', 'type' => 'text', 'required' => true],
            ['position' => 2, 'name' => 'amount', 'meaning' => 'Reported amount', 'type' => 'decimal', 'scale' => 2],
        ]];
}

test('csv, xls, and xlsx runs create exact review candidates and only independent approval admits them', function (string $format) {
    [$executor, $reviewer, $grant, $input, $original] = standardizationScenario($format);
    $service = app(StandardizationService::class);
    $preview = $service->inspect($executor, $input->id);
    expect($preview['headers'])->toBe(['id', 'amount']);
    $run = $service->start($executor, $input->id, standardizationOptions());
    Queue::assertPushed(StandardizeDataset::class);
    expect(ExchangeDataset::count())->toBe(0)->and(ExchangeAdmissionReview::count())->toBe(0);
    $service->process($run->id);
    expect($run->fresh()->status)->toBe('SUCCEEDED')
        ->and($run->fresh()->output[0]['data'])->toBe(['identifier' => '0007', 'amount' => '12.50'])
        ->and(ExchangeDataset::count())->toBe(0);
    $exchange = app(ExchangeDatasetService::class);
    $review = $exchange->reviews($reviewer)->sole();
    expect($review->built_in_pipeline_run_id)->toBe($run->id);
    $this->actingAs($reviewer)->get(route('exchange.reviews.show', $review))->assertSuccessful()->assertSee('0007');
    expect(fn () => $exchange->decide($executor, $review, 'APPROVED', 'Verified original source.'))->toThrow(HttpException::class);
    $exchange->decide($reviewer, $review, 'APPROVED', 'Verified original source.');
    $dataset = ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->sole();
    expect($dataset->records)->toBe($run->fresh()->output)
        ->and($dataset->is_current)->toBeFalse()
        ->and(Storage::disk($input->storageDisk())->get($input->file_path))->toBe($original);
    $service->process($run->id);
    expect(ExchangeDataset::count())->toBe(1);
})->with(['CSV', 'XLS', 'XLSX']);

test('a prepared numeric year column can pass admission without a false schema change', function () {
    [$executor, $reviewer, , $input] = standardizationScenario(bytes: "id,2010\n0007,42.5\n");
    $run = app(StandardizationService::class)->start($executor, $input->id, [
        ...standardizationOptions(),
        'columns' => [
            ['position' => 1, 'name' => 'Identifier', 'meaning' => 'Text identifier', 'type' => 'text'],
            ['position' => 2, 'name' => '2010', 'meaning' => '2010 expenditure', 'type' => 'decimal', 'scale' => 2],
        ],
    ]);
    app(StandardizationService::class)->process($run->id);
    $review = ExchangeAdmissionReview::query()->sole();

    app(ExchangeDatasetService::class)->decide($reviewer, $review, 'APPROVED', 'Verified year column and original.');

    expect($review->fresh()->status)->toBe('APPROVED')
        ->and(ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->sole()->records[0]['data']['2010'])->toBe('42.50');
});

test('an admitted dataset presents its records as a table and keeps technical provenance behind a dialog', function () {
    [$executor, $reviewer, , $input] = standardizationScenario(bytes: "id,2010\n0007,42.5\n");
    $run = app(StandardizationService::class)->start($executor, $input->id, [
        ...standardizationOptions(),
        'columns' => [
            ['position' => 1, 'name' => 'Identifier', 'meaning' => 'Text identifier', 'type' => 'text'],
            ['position' => 2, 'name' => '2010', 'meaning' => '2010 expenditure', 'type' => 'decimal', 'scale' => 2],
        ],
    ]);
    app(StandardizationService::class)->process($run->id);
    app(ExchangeDatasetService::class)->decide($reviewer, ExchangeAdmissionReview::query()->sole(), 'APPROVED', 'Verified year column and original.');
    $dataset = ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->sole();

    $page = Livewire::actingAs($executor)->test('pages::exchange.datasets.show', ['dataset' => $dataset->id])
        ->assertSee('Prepared values and original source record coordinates')
        ->assertSee('Source record')
        ->assertSee('Identifier')
        ->assertSee('2010')
        ->assertSee('42.50')
        ->assertSee('View technical details')
        ->assertSee('Admission does not publish data publicly or establish fitness for a particular application.')
        ->assertDontSee('Version-specific field relationships')
        ->assertDontSee('Run configuration')
        ->call('openTechnicalDetails')
        ->assertSee('Run configuration')
        ->call('closeTechnicalDetails')
        ->assertDontSee('Run configuration');

    $actions = (string) str($page->html())->between('<nav aria-label="Dataset actions"', '</nav>');
    expect($actions)->toContain('View relationships', 'Export CSV', 'Select as current')
        ->not->toContain('Back to catalogue')
        ->and($actions)->toContain('lg:flex-nowrap');
    $exportLink = explode('>', (string) str($actions)->after('href="'.route('exchange.datasets.export', $dataset).'"'), 2)[0];
    expect($exportLink)->not->toContain('wire:navigate');
});

test('admission still rejects a prepared row with a genuinely different column name', function () {
    [$executor, $reviewer, , $input] = standardizationScenario();
    $run = app(StandardizationService::class)->start($executor, $input->id, standardizationOptions());
    app(StandardizationService::class)->process($run->id);
    $review = ExchangeAdmissionReview::query()->sole();
    $output = $run->fresh()->output;
    $output[0]['data']['unexpected'] = $output[0]['data']['amount'];
    unset($output[0]['data']['amount']);
    DB::table('built_in_pipeline_runs')->where('id', $run->id)->update(['output' => json_encode($output, JSON_THROW_ON_ERROR)]);

    expect(fn () => app(ExchangeDatasetService::class)->decide($reviewer, $review, 'APPROVED', 'Verified original source.'))
        ->toThrow(ValidationException::class, 'The candidate schema changed.');
    expect($review->fresh()->status)->toBe('PENDING')
        ->and(ExchangeDataset::count())->toBe(0);
});

test('xls and xlsx versions are both available to the same authorized user', function () {
    [$executor, , $grant, $xls] = standardizationScenario('XLS');
    $xlsx = app(WarehouseCollectionService::class)->collect($executor,
        ['grant_id' => $grant->id, 'series_name' => 'Another source', 'coverage' => '2024',
            'concept' => 'budget', 'period' => '2024', 'geography' => 'national'],
        UploadedFile::fake()->createWithContent('another.xlsx', 'preserved original'));

    expect(app(StandardizationService::class)->inputs($executor)->pluck('id')->all())
        ->toContain($xls->id, $xlsx->id);
    Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->assertSee('XLS v'.$xls->version_number)->assertSee('XLSX v'.$xlsx->version_number);
    expect(app(WarehouseCollectionService::class)->previewSample($executor, $xls)['rows'][0])
        ->toBe(['id' => '0007', 'amount' => '12.50']);
});

test('a malformed xls original cannot be previewed or standardized', function () {
    [$executor, , , $xls] = standardizationScenario('XLS', 'not a legacy workbook');

    expect(app(WarehouseCollectionService::class)->previewSample($executor, $xls)['reason'])
        ->toBe('The source could not be previewed. Download the original to inspect it.');
    expect(fn () => app(StandardizationService::class)->inspect($executor, $xls->id))
        ->toThrow(ValidationException::class);
});

test('xls formulas are rejected rather than evaluated during standardization', function () {
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setCellValue('A1', 'id');
    $sheet->setCellValue('B1', 'amount');
    $sheet->setCellValue('A2', '0007');
    $sheet->setCellValue('B2', '=1+1');
    $path = tempnam('/tmp/opencode', 'standardization-formula-');
    try {
        (new Xls($spreadsheet))->save($path);
        $bytes = file_get_contents($path);
    } finally {
        $spreadsheet->disconnectWorksheets();
        @unlink($path);
    }
    [$executor, , , $xls] = standardizationScenario('XLS', $bytes);

    expect(fn () => app(StandardizationService::class)->inspect($executor, $xls->id))
        ->toThrow(ValidationException::class, 'Formula cells cannot be standardized.');
});

test('xls worksheet selection and row limits apply without changing the original', function () {
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->setTitle('Cover')->setCellValue('A1', 'cover');
    $sheet = $spreadsheet->createSheet();
    $sheet->setTitle('Data');
    $sheet->setCellValue('A1', 'id');
    $sheet->setCellValue('B1', 'amount');
    $sheet->setCellValueExplicit('A2', '0007', DataType::TYPE_STRING);
    $sheet->setCellValue('B2', '12.50');
    $sheet->setCellValue('A3', '0008');
    $sheet->setCellValue('B3', '14.00');
    $path = tempnam('/tmp/opencode', 'standardization-sheets-');
    try {
        (new Xls($spreadsheet))->save($path);
        $bytes = file_get_contents($path);
    } finally {
        $spreadsheet->disconnectWorksheets();
        @unlink($path);
    }
    [$executor, , , $xls] = standardizationScenario('XLS', $bytes);
    $service = app(StandardizationService::class);

    expect($service->inspect($executor, $xls->id, ['sheet' => 'Data'])['headers'])->toBe(['id', 'amount']);
    expect($service->worksheets($executor, $xls->id))->toBe(['Cover', 'Data']);
    expect(fn () => $service->inspect($executor, $xls->id, ['sheet' => 'Missing']))
        ->toThrow(ValidationException::class);
    config(['tabular.limits.records' => 2]);
    $run = $service->start($executor, $xls->id, [...standardizationOptions(), 'sheet' => 'Data']);
    $service->process($run->id);
    expect($run->fresh()->status)->toBe('FAILED')
        ->and(ExchangeAdmissionReview::count())->toBe(0)
        ->and(Storage::disk($xls->storageDisk())->get($xls->file_path))->toBe($bytes);
});

test('the worksheet selector lists actual sheets and selects the first before loading a sample', function () {
    $path = tempnam('/tmp/opencode', 'standardization-sheets-').'.xlsx';
    try {
        $writer = SimpleExcelWriter::create($path)->noHeaderRow()->nameCurrentSheet('Cover');
        $writer->addRow(['cover']);
        $writer->addNewSheetAndMakeItCurrent('Data')->addRow(['id', 'amount']);
        $writer->addRow(['0007', '12.50']);
        $writer->close();
        $bytes = file_get_contents($path);
    } finally {
        @unlink($path);
    }

    [$executor, , , $input] = standardizationScenario('XLSX', $bytes);
    expect(app(StandardizationService::class)->worksheets($executor, $input->id))->toBe(['Cover', 'Data']);

    Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id)
        ->assertSet('worksheets', ['Cover', 'Data'])
        ->assertSet('sheet', 'Cover')
        ->assertSee('<option value="Cover">Cover</option>', false)
        ->assertSee('<option value="Data">Data</option>', false)
        ->set('sheet', 'Data')
        ->assertSee('Column 1 · id')
        ->assertDontSee('Worksheet name (optional)');
});

test('empty spreadsheet rows between data records do not become candidate records', function () {
    $path = tempnam('/tmp/opencode', 'standardization-empty-').'.xlsx';
    try {
        $writer = SimpleExcelWriter::create($path)->noHeaderRow();
        $writer->addRow(['id', 'amount']);
        $writer->addRow(['0007', '12.50']);
        $writer->addRow([]);
        $writer->addRow(['0008', '14.00']);
        $writer->close();
        $bytes = file_get_contents($path);
    } finally {
        @unlink($path);
    }
    [$executor, , , $input] = standardizationScenario('XLSX', $bytes);
    $readerRows = iterator_to_array(app(RawRecordReader::class)->xlsx($bytes));
    expect(collect($readerRows)->where('empty', true))->not->toBeEmpty();

    $service = app(StandardizationService::class);
    expect($service->inspect($executor, $input->id)['records'])->toHaveCount(2);
    $run = $service->start($executor, $input->id, standardizationOptions());
    $service->process($run->id);
    expect($run->fresh()->status)->toBe('SUCCEEDED')
        ->and($run->fresh()->output)->toHaveCount(2)
        ->and($run->fresh()->output[0]['data'])->toBe(['identifier' => '0007', 'amount' => '12.50'])
        ->and($run->fresh()->output[1]['data'])->toBe(['identifier' => '0008', 'amount' => '14.00']);
});

test('a spreadsheet run pins an explicit worksheet data range and ignores notes outside it', function () {
    $path = tempnam('/tmp/opencode', 'standardization-range-').'.xlsx';
    try {
        $writer = SimpleExcelWriter::create($path)->noHeaderRow();
        $writer->addRow(['Report title']);
        $writer->addRow(['id', 'amount']);
        $writer->addRow(['0007', '12.50']);
        $writer->addRow([]);
        $writer->addRow(['Notes after the table']);
        $writer->close();
        $bytes = file_get_contents($path);
    } finally {
        @unlink($path);
    }
    [$executor, , , $input] = standardizationScenario('XLSX', $bytes);
    $service = app(StandardizationService::class);
    $range = ['header_row' => 2, 'first_row' => 3, 'last_row' => 3];

    expect(fn () => $service->inspect($executor, $input->id, ['header_row' => 2, 'first_row' => 3]))
        ->toThrow(ValidationException::class, 'row:5: column count differs from the header row.');
    expect($service->inspect($executor, $input->id, $range)['headers'])->toBe(['id', 'amount']);
    Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id)
        ->assertSee('Header row')->assertSee('First data row')->assertSee('Last data row (optional)')
        ->assertSee('column count differs from the header row.')
        ->set('headerRow', 2)->set('firstRow', 3)->set('lastRow', 3)
        ->assertSee('Column 1 · id')->assertDontSee('column count differs from the header row.');
    $run = $service->start($executor, $input->id, [...standardizationOptions(), ...$range]);
    expect($run->configuration['header_row'])->toBe(2)
        ->and($run->configuration['first_row'])->toBe(3)
        ->and($run->configuration['last_row'])->toBe(3);
    $service->process($run->id);
    expect($run->fresh()->status)->toBe('SUCCEEDED')
        ->and($run->fresh()->output)->toHaveCount(1);
    expect(fn () => $service->inspect($executor, $input->id, ['first_row' => 3, 'last_row' => 2]))
        ->toThrow(ValidationException::class);
});

test('a title before the first data row and a note inside the range require explicit exclusion', function () {
    $path = tempnam('/tmp/opencode', 'standardization-section-').'.xlsx';
    try {
        $writer = SimpleExcelWriter::create($path)->noHeaderRow();
        $writer->addRow(['id', 'amount']);
        $writer->addRow(['Section 7: Debt, Debt Service and Fiscal Constraints']);
        foreach (range(3, 7) as $row) {
            $writer->addRow(['000'.$row, '12.50']);
        }
        $writer->addRow(['Note:']);
        $writer->addRow(['0009', '20.00']);
        $writer->close();
        $bytes = file_get_contents($path);
    } finally {
        @unlink($path);
    }
    [$executor, , , $input] = standardizationScenario('XLSX', $bytes);
    $service = app(StandardizationService::class);
    $range = ['header_row' => 1, 'first_row' => 3, 'last_row' => 9, 'excluded_rows' => '8'];

    expect(fn () => $service->inspect($executor, $input->id, [...$range, 'excluded_rows' => null]))
        ->toThrow(ValidationException::class, 'row:8: column count differs from the header row.');
    expect($service->inspect($executor, $input->id, $range)['records'])->toHaveCount(6);
    Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id)->assertSee('First data row')->assertSee('Exclude rows (optional)')
        ->set('firstRow', 3)->set('lastRow', 9)->set('excludedRows', '8')
        ->assertSee('Column 1 · id')->assertDontSee('column count differs from the header row.');
    $run = $service->start($executor, $input->id, [...standardizationOptions(), ...$range]);
    expect($run->configuration['excluded_rows'])->toBe('8');
    $service->process($run->id);
    expect($run->fresh()->status)->toBe('SUCCEEDED')
        ->and($run->fresh()->output)->toHaveCount(6);
    $review = ExchangeAdmissionReview::query()->sole();
    $this->actingAs($executor)->get(route('exchange.reviews.show', $review))
        ->assertSuccessful()->assertSee('Worksheet rows used')->assertSee('Excluded 8');
    expect(fn () => $service->inspect($executor, $input->id, [...$range, 'excluded_rows' => '1']))
        ->toThrow(ValidationException::class);
});

test('pending candidate appears to its owner in the warehouse but not in the admitted catalogue', function () {
    [$executor, $reviewer, $grant, $input] = standardizationScenario();
    $service = app(StandardizationService::class);
    $run = $service->start($executor, $input->id, standardizationOptions());
    $service->process($run->id);
    $review = ExchangeAdmissionReview::query()->sole();

    $this->actingAs($executor)->get(route('exchange.datasets.index'))
        ->assertSuccessful()->assertSee('Your candidates awaiting review')
        ->assertSee('Run #'.$run->id)->assertSee(route('exchange.reviews.show', $review))
        ->assertSee('No admitted datasets');
    $this->actingAs($executor)->get(route('exchange.reviews.show', $review))
        ->assertSuccessful()->assertSee('Awaiting independent approval')
        ->assertDontSee('wire:submit.prevent');
    $this->actingAs($executor)->get(route('processing.tabular.show', $run))
        ->assertRedirect(route('exchange.reviews.show', $review));
    $this->actingAs($reviewer)->get(route('exchange.reviews.show', $review))->assertSuccessful();
    $this->actingAs($reviewer)->get(route('exchange.datasets.index'))->assertDontSee('Your candidates awaiting independent review');
    $grant->update(['operations' => ['staging', 'access']]);
    $this->actingAs($executor)->get(route('exchange.datasets.index'))
        ->assertDontSee('Your candidates awaiting review')->assertDontSee('Run #'.$run->id);
    $this->actingAs($executor)->get(route('exchange.reviews.show', $review))->assertForbidden();
    expect(ExchangeDataset::count())->toBe(0);
});

test('candidate inspection never grants its run owner decision permission', function () {
    [$executor, , , $input] = standardizationScenario();
    $run = app(StandardizationService::class)->start($executor, $input->id, standardizationOptions());
    app(StandardizationService::class)->process($run->id);
    $review = ExchangeAdmissionReview::query()->sole();

    Livewire::actingAs($executor)->test('pages::exchange.reviews.index', ['review' => $review->id])
        ->assertSee('Prepared rows')
        ->assertDontSee('Approve and admit')
        ->set('decisionFinding', 'Verified the original and values.')
        ->call('decide', 'APPROVED')
        ->assertForbidden();
    expect($review->fresh()->status)->toBe('PENDING')
        ->and(ExchangeDataset::count())->toBe(0);
});

test('the shared candidate page lets an authorized owner inspect rows beyond the first sample', function () {
    $rows = implode('', array_map(fn (int $number): string => sprintf("%04d,12.50\n", $number), range(1, 27)));
    [$executor, $reviewer, , $input] = standardizationScenario(bytes: "id,amount\n".$rows);
    $run = app(StandardizationService::class)->start($executor, $input->id, standardizationOptions());
    app(StandardizationService::class)->process($run->id);
    $review = ExchangeAdmissionReview::query()->sole();

    Livewire::actingAs($executor)->test('pages::exchange.reviews.index', ['review' => $review->id])
        ->assertSee('Source record')
        ->assertSee('Prepared values and original source record coordinates')
        ->assertSee('0001')->assertDontSee('0026')
        ->call('changePreviewPage', 2)
        ->assertSee('0026')->assertSee('Page 2 of 2')
        ->assertDontSee('Approve and admit');

    app(ExchangeDatasetService::class)->decide($reviewer, $review, 'APPROVED', 'Verified source rows and schema.');
    $this->actingAs($executor)->get(route('exchange.reviews.show', $review))
        ->assertSuccessful()->assertSee('Approved and admitted');
    $dataset = ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->sole();
    Livewire::actingAs($executor)->test('pages::exchange.datasets.show', ['dataset' => $dataset->id])
        ->assertSee('0001')->assertDontSee('0026')
        ->call('changePreviewPage', 2)
        ->assertSee('0026')->assertSee('Page 2 of 2');
    $this->actingAs($executor)->get(route('processing.tabular.show', $run))
        ->assertRedirect(route('exchange.reviews.show', $review));
});

test('technical run details are hidden until requested on preparation and admission pages', function () {
    [$executor, $reviewer, , $input] = standardizationScenario();
    $service = app(StandardizationService::class);
    $run = $service->start($executor, $input->id, standardizationOptions());
    $service->process($run->id);
    $review = ExchangeAdmissionReview::query()->sole();

    Livewire::actingAs($executor)->test('pages::exchange.reviews.index', ['review' => $review->id])
        ->assertSee('View technical details')
        ->assertDontSee('Run options')
        ->assertDontSee('Runtime and scan')
        ->call('openTechnicalDetails')
        ->assertSee('Run options')
        ->assertSee('Runtime and scan')
        ->call('closeTechnicalDetails')
        ->assertDontSee('Run options');

    Livewire::actingAs($reviewer)->test('pages::exchange.reviews.index', ['review' => $review->id])
        ->assertSee('View technical details')
        ->assertDontSee('Run options')
        ->call('openTechnicalDetails')
        ->assertSee('Run options')
        ->call('closeTechnicalDetails')
        ->assertDontSee('Run options');
});

test('local reviewers may decide their own run without losing approval or source access checks', function () {
    [$executor, , $grant, $input] = standardizationScenario();
    $service = app(StandardizationService::class);
    $run = $service->start($executor, $input->id, standardizationOptions());
    $service->process($run->id);
    $review = ExchangeAdmissionReview::query()->sole();
    $exchange = app(ExchangeDatasetService::class);
    $environment = app()->environment();

    try {
        app()->detectEnvironment(fn (): string => 'local');
        $this->actingAs($executor)->get(route('exchange.reviews.show', $review))
            ->assertSuccessful()
            ->assertDontSee('You cannot approve your own run')
            ->assertSee('Approve and admit');
        $this->actingAs($executor)->get(route('exchange.reviews.show', $review))->assertSuccessful();

        $grant->authorizedUsers()->detach($executor->id);
        expect(fn () => $exchange->decide($executor, $review, 'APPROVED', 'Verified local source.'))->toThrow(HttpException::class);
        $grant->authorizedUsers()->attach($executor->id);

        $unprivileged = User::factory()->create();
        $grant->authorizedUsers()->attach($unprivileged->id);
        $this->actingAs($unprivileged)->get(route('exchange.reviews.show', $review))->assertForbidden();
        expect(fn () => $exchange->decide($unprivileged, $review, 'APPROVED', 'Verified local source.'))->toThrow(HttpException::class);

        app()->detectEnvironment(fn (): string => 'production');
        $this->actingAs($executor)->get(route('exchange.reviews.show', $review))
            ->assertSuccessful()->assertDontSee('Approve and admit');
        expect(fn () => $exchange->decide($executor, $review, 'APPROVED', 'Verified local source.'))->toThrow(HttpException::class);
        app()->detectEnvironment(fn (): string => 'local');

        $exchange->decide($executor, $review, 'APPROVED', 'Verified local source.');
        expect($review->fresh()->reviewed_by_user_id)->toBe($executor->id)
            ->and(ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->exists())->toBeTrue();
    } finally {
        app()->detectEnvironment(fn (): string => $environment);
    }
});

test('invalid values block the entire candidate and never enter the review queue', function () {
    [$executor, , , $input] = standardizationScenario(bytes: "id,amount\n0007,12.50\n0008,unknown\n");
    $run = app(StandardizationService::class)->start($executor, $input->id, standardizationOptions());
    app(StandardizationService::class)->process($run->id);

    expect($run->fresh()->status)->toBe('FAILED')->and($run->fresh()->output)->toBe([])
        ->and(ExchangeAdmissionReview::count())->toBe(0);
});

test('review rechecks current source rights and rejection does not admit data', function () {
    [$executor, $reviewer, $grant, $input] = standardizationScenario();
    $service = app(StandardizationService::class);
    $run = $service->start($executor, $input->id, standardizationOptions());
    $service->process($run->id);
    $exchange = app(ExchangeDatasetService::class);
    $review = $exchange->reviews($reviewer)->sole();
    $grant->update(['operations' => ['staging', 'access']]);
    expect($exchange->reviews($reviewer))->toBeEmpty();
    $grant->update(['operations' => ['staging', 'access', 'transformation', 'reuse', 'export']]);
    $exchange->decide($reviewer, $review, 'REJECTED', 'Incorrect source period.', 'Upload the corrected source and run it again.');
    expect($review->fresh()->status)->toBe('REJECTED')->and(ExchangeDataset::count())->toBe(0);
});

test('revoked transformation rights stop a queued run before any review is created', function () {
    [$executor, , $grant, $input] = standardizationScenario();
    $service = app(StandardizationService::class);
    $run = $service->start($executor, $input->id, standardizationOptions());
    $grant->update(['operations' => ['staging', 'access']]);
    $service->process($run->id);

    expect($run->fresh()->status)->toBe('FAILED')
        ->and($run->fresh()->output)->toBe([])
        ->and(ExchangeAdmissionReview::count())->toBe(0);
});

test('a header-only dataset cannot become a review candidate', function () {
    [$executor, , , $input] = standardizationScenario(bytes: "id,amount\n");
    $service = app(StandardizationService::class);
    $run = $service->start($executor, $input->id, standardizationOptions());
    $service->process($run->id);

    expect($run->fresh()->status)->toBe('FAILED')
        ->and(ExchangeAdmissionReview::count())->toBe(0);
});

test('a readable csv without transformation rights is explained instead of silently disappearing', function () {
    [$executor, , $grant, $input] = standardizationScenario();
    $grant->update(['operations' => ['access', 'staging']]);

    Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->assertSee('Budget table · 2024 · CSV')
        ->assertSee('source authorization does not permit transformation and warehouse reuse')
        ->assertDontSee('<option value="'.$input->id.'">', false);
    expect(app(StandardizationService::class)->inputs($executor))->toBeEmpty();
    expect(fn () => app(StandardizationService::class)->start($executor, $input->id, standardizationOptions()))
        ->toThrow(AuthorizationException::class);
    $unrelatedAdministrator = User::factory()->administrator()->create();
    expect(app(StandardizationService::class)->unavailableInputs($unrelatedAdministrator))->toBeEmpty();
});

test('the run screen starts without requiring a configuration revision', function () {
    [$executor, , , $input] = standardizationScenario();
    Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id)
        ->assertSee('Target warehouse series key')
        ->assertSee('0007')
        ->set('targetSeries', 'budget-table')
        ->set('description', 'Budget table with exact values')
        ->call('execute')
        ->assertHasNoErrors();
});

test('the standardization form keeps column guidance and its submit action together', function () {
    [$executor, , , $input] = standardizationScenario();
    $html = Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id)
        ->assertSee('Run standardization')
        ->html();

    expect(substr_count($html, 'Capitalization and spaces are kept; names must be unique.'))->toBe(1);

    $panelStart = strpos($html, 'Standardize and preview');
    $panelEnd = strpos($html, '</section>', $panelStart);
    $panel = substr($html, $panelStart, $panelEnd - $panelStart);
    expect(substr_count($panel, 'wire:model.live="columns.'))->toBeGreaterThanOrEqual(2)
        ->and($panel)->toContain('type="submit"', 'Run standardization', 'Proposed standardization output', 'popover="auto"')
        ->and($html)->toContain('Review the output preview before running.', 'The run checks the complete file', 'independent review')
        ->and($html)->not->toContain('1. Select a dataset', '2. Standardize the table', '3. Run and request approval', '<fieldset');
});

test('column options keep their positioned popover during a live data type change', function () {
    [$executor, , , $input] = standardizationScenario();
    $component = Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id);

    foreach (['text', 'decimal'] as $type) {
        $component->set('columns.0.type', $type);
        $header = str($component->html())->between('wire:key="column-header-0"', '</th>');
        expect((string) $header)->toContain('wire:ignore.self', 'id="column-options-0"', 'wire:model.live="columns.0.type"')
            ->and((string) $header)->toContain('gap-0.5', '!justify-start', '!pl-0');
    }
});

test('sampled column values suggest numeric types without changing identifiers or mixed columns', function () {
    [$executor, , , $input] = standardizationScenario(bytes: "id,count,amount,note,mixed,empty\n0007,12,12.50,paid,15,\n0008,,2.75,unpaid,unknown,\n0009,-3,-1.25,,18,\n");

    Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id)
        ->assertSet('columns.0.type', 'text')
        ->assertSet('columns.1.type', 'integer')
        ->assertSet('columns.2.type', 'decimal')
        ->assertSet('columns.3.type', 'text')
        ->assertSet('columns.4.type', 'text')
        ->assertSet('columns.5.type', 'text')
        ->set('columns.1.type', 'text')
        ->assertSet('columns.1.type', 'text');
});

test('the output preview casts values to the selected type and uses two decimal places by default', function () {
    [$executor, , , $input] = standardizationScenario(bytes: "id,count,amount\n0007,003,12.345\n");
    $component = Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id)
        ->assertSet('columns.0.type', 'text')
        ->assertSet('columns.1.type', 'text')
        ->assertSet('columns.2.type', 'decimal')
        ->assertSet('columns.2.scale', 2);

    expect($component->instance()->outputPreview['rows'][0]['data'])
        ->toBe(['Id' => '0007', 'Count' => '003', 'Amount' => '12.35']);
    $component->assertSee('Rounded sample values')
        ->set('columns.1.type', 'integer')
        ->assertSee('3');
    expect($component->instance()->outputPreview['rows'][0]['data']['Count'])->toBe('3');

    $component->set('columns.2.type', 'text')->assertDontSee('Rounded sample values');
    expect($component->instance()->outputPreview['rows'][0]['data']['Amount'])->toBe('12.345');

    $component->set('columns.2.type', 'integer')->assertSee('Preview has validation findings');
    expect($component->instance()->outputPreview['rows'][0]['source_states']['Amount'])->toBe('invalid');

    $component->set('columns.2.type', 'decimal')->set('columns.2.scale', 3)
        ->assertDontSee('Rounded sample values');
    expect($component->instance()->outputPreview['rows'][0]['data']['Amount'])->toBe('12.345');
});

test('the output preview reflects included columns, edited names, and selected conversions', function () {
    [$executor, , , $input] = standardizationScenario(bytes: "id,amount,note\n 0007 ,12.50,unused\n 0008 ,unknown,unused\n");
    $component = Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id)
        ->set('columns.0.name', 'Identifier')
        ->set('columns.0.trim', true)
        ->set('columns.1.name', 'Amount')
        ->set('columns.1.type', 'decimal')
        ->set('columns.2.selected', false)
        ->assertSee('Standardize and preview')
        ->assertSet('columns.0.name', 'Identifier')
        ->assertSee('12.50')
        ->assertSee('Invalid');

    $html = $component->html();
    $preview = substr($html, strpos($html, 'Proposed standardization output'));
    expect($component->instance()->outputPreview['rows'][0]['data'])->toHaveKeys(['Identifier', 'Amount']);
    expect($preview)->toContain('0007', '12.50', 'Invalid', 'Excluded')
        ->not->toContain('unused');
    $component->set('columns.1.type', 'text')
        ->assertDontSee('invalid or missing value')
        ->assertSee('unknown');
    $component->set('columns.0.selected', false)->set('columns.1.selected', false)
        ->assertSee('No columns selected')
        ->assertSee('Include column 1 in output')
        ->set('columns.0.selected', true)
        ->assertSee('0007');
});

test('xlsx year columns with numeric cells preview and run as text without false missing-value findings', function () {
    $path = tempnam('/tmp/opencode', 'standardization-year-').'.xlsx';
    try {
        $writer = SimpleExcelWriter::create($path)->noHeaderRow();
        $writer->addRow(['Category', '2010']);
        $writer->addRow(['Debt', 42.5]);
        $writer->addRow(['Service', 0]);
        $writer->close();
        $bytes = file_get_contents($path);
    } finally {
        @unlink($path);
    }

    [$executor, , , $input] = standardizationScenario('XLSX', $bytes);
    $sample = app(StandardizationService::class)->inspect($executor, $input->id);
    expect($sample['records'][0]['values'][1])->toBeFloat();

    Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id)
        ->assertSet('columns.1.name', '2010')
        ->assertSet('columns.1.type', 'decimal')
        ->assertSee('Proposed standardization output')
        ->assertDontSee('column 2010 has an invalid or missing value.');

    $run = app(StandardizationService::class)->start($executor, $input->id, [
        ...standardizationOptions(),
        'columns' => [
            ['position' => 1, 'name' => 'Category', 'meaning' => 'Category', 'type' => 'text'],
            ['position' => 2, 'name' => '2010', 'meaning' => '2010', 'type' => 'text', 'required' => true],
        ],
    ]);
    app(StandardizationService::class)->process($run->id);
    expect($run->fresh()->status)->toBe('SUCCEEDED')
        ->and($run->fresh()->output[0]['data']['2010'])->toBe('42.5')
        ->and($run->fresh()->output[1]['data']['2010'])->toBe('0');
});

test('selecting decimal casts spreadsheet year values to the declared scale in preview and execution', function () {
    $path = tempnam('/tmp/opencode', 'standardization-decimal-').'.xlsx';
    try {
        $writer = SimpleExcelWriter::create($path)->noHeaderRow();
        $writer->addRow(['Category', '2010']);
        $writer->addRow(['Debt', 42.125]);
        $writer->addRow(['Service', -1.235]);
        $writer->close();
        $bytes = file_get_contents($path);
    } finally {
        @unlink($path);
    }

    [$executor, , , $input] = standardizationScenario('XLSX', $bytes);
    $component = Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id)
        ->assertSet('columns.1.type', 'decimal')
        ->assertSet('columns.1.scale', 2)
        ->assertSee('42.13')
        ->assertSee('Rounded sample values')
        ->assertDontSee('column 2010 has an invalid or missing value.');

    $decimalColumn = str($component->html())->between('wire:key="column-header-1"', '</th>');
    expect((string) $decimalColumn)->toContain('id="scale-1"', 'Options for column 2', 'popover="auto"');

    $component->set('columns.1.scale', 3)
        ->assertSee('42.125')
        ->assertDontSee('Rounded sample values')
        ->set('columns.1.scale', 2)->assertSee('42.13');

    $component->call('execute')->assertHasNoErrors();
    $run = BuiltInPipelineRun::query()->sole();
    app(StandardizationService::class)->process($run->id);
    expect($run->fresh()->status)->toBe('SUCCEEDED')
        ->and($run->fresh()->output[0]['data']['2010'])->toBe('42.13')
        ->and($run->fresh()->output[1]['data']['2010'])->toBe('-1.24')
        ->and($run->fresh()->statistics['rounded_cells'])->toBe(2);
    $review = ExchangeAdmissionReview::query()->sole();
    $this->actingAs($executor)->get(route('exchange.reviews.show', $review))
        ->assertSuccessful()->assertSee('Decimal values rounded')->assertSee('2 values were rounded half up');
});

test('the run form gives valid output names to ordinary spreadsheet headers and normalizes a typed series title', function () {
    [$executor, , , $input] = standardizationScenario(bytes: "id,2024 Amount (ETB),funding source,funding source,\n0007,12.50,10,20,note\n");

    Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id)
        ->assertSet('columns.0.name', 'Id')
        ->assertSet('columns.1.name', '2024 Amount (Etb)')
        ->assertSet('columns.2.name', 'Funding Source')
        ->assertSet('columns.3.name', 'Funding Source_2')
        ->assertSet('columns.4.name', 'column_5')
        ->set('targetSeries', 'Budget Tables 2024')
        ->call('execute')
        ->assertHasNoErrors();

    $run = BuiltInPipelineRun::query()->sole();
    expect($run->configuration['target_series'])->toBe('budget-tables-2024')
        ->and(array_column($run->configuration['columns'], 'name'))
        ->toBe(['Id', '2024 Amount (Etb)', 'Funding Source', 'Funding Source_2', 'column_5']);
});

test('duplicate edited output names are reported next to their original columns even when others were excluded', function () {
    [$executor, , , $input] = standardizationScenario(bytes: "id,amount,note\n0007,12.50,valid\n");

    Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id)
        ->set('columns.1.selected', false)
        ->set('columns.2.name', 'Id')
        ->call('execute')
        ->assertHasErrors('columns.2.name')
        ->assertSee('Each selected output column needs a different name.')
        ->assertDontSee('The columns.1.name field format is invalid.');

    expect(BuiltInPipelineRun::count())->toBe(0);
});

test('title case output names remain unchanged in the run warehouse metadata and csv export', function () {
    [$executor, $reviewer, , $input] = standardizationScenario();

    Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id)
        ->set('columns.0.name', 'Funding Source')
        ->set('columns.1.name', 'Reported Amount (ETB)')
        ->call('execute')
        ->assertHasNoErrors();

    $run = BuiltInPipelineRun::query()->sole();
    expect(array_column($run->configuration['columns'], 'name'))->toBe(['Funding Source', 'Reported Amount (ETB)']);
    app(StandardizationService::class)->process($run->id);
    expect($run->fresh()->status)->toBe('SUCCEEDED')
        ->and($run->fresh()->output[0]['data'])->toBe([
            'Funding Source' => '0007', 'Reported Amount (ETB)' => '12.50',
        ]);

    $exchange = app(ExchangeDatasetService::class);
    $review = $exchange->reviews($reviewer)->sole();
    $exchange->decide($reviewer, $review, 'APPROVED', 'Title case columns verified.');
    $dataset = ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->sole();
    expect(array_column($dataset->metadata['fields'], 'name'))->toBe(['Funding Source', 'Reported Amount (ETB)']);
    $this->actingAs($reviewer)->get(route('exchange.datasets.export', $dataset))
        ->assertSuccessful()->assertDownload('warehouse-dataset-'.$dataset->id.'.csv')
        ->assertStreamedContent("\"Funding Source\",\"Reported Amount (ETB)\"\n0007,12.50\n");
    $this->actingAs($executor)->get(route('exchange.datasets.show', $dataset))
        ->assertSuccessful()->assertSee('Funding Source')->assertSee('View relationships')->assertDontSee('Record relationship');
    $this->get(route('exchange.datasets.relationships.index', $dataset))->assertSuccessful()->assertSee('No relationships');
    Livewire::actingAs($executor)->test('pages::exchange.datasets.relationships.create', ['dataset' => $dataset->id])
        ->set('leftField', 'Funding Source')->set('relatedDatasetId', $dataset->id)
        ->set('rightField', 'Reported Amount (ETB)')->set('relationshipDescription', 'Links the source to its amount.')
        ->call('save')->assertHasNoErrors()->assertRedirect(route('exchange.datasets.relationships.index', $dataset));
    $this->get(route('exchange.datasets.relationships.index', $dataset))
        ->assertSee('Links the source to its amount.');
});

test('unsafe output headers are rejected before a run is queued', function (string $name) {
    [$executor, , , $input] = standardizationScenario();
    $options = standardizationOptions();
    $options['columns'][0]['name'] = $name;

    expect(fn () => app(StandardizationService::class)->start($executor, $input->id, $options))
        ->toThrow(ValidationException::class);
    expect(BuiltInPipelineRun::count())->toBe(0);
})->with(['=HYPERLINK("https://example.org")', "Funding\nSource"]);

test('a missing review schema stops a run before it can fail in the background', function () {
    [$executor, , , $input] = standardizationScenario();
    Schema::shouldReceive('hasColumn')
        ->once()->with('exchange_admission_reviews', 'built_in_pipeline_run_id')->andReturn(false);

    expect(fn () => app(StandardizationService::class)->start($executor, $input->id, standardizationOptions()))
        ->toThrow(ValidationException::class, 'warehouse review database update is pending');
    Queue::assertNotPushed(StandardizeDataset::class);
    expect(BuiltInPipelineRun::count())->toBe(0);
});

test('failed run screens explain the failure without exposing raw infrastructure exception details', function () {
    [$executor, , , $input] = standardizationScenario();
    $run = app(StandardizationService::class)->start($executor, $input->id, standardizationOptions());
    $standardizer = Mockery::mock(TabularStandardizer::class);
    $standardizer->shouldReceive('preview')->once()
        ->andThrow(new RuntimeException('SQLSTATE[HY000]: password=not-for-display'));
    app()->instance(TabularStandardizer::class, $standardizer);
    app(StandardizationService::class)->process($run->id);

    expect($run->fresh()->status)->toBe('FAILED')
        ->and(json_encode($run->fresh()->findings))->not->toContain('not-for-display');
    Livewire::actingAs($executor)->test('pages::processing.tabular.show', ['run' => $run->id])
        ->assertSee('Run failed')
        ->assertDontSee('Correct the input or options')
        ->assertDontSee('not-for-display');
});
