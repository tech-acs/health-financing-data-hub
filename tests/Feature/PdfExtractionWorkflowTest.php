<?php

use App\Models\ExchangeAdmissionReview;
use App\Models\ExchangeDataset;
use App\Models\ProcessingRun;
use App\Models\ProcessingWorkflow;
use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\Processing\ProcessingWorkflowService;
use App\Services\Processing\TextPdfTableExtractor;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

function textPdfForExtraction(bool $includeText = true, bool $twoPages = false, bool $secondPageHeading = false, bool $twoTables = false): string
{
    $content = $includeText ? "BT /F1 12 Tf 72 750 Td (Code) Tj 180 0 Td (Amount) Tj ET\n"
        ."BT /F1 12 Tf 72 730 Td (North) Tj 180 0 Td (12.50) Tj ET\n"
        ."BT /F1 12 Tf 72 710 Td (South) Tj 180 0 Td (8.25) Tj ET\n" : '';
    if ($twoTables) {
        $content .= "BT /F1 12 Tf 72 680 Td (Other table) Tj ET\n"
            ."BT /F1 12 Tf 72 660 Td (Region) Tj 180 0 Td (Amount) Tj ET\n"
            ."BT /F1 12 Tf 72 640 Td (East) Tj 180 0 Td (7.00) Tj ET\n"
            ."BT /F1 12 Tf 72 620 Td (West) Tj 180 0 Td (3.50) Tj ET\n";
    }
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        $twoPages ? '<< /Type /Pages /Kids [3 0 R 6 0 R] /Count 2 >>' : '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>',
        '<< /Length '.strlen($content)." >>\nstream\n".$content.'endstream',
    ];
    if ($twoPages) {
        $second = ($secondPageHeading ? "BT /F1 12 Tf 72 770 Td (Report) Tj ET\n" : '')
            ."BT /F1 12 Tf 72 750 Td (Code) Tj 180 0 Td (Amount) Tj ET\n"
            ."BT /F1 12 Tf 72 730 Td (East) Tj 180 0 Td (7.00) Tj ET\n"
            ."BT /F1 12 Tf 72 710 Td (West) Tj 180 0 Td (3.50) Tj ET\n";
        $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 7 0 R >>';
        $objects[] = '<< /Length '.strlen($second)." >>\nstream\n".$second.'endstream';
    }
    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $index => $object) {
        $offsets[] = strlen($pdf);
        $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
    foreach (array_slice($offsets, 1) as $offset) {
        $pdf .= sprintf("%010d 00000 n \n", $offset);
    }

    return $pdf."trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
}

test('operators choose between detected PDF tables and the run pins the chosen source lines', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $actor = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2026'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse'],
    ]);
    $grant->authorizedUsers()->attach([$actor->id, $manager->id]);
    $version = app(WarehouseCollectionService::class)->collect($actor, [
        'grant_id' => $grant->id, 'series_name' => 'Two table report', 'coverage' => '2026',
        'concept' => 'budget', 'period' => '2026', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('report.pdf', textPdfForExtraction(twoTables: true)));
    $workflow = app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Reusable report table', 'inputs' => [['name' => 'source', 'default_version_id' => $version->id]],
        'steps' => [['type' => 'extract_pdf', 'input' => 'source', 'output' => 'table',
            'detection' => 'auto', 'columns' => ['region', 'amount']]],
        'outputs' => ['table'],
    ]);
    $extractor = app(TextPdfTableExtractor::class);
    expect($extractor->candidates($actor, $version, 1, 2))->toHaveCount(2);
    $component = Livewire::actingAs($actor)->test('pages::processing.workflows.start', ['workflow' => $workflow])
        ->set('pdfPage', 1)->call('inspectPdfTables')->assertSee('Table 1')->assertSee('Table 2')
        ->call('execute')->assertHasErrors();
    expect(ProcessingRun::count())->toBe(0);
    $component->set('pdfChoices.1', 1)->set('pdfSkipHeaders.1', true)
        ->call('execute')->assertHasNoErrors();
    $run = ProcessingRun::query()->sole();
    expect($run->status)->toBe('AWAITING_VERIFICATION')
        ->and($run->results['table'])->toHaveCount(2)
        ->and($run->results['table'][0]['data'])->toBe(['region' => 'East', 'amount' => '7.00'])
        ->and($run->results['table'][0]['lineage'][0]['payload_locator'])->toBe('pdf:page:1:line:6')
        ->and($workflow->fresh()->steps[0])->not->toHaveKey('page');
    $verified = app(ProcessingWorkflowService::class)->verifyPdfExtraction($actor, $run);
    expect($verified->status)->toBe('SUCCEEDED');
    expect(fn () => app(ProcessingWorkflowService::class)->execute($actor, $workflow, [], [
        'pdf_selection' => ['page' => 1, 'last_page' => 1, 'choices' => [1 => 99]],
    ]))->toThrow(ValidationException::class);
    expect(ProcessingRun::count())->toBe(1);
});

test('automatic PDF selection rejects missing pages and selection that was not inspected', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $actor = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2026'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation'],
    ]);
    $grant->authorizedUsers()->attach($actor);
    $version = app(WarehouseCollectionService::class)->collect($actor, [
        'grant_id' => $grant->id, 'series_name' => 'Report', 'coverage' => '2026',
        'concept' => 'budget', 'period' => '2026', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('report.pdf', textPdfForExtraction()));
    $workflow = app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Report table', 'inputs' => [['name' => 'source', 'default_version_id' => $version->id]],
        'steps' => [['type' => 'extract_pdf', 'input' => 'source', 'output' => 'table',
            'detection' => 'auto', 'columns' => ['region', 'amount']]],
        'outputs' => ['table'],
    ]);
    $processing = app(ProcessingWorkflowService::class);
    expect(fn () => $processing->execute($actor, $workflow, []))->toThrow(ValidationException::class);
    expect(fn () => $processing->execute($actor, $workflow, [], [
        'pdf_selection' => ['page' => 2, 'last_page' => 2, 'choices' => [2 => 0]],
    ]))->toThrow(ValidationException::class);
    Livewire::actingAs($actor)->test('pages::processing.workflows.start', ['workflow' => $workflow])
        ->set('pdfPage', 1)->call('execute')->assertHasErrors();
    expect(ProcessingRun::count())->toBe(0);
});

test('multiple explicitly selected PDF pages retain row locators and pause before continuation', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $actor = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2026'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse'],
    ]);
    $grant->authorizedUsers()->attach([$actor->id, $manager->id]);
    $version = app(WarehouseCollectionService::class)->collect($actor, [
        'grant_id' => $grant->id, 'series_name' => 'Two-page report', 'coverage' => '2026',
        'concept' => 'budget', 'period' => '2026', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('report.pdf', textPdfForExtraction(twoPages: true)));
    $previousPath = getenv('PATH');
    try {
        putenv('PATH=');
        expect(app(TextPdfTableExtractor::class)->pageLines($actor, $version, 2))->toContain('East'."\t".'7.00');
    } finally {
        putenv($previousPath === false ? 'PATH' : 'PATH='.$previousPath);
    }

    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('setupMode', 'extract_pdf')->set('name', 'Extract two pages')
        ->set('inputName', 'source')->set('defaultVersionId', $version->id)
        ->set('outputName', 'table')
        ->set('pdfColumns', 'region, amount')->call('configure')->assertHasNoErrors();
    $workflow = ProcessingWorkflow::query()->sole();
    expect($workflow->steps[0])->toMatchArray(['detection' => 'auto', 'columns' => ['region', 'amount']])
        ->and($workflow->steps[0])->not->toHaveKey('page');
    Livewire::actingAs($actor)->test('pages::processing.workflows.start', ['workflow' => $workflow])
        ->set('pdfPage', 1)->set('pdfLastPage', 2)->call('inspectPdfTables')
        ->assertSee('East')->set('pdfSkipHeaders.1', true)->set('pdfSkipHeaders.2', true)
        ->call('execute')->assertHasNoErrors();
    $processing = app(ProcessingWorkflowService::class);
    $run = ProcessingRun::query()->sole();
    expect($run->status)->toBe('AWAITING_VERIFICATION')
        ->and($run->results['table'])->toHaveCount(4)
        ->and($run->results['table'][2]['data'])->toBe(['region' => 'East', 'amount' => '7.00'])
        ->and($run->results['table'][2]['lineage'][0]['payload_locator'])->toBe('pdf:page:2:line:2')
        ->and(ExchangeAdmissionReview::count())->toBe(0);
    $this->actingAs($actor)->get(route('processing.runs.verify', $run))
        ->assertSuccessful()->assertSee('pdf:page:2:line:2');
    $run = $processing->verifyPdfExtraction($actor, $run);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->results['table'])->toHaveCount(4)
        ->and(ExchangeAdmissionReview::count())->toBe(0);
    $next = $processing->execute($actor, $workflow, [], ['pdf_selection' => [
        'page' => 2, 'last_page' => 2, 'choices' => [2 => 0], 'skip_headers' => [2 => true],
    ]]);
    expect($next->status)->toBe('AWAITING_VERIFICATION')
        ->and($next->results['table'])->toHaveCount(2)
        ->and($next->configuration['steps'][0]['page'])->toBe(2)
        ->and($workflow->fresh()->steps[0])->not->toHaveKey('page');
});

test('PDF page ranges cannot exceed the bounded extraction budget', function () {
    $manager = User::factory()->administrator()->create();
    $processing = app(ProcessingWorkflowService::class);
    $definition = [
        'name' => 'Too many pages', 'inputs' => [['name' => 'source']],
        'steps' => [['type' => 'extract_pdf', 'input' => 'source', 'output' => 'table',
            'page' => 1, 'last_page' => 11, 'first_line' => 2, 'last_line' => 3,
            'columns' => ['region', 'amount']]],
        'outputs' => ['table'],
    ];
    expect(fn () => $processing->configure($manager, $definition))->toThrow(ValidationException::class);
    $definition['steps'][0]['last_page'] = 2;
    $definition['steps'][0]['first_line'] = 1;
    $definition['steps'][0]['last_line'] = 101;
    expect(fn () => $processing->configure($manager, $definition))->toThrow(ValidationException::class);
    $definition['steps'][0]['last_page'] = 0;
    expect(fn () => $processing->configure($manager, $definition))->toThrow(ValidationException::class);
});

test('page-specific ranges extract offset tables without inventing PDF values', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $actor = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2026'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse'],
    ]);
    $grant->authorizedUsers()->attach([$actor->id, $manager->id]);
    $version = app(WarehouseCollectionService::class)->collect($actor, [
        'grant_id' => $grant->id, 'series_name' => 'Offset table report', 'coverage' => '2026',
        'concept' => 'budget', 'period' => '2026', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('report.pdf', textPdfForExtraction(twoPages: true, secondPageHeading: true)));

    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('setupMode', 'extract_pdf')->set('name', 'Extract offset tables')
        ->set('inputName', 'source')->set('defaultVersionId', $version->id)
        ->set('outputName', 'table')->set('pdfColumns', 'region, amount')
        ->call('configure')->assertHasNoErrors();
    $workflow = ProcessingWorkflow::query()->sole();
    expect($workflow->steps[0])->not->toHaveKey('page_lines');
    $processing = app(ProcessingWorkflowService::class);
    Livewire::actingAs($actor)->test('pages::processing.workflows.start', ['workflow' => $workflow])
        ->set('pdfPage', 1)->set('pdfLastPage', 2)->call('inspectPdfTables')
        ->assertSee('East')->set('pdfSkipHeaders.1', true)->set('pdfSkipHeaders.2', true)
        ->call('execute')->assertHasNoErrors();
    $run = ProcessingRun::query()->sole();
    expect($run->configuration['steps'][0]['page_lines'])->toBe([
        ['page' => 1, 'first_line' => 2, 'last_line' => 3],
        ['page' => 2, 'first_line' => 3, 'last_line' => 4],
    ]);
    expect($run->status)->toBe('AWAITING_VERIFICATION')
        ->and($run->results['table'])->toHaveCount(4)
        ->and($run->results['table'][2]['data'])->toBe(['region' => 'East', 'amount' => '7.00'])
        ->and($run->results['table'][2]['source_text'])->toContain('East')
        ->and($run->results['table'][2]['lineage'][0]['payload_locator'])->toBe('pdf:page:2:line:3');
    $this->actingAs($actor)->get(route('processing.runs.verify', $run))
        ->assertSuccessful()->assertSee('Page 2: lines 3–4');
    $run = $processing->verifyPdfExtraction($actor, $run);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->results['table'][2]['lineage'][0]['payload_locator'])->toBe('pdf:page:2:line:3');
});

test('PDF page overrides must be distinct, in range, and inside the total line budget', function () {
    $manager = User::factory()->administrator()->create();
    $processing = app(ProcessingWorkflowService::class);
    $definition = [
        'name' => 'Invalid page override', 'inputs' => [['name' => 'source']],
        'steps' => [['type' => 'extract_pdf', 'input' => 'source', 'output' => 'table',
            'page' => 1, 'last_page' => 2, 'first_line' => 2, 'last_line' => 3,
            'columns' => ['region', 'amount'], 'page_lines' => [
                ['page' => 2, 'first_line' => 3, 'last_line' => 4],
                ['page' => 2, 'first_line' => 5, 'last_line' => 6],
            ]]],
        'outputs' => ['table'],
    ];
    expect(fn () => $processing->configure($manager, $definition))->toThrow(ValidationException::class);
    $definition['steps'][0]['page_lines'] = [['page' => 3, 'first_line' => 3, 'last_line' => 4]];
    expect(fn () => $processing->configure($manager, $definition))->toThrow(ValidationException::class);
    $definition['steps'][0]['page_lines'] = [['page' => 2, 'first_line' => 1, 'last_line' => 200]];
    expect(fn () => $processing->configure($manager, $definition))->toThrow(ValidationException::class);
});

test('a preserved PDF becomes verified working rows before a custom workflow can continue', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $actor = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2026'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse'],
    ]);
    $grant->authorizedUsers()->attach([$actor->id, $manager->id]);
    $pdf = textPdfForExtraction();
    $version = app(WarehouseCollectionService::class)->collect($actor, [
        'grant_id' => $grant->id, 'series_name' => 'Annual report', 'coverage' => '2026',
        'concept' => 'budget', 'period' => '2026', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('report.pdf', $pdf));
    expect($version->format)->toBe('PDF')
        ->and($version->status)->toBe('PRESERVED')
        ->and(Storage::get($version->file_path))->toBe($pdf)
        ->and(app(WarehouseCollectionService::class)->previewSample($actor, $version)['reason'])->toContain('preserved as documents');
    $this->actingAs($actor)->get(route('warehouse.datasets.download', $version))
        ->assertSuccessful()->assertDownload('report.pdf');

    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('setupMode', 'extract_pdf')->assertSee('Output column names')->assertSee('report.pdf')
        ->set('name', 'Extract report table')->set('inputName', 'source')
        ->set('defaultVersionId', $version->id)->set('outputName', 'table')
        ->set('pdfColumns', 'region, amount')->call('configure')->assertHasNoErrors();
    $workflow = ProcessingWorkflow::query()->sole();
    $processing = app(ProcessingWorkflowService::class);
    Livewire::actingAs($actor)->test('pages::processing.workflows.start', ['workflow' => $workflow])
        ->set('pdfPage', 1)->call('inspectPdfTables')->assertSee('North')
        ->set('pdfSkipHeaders.1', true)->call('execute')->assertHasNoErrors();
    $run = ProcessingRun::query()->sole();
    expect($run->status)->toBe('AWAITING_VERIFICATION')
        ->and($run->results['table'])->toHaveCount(2)
        ->and($run->results['table'][0]['data'])->toBe(['region' => 'North', 'amount' => '12.50'])
        ->and($run->results['table'][0]['lineage'][0]['payload_locator'])->toBe('pdf:page:1:line:2')
        ->and(ExchangeAdmissionReview::count())->toBe(0);
    $this->actingAs($actor)->get(route('processing.runs.show', $run))->assertSuccessful()
        ->assertSee('Review extracted rows')->assertSee('Original PDF line');
    $this->actingAs($actor)->get(route('processing.runs.verify', $run))->assertSuccessful()
        ->assertSee('Verify rows and continue')->assertSee('pdf:page:1:line:2');
    Livewire::actingAs($actor)->test('pages::processing.workflows.verify', ['run' => $run->id])
        ->call('verify')->assertHasNoErrors()->assertRedirect(route('processing.runs.show', $run));
    expect($run->fresh()->status)->toBe('SUCCEEDED')
        ->and($run->fresh()->parameters['verification']['by_user_id'])->toBe($actor->id)
        ->and(ExchangeAdmissionReview::count())->toBe(0);
    expect(fn () => $processing->verifyPdfExtraction($actor, $run->fresh()))->toThrow(ValidationException::class);
});

test('PDF extraction refuses a selected range without data rows and never queues it', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $actor = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2026'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation'],
    ]);
    $grant->authorizedUsers()->attach($actor);
    $version = app(WarehouseCollectionService::class)->collect($actor, [
        'grant_id' => $grant->id, 'series_name' => 'Annual report', 'coverage' => '2026',
        'concept' => 'budget', 'period' => '2026', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('report.pdf', textPdfForExtraction()));
    $workflow = app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Wrong line', 'inputs' => [['name' => 'source', 'default_version_id' => $version->id]],
        'steps' => [['type' => 'extract_pdf', 'input' => 'source', 'output' => 'table',
            'page' => 1, 'first_line' => 10, 'last_line' => 11, 'columns' => ['region', 'amount']]],
        'outputs' => ['table'],
    ]);
    $run = app(ProcessingWorkflowService::class)->execute($actor, $workflow, []);
    expect($run->status)->toBe('FAILED')
        ->and(implode(' ', $run->findings['steps']))->toContain('No selectable text')
        ->and(ExchangeAdmissionReview::count())->toBe(0);
    expect(ProcessingRun::count())->toBe(1);
});

test('PDF extraction rejects pages without selectable text instead of running OCR', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $actor = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2026'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation'],
    ]);
    $grant->authorizedUsers()->attach($actor);
    $version = app(WarehouseCollectionService::class)->collect($actor, [
        'grant_id' => $grant->id, 'series_name' => 'Textless report', 'coverage' => '2026',
        'concept' => 'budget', 'period' => '2026', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('textless.pdf', textPdfForExtraction(false)));
    $workflow = app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Textless table', 'inputs' => [['name' => 'source', 'default_version_id' => $version->id]],
        'steps' => [['type' => 'extract_pdf', 'input' => 'source', 'output' => 'table',
            'page' => 1, 'first_line' => 1, 'last_line' => 2, 'columns' => ['region', 'amount']]],
        'outputs' => ['table'],
    ]);
    $run = app(ProcessingWorkflowService::class)->execute($actor, $workflow, []);
    expect($run->status)->toBe('FAILED')
        ->and(implode(' ', $run->findings['steps']))->toContain('OCR is not enabled')
        ->and(ExchangeAdmissionReview::count())->toBe(0);
});

test('verified PDF rows can pass a declared check before entering approver review', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $actor = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('approver');
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2026'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse'],
    ]);
    $grant->authorizedUsers()->attach([$actor->id, $reviewer->id]);
    $version = app(WarehouseCollectionService::class)->collect($actor, [
        'grant_id' => $grant->id, 'series_name' => 'Annual report', 'coverage' => '2026',
        'concept' => 'budget', 'period' => '2026', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('report.pdf', textPdfForExtraction()));
    $workflow = app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Reviewed PDF table', 'inputs' => [['name' => 'source', 'default_version_id' => $version->id]],
        'steps' => [
            ['type' => 'extract_pdf', 'input' => 'source', 'output' => 'candidate',
                'page' => 1, 'first_line' => 2, 'last_line' => 3, 'columns' => ['region', 'amount']],
            ['type' => 'check', 'input' => 'candidate', 'output' => 'checked',
                'required_fields' => ['amount'], 'severity' => 'blocking'],
        ], 'outputs' => ['checked'], 'exchange' => ['checked' => [
            'dataset_key' => 'pdf-table', 'name' => 'Verified PDF table', 'coverage' => '2026',
            'fields' => [
                ['name' => 'region', 'type' => 'string', 'meaning' => 'Region'],
                ['name' => 'amount', 'type' => 'string', 'meaning' => 'Amount as printed'],
            ],
        ]],
    ]);
    $processing = app(ProcessingWorkflowService::class);
    $run = $processing->execute($actor, $workflow, []);
    expect($run->status)->toBe('AWAITING_VERIFICATION')
        ->and($run->results)->not->toHaveKey('checked')
        ->and(ExchangeAdmissionReview::count())->toBe(0);
    expect(fn () => $processing->verifyPdfExtraction($reviewer, $run))->toThrow(HttpException::class);
    $this->actingAs($reviewer)->get(route('processing.runs.verify', $run))->assertForbidden();

    $run = $processing->verifyPdfExtraction($actor, $run);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->results['checked'])->toHaveCount(2)
        ->and($run->findings['checks'][0])->toContain('declared checks passed')
        ->and(ExchangeDataset::count())->toBe(0);
    $review = ExchangeAdmissionReview::query()->where('processing_run_id', $run->id)->sole();
    $this->actingAs($reviewer)->get(route('exchange.reviews.show', $review))
        ->assertSuccessful()->assertSee('pdf:page:1:line:2');
    app(ExchangeDatasetService::class)->decide($reviewer, $review, 'APPROVED', '');
    expect(ExchangeDataset::query()->sole()->records)->toHaveCount(2);
});

test('PDF collection preserves even unreadable originals while extraction and verification enforce eligibility', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $actor = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2026'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation'],
    ]);
    $grant->authorizedUsers()->attach($actor);
    $attributes = ['grant_id' => $grant->id, 'series_name' => 'Report', 'coverage' => '2026',
        'concept' => 'budget', 'period' => '2026', 'geography' => 'national'];
    $unreadable = app(WarehouseCollectionService::class)->collect($actor, [
        ...$attributes, 'series_name' => 'Unreadable report',
    ], UploadedFile::fake()->createWithContent('report.pdf', 'not a PDF'));
    expect(Storage::get($unreadable->file_path))->toBe('not a PDF');
    $version = app(WarehouseCollectionService::class)->collect($actor, $attributes,
        UploadedFile::fake()->createWithContent('report.pdf', textPdfForExtraction()));
    $workflow = app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Verify report', 'inputs' => [['name' => 'source', 'default_version_id' => $version->id]],
        'steps' => [['type' => 'extract_pdf', 'input' => 'source', 'output' => 'table',
            'page' => 1, 'first_line' => 2, 'last_line' => 3, 'columns' => ['region', 'amount']]],
        'outputs' => ['table'],
    ]);
    $processing = app(ProcessingWorkflowService::class);
    $invalidRun = $processing->execute($actor, $workflow, ['source' => $unreadable->id]);
    expect($invalidRun->status)->toBe('FAILED')
        ->and(ExchangeAdmissionReview::count())->toBe(0);
    $run = $processing->execute($actor, $workflow, []);
    expect($run->status)->toBe('AWAITING_VERIFICATION');
    $grant->update(['status' => 'REVOKED']);
    $run = $processing->verifyPdfExtraction($actor, $run);
    expect($run->status)->toBe('FAILED')
        ->and(ExchangeAdmissionReview::count())->toBe(0);
    $this->actingAs($actor)->get(route('processing.runs.show', $run))
        ->assertSuccessful()->assertDontSee('Verify rows and continue');
    $this->get(route('processing.runs.verify', $run))->assertForbidden();
});
