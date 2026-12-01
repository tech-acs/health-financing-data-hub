<?php

use App\Jobs\StandardizeDataset;
use App\Models\BuiltInPipelineRun;
use App\Models\ExchangeAdmissionReview;
use App\Models\ExchangeDataset;
use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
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
    if ($format === 'XLSX') {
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

test('csv and xlsx runs create exact review candidates and only independent approval admits them', function (string $format) {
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
})->with(['CSV', 'XLSX']);

test('pending candidate appears to its owner in the warehouse but not in the admitted catalogue', function () {
    [$executor, $reviewer, $grant, $input] = standardizationScenario();
    $service = app(StandardizationService::class);
    $run = $service->start($executor, $input->id, standardizationOptions());
    $service->process($run->id);
    $review = ExchangeAdmissionReview::query()->sole();

    $this->actingAs($executor)->get(route('exchange.datasets.index'))
        ->assertSuccessful()->assertSee('Your candidates awaiting independent review')
        ->assertSee('Run #'.$run->id)->assertSee(route('processing.tabular.show', $run))
        ->assertSee('No admitted datasets')->assertDontSee(route('exchange.reviews.show', $review));
    $this->actingAs($executor)->get(route('processing.tabular.show', $run))
        ->assertSee('You cannot approve your own run')
        ->assertSee('Admission reviews')
        ->assertDontSee('wire:submit.prevent');
    $this->actingAs($reviewer)->get(route('exchange.reviews.show', $review))->assertSuccessful();
    $this->actingAs($reviewer)->get(route('exchange.datasets.index'))->assertDontSee('Your candidates awaiting independent review');
    $grant->update(['operations' => ['staging', 'access']]);
    $this->actingAs($executor)->get(route('exchange.datasets.index'))
        ->assertDontSee('Your candidates awaiting independent review')->assertDontSee('Run #'.$run->id);
    expect(ExchangeDataset::count())->toBe(0);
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

test('the run form gives valid output names to ordinary spreadsheet headers and normalizes a typed series title', function () {
    [$executor, , , $input] = standardizationScenario(bytes: "id,2024 Amount (ETB),Amount (ETB),Amount (ETB),\n0007,12.50,10,20,note\n");

    Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id)
        ->assertSet('columns.1.name', 'column_2024_amount_etb')
        ->assertSet('columns.2.name', 'amount_etb')
        ->assertSet('columns.3.name', 'amount_etb_2')
        ->assertSet('columns.4.name', 'column_5')
        ->set('columns.1.name', '2024 Amount (ETB)')
        ->set('targetSeries', 'Budget Tables 2024')
        ->call('execute')
        ->assertHasNoErrors();

    $run = BuiltInPipelineRun::query()->sole();
    expect($run->configuration['target_series'])->toBe('budget-tables-2024')
        ->and(array_column($run->configuration['columns'], 'name'))
        ->toBe(['id', '2024 Amount (ETB)', 'amount_etb', 'amount_etb_2', 'column_5']);
});

test('duplicate edited output names are reported next to their original columns even when others were excluded', function () {
    [$executor, , , $input] = standardizationScenario(bytes: "id,amount,note\n0007,12.50,valid\n");

    Livewire::actingAs($executor)->test('pages::processing.tabular.start')
        ->set('versionId', $input->id)
        ->set('columns.1.selected', false)
        ->set('columns.2.name', 'id')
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
        ->assertSuccessful()->assertStreamedContent("\"Funding Source\",\"Reported Amount (ETB)\"\n0007,12.50\n");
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
    $standardizer->shouldReceive('standardize')->once()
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
