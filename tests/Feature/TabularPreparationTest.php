<?php

use App\Jobs\PrepareTabularDataset;
use App\Models\BuiltInPipelineRun;
use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\Processing\TabularPreparationService;
use App\Services\SourceAuthorizationGrantService;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    config(['tabular' => require base_path('config/tabular.php')]);
});

function tabularScenario(string $bytes = "id,name\n0007,Clinic\n", bool $review = false, bool $governed = false): array
{
    Storage::fake('local');
    Queue::fake();
    $actor = User::factory()->create();
    $actor->assignRole('administrator');
    $lake = app(WarehouseCollectionService::class);
    $file = UploadedFile::fake()->createWithContent('table.csv', $bytes);
    $grant = null;
    if ($governed) {
        $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse', 'export']]);
        $grant->authorizedUsers()->attach($actor);
        $input = $lake->collect($actor, ['grant_id' => $grant->id, 'series_name' => 'Tables', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], $file);
    } else {
        $input = $lake->collectOriginal($actor, ['source_name' => 'Source', 'series_name' => 'Tables', 'coverage' => '2026'], $file);
    }
    $service = app(TabularPreparationService::class);
    $settings = [
        'name' => 'Text table', 'target_series' => 'text-table', 'description' => 'Identifiers and names',
        'expected_headers' => ['id', 'name'], 'coverage' => null, 'requires_review' => $review,
        'fields' => [
            ['position' => 1, 'name' => 'identifier', 'meaning' => 'Identifier', 'required' => true],
            ['position' => 2, 'name' => 'label', 'meaning' => 'Name', 'required' => false],
        ],
    ];
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, $settings));

    return [$actor, $input, $revision, $service, $grant];
}

test('a manager makes an immutable series scoped text preparation revision available', function () {
    Storage::fake('local');
    $manager = User::factory()->create();
    $manager->assignRole('administrator');
    $version = app(WarehouseCollectionService::class)->collectOriginal($manager, [
        'source_name' => 'Source', 'series_name' => 'Facilities', 'coverage' => '2026',
    ], UploadedFile::fake()->createWithContent('table.csv', "id,name\n0007,Clinic\n"));
    $service = app(TabularPreparationService::class);
    $draft = $service->saveDraft($manager, $version->id, [
        'name' => 'Facilities', 'target_series' => 'facilities', 'description' => 'Facility identifiers',
        'expected_headers' => ['id', 'name'], 'coverage' => null, 'requires_review' => false,
        'fields' => [
            ['position' => 2, 'name' => 'label', 'meaning' => 'Facility name', 'required' => true],
            ['position' => 1, 'name' => 'identifier', 'meaning' => 'Facility identifier', 'required' => true],
        ],
    ]);
    $revision = $service->makeAvailable($manager, $draft);

    expect($revision->status)->toBe('AVAILABLE')
        ->and($revision->configuration['fields'][0]['name'])->toBe('label')
        ->and(fn () => $revision->update(['name' => 'Changed']))->toThrow(LogicException::class);

    $preview = $service->preview($manager, $version->id, $revision);
    expect($preview['sample_only'])->toBeTrue()
        ->and($preview['findings'])->toBe([])
        ->and($preview['rows'][0]['data'])->toBe(['label' => 'Clinic', 'identifier' => '0007'])
        ->and($preview['rows'][0]['lineage']['record'])->toBe(2);

    Queue::fake();
    $run = $service->execute($manager, $version->id, $revision);
    expect($run->status)->toBe('QUEUED');
    Queue::assertPushed(PrepareTabularDataset::class);
    (new PrepareTabularDataset($run->id))->handle($service);
    $run = $service->view($manager, $run);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->output[0]['data'])->toBe(['label' => 'Clinic', 'identifier' => '0007']);
    $dataset = app(ExchangeDatasetService::class)->admitBuiltIn($manager, $run);
    expect($dataset->records)->toBe($run->output)
        ->and($dataset->is_current)->toBeFalse()
        ->and(app(ExchangeDatasetService::class)->admitBuiltIn($manager, $run)->id)->toBe($dataset->id);
    expect(app(ExchangeDatasetService::class)->preview($manager, $dataset)[0]['data']['identifier'])->toBe('0007');
});

test('invalid text tables fail completely without changing originals', function (string $bytes, string $code) {
    [$actor, $input, $revision, $service] = tabularScenario($bytes);
    $run = $service->execute($actor, $input->id, $revision);
    (new PrepareTabularDataset($run->id))->handle($service);
    $run = $service->view($actor, $run);
    expect($run->status)->toBe('FAILED')->and($run->output)->toBe([])
        ->and(array_column($run->findings, 'code'))->toContain($code)
        ->and(Storage::disk($input->storageDisk())->get($input->file_path))->toBe($bytes)
        ->and(fn () => app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run))->toThrow(ValidationException::class);
})->with([
    'required' => ["id,name\n,Missing\n", 'required'],
    'unterminated' => ["id,name\n7,\"unclosed\n", 'quoting'],
    'bare quote' => ["id,name\n7,a\"b\n", 'quoting'],
    'trailing quote content' => ["id,name\n7,\"a\"b\n", 'quoting'],
    'encoding' => ["id,name\n7,\xFF\n", 'encoding'],
    'width' => ["id,name\n7,Name,Extra\n", 'width'],
    'header drift' => ["code,name\n7,Name\n", 'headers'],
    'empty' => ["id,name\n", 'empty_output'],
]);

test('preview is bounded and does not validate later records', function () {
    [$actor, $input, $revision, $service] = tabularScenario("id,name\n".str_repeat("0007,Clinic\n", 100).",Missing\n");
    $preview = $service->preview($actor, $input->id, $revision);
    expect($preview['rows'])->toHaveCount(100)->and($preview['scan_complete'])->toBeFalse()->and($preview['bound_reached'])->toBeTrue();
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    expect($service->view($actor, $run)->status)->toBe('FAILED');
});

test('resource limits block rather than truncate candidates', function (string $limit, int $value, string $code) {
    [$actor, $input, $revision, $service] = tabularScenario();
    config(["tabular.limits.{$limit}" => $value]);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    expect($run->fresh()->status)->toBe('FAILED')->and($run->fresh()->output)->toBe([])
        ->and(array_column($run->fresh()->findings, 'code'))->toContain($code);
})->with([
    ['bytes', 10, 'byte_limit'], ['records', 0, 'record_limit'], ['columns', 1, 'column_limit'],
    ['cell_bytes', 3, 'cell_limit'], ['record_bytes', 5, 'record_limit'], ['selected_columns', 1, 'selected_column_limit'],
    ['memory_bytes', 1, 'memory_limit'],
]);

test('cancelled expired and interrupted jobs cannot create late output', function (string $action) {
    [$actor, $input, $revision, $service] = tabularScenario();
    $run = $service->execute($actor, $input->id, $revision);
    if ($action === 'cancel') {
        $service->cancel($actor, $run);
    } elseif ($action === 'timeout') {
        $this->travel(6)->minutes();
    } else {
        BuiltInPipelineRun::query()->whereKey($run->id)->update(['status' => 'RUNNING']);
        (new PrepareTabularDataset($run->id))->failed(new RuntimeException('Worker was interrupted'));
    }
    $service->process($run->id);
    $service->process($run->id);
    expect($run->fresh()->status)->toBe(match ($action) {
        'cancel' => 'CANCELLED', 'timeout' => 'TIMED_OUT', default => 'FAILED'
    })
        ->and($run->fresh()->output)->toBe([]);
})->with(['cancel', 'timeout', 'interruption']);

test('duplicate delivery does not cancel a worker that already claimed its run', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $run = $service->execute($actor, $input->id, $revision);
    BuiltInPipelineRun::query()->whereKey($run->id)->update(['status' => 'RUNNING']);
    $service->process($run->id);
    expect($run->fresh()->status)->toBe('RUNNING')->and($run->fresh()->output)->toBe([]);
});

test('malformed preview is incomplete rather than a validated empty source', function () {
    [$actor, $input, $revision, $service] = tabularScenario("id,name\n7,\"broken");
    $preview = $service->preview($actor, $input->id, $revision);
    expect($preview['scan_complete'])->toBeFalse()
        ->and(array_column($preview['findings'], 'code'))->toContain('quoting');
});

test('admission rechecks original bytes after a successful run', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    Storage::disk($input->storageDisk())->put($input->file_path, "id,name\n0007,Changed\n");
    expect(fn () => app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run))
        ->toThrow(ValidationException::class, 'checksum');
});

test('successful redelivery is idempotent and another logical run is explicit', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $run = $service->execute($actor, $input->id, $revision);
    expect(fn () => $service->execute($actor, $input->id, $revision))->toThrow(ValidationException::class);
    $service->process($run->id);
    $snapshot = $run->fresh()->toArray();
    $service->process($run->id);
    expect($run->fresh()->toArray())->toBe($snapshot);
    $next = $service->execute($actor, $input->id, $revision);
    expect($next->id)->not->toBe($run->id)->and($next->status)->toBe('QUEUED');
});

test('required review blocks admission and catalogue viewing is not admission authority', function () {
    [$actor, $input, $revision, $service] = tabularScenario(review: true);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    expect(fn () => app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run))->toThrow(ValidationException::class, 'Independent review');
    $actor->syncRoles(['exchange-analyst']);
    expect(fn () => app(ExchangeDatasetService::class)->admitBuiltIn($actor->fresh(), $run))->toThrow(HttpException::class);
});

test('private and cross-country callers cannot disclose or execute a prepared input', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $other = User::factory()->create();
    $other->assignRole('administrator');
    expect(fn () => $service->preview($other, $input->id, $revision))->toThrow(HttpException::class)
        ->and(fn () => $service->execute($other, $input->id, $revision))->toThrow(HttpException::class);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    expect(fn () => $service->view($other, $run))->toThrow(HttpException::class);
    $actor->update(['country_code' => 'KEN']);
    expect(fn () => $service->view($actor->fresh(), $run))->toThrow(HttpException::class);
});

test('queued work rechecks current operation authority and preserves no output on revocation', function () {
    [$actor, $input, $revision, $service, $grant] = tabularScenario(governed: true);
    $run = $service->execute($actor, $input->id, $revision);
    $grant->update(['operations' => ['access']]);
    $service->process($run->id);
    expect($run->fresh()->status)->toBe('FAILED')->and($run->fresh()->output)->toBe([]);
    expect(fn () => $service->view($actor, $run))->toThrow(AuthorizationException::class);
});

test('preparation reads the pinned originals disk even if the default disk changes', function () {
    Storage::fake('source-originals');
    Storage::fake('other-default');
    config(['filesystems.default' => 'source-originals']);
    $actor = User::factory()->create();
    $actor->assignRole('administrator');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach($actor);
    $original = "id,name\n0007,Correct\n";
    $input = app(WarehouseCollectionService::class)->collect($actor, [
        'grant_id' => $grant->id, 'series_name' => 'Tables', 'coverage' => '2024',
        'concept' => 'budget', 'period' => '2024', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('table.csv', $original));
    $service = app(TabularPreparationService::class);
    $revision = $service->makeAvailable($actor, $service->saveDraft($actor, $input->id, [
        'name' => 'Table', 'target_series' => 'table', 'description' => 'Text table',
        'expected_headers' => ['id', 'name'], 'coverage' => null, 'requires_review' => false,
        'fields' => [['position' => 1, 'name' => 'identifier', 'meaning' => 'ID', 'required' => true]],
    ]));
    config(['filesystems.default' => 'other-default']);
    Storage::disk('other-default')->put($input->file_path, "id,name\n9,Wrong\n");
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    expect($run->fresh()->status)->toBe('SUCCEEDED')
        ->and($run->fresh()->output[0]['data']['identifier'])->toBe('0007')
        ->and(Storage::disk('source-originals')->get($input->file_path))->toBe($original);
});

test('retention disposal includes candidates diagnostics and admitted values', function () {
    [$actor, $input, $revision, $service, $grant] = tabularScenario(governed: true);
    $grant->update(['operations' => [...$grant->operations, 'retention']]);
    $run = $service->execute($actor, $input->id, $revision);
    $service->process($run->id);
    $dataset = app(ExchangeDatasetService::class)->admitBuiltIn($actor, $run);
    $governance = app(SourceAuthorizationGrantService::class);
    $withdrawal = $governance->withdraw($actor, $grant, ['concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'operations' => ['retention']], 'Dispose of all retained source material.');
    expect($governance->impact($actor, $grant)['built_in_run'])->toContain($run->id);
    $governance->reviewRetention($actor, $withdrawal, 'purge', 'This single-input material is isolated.');
    expect($run->fresh()->output)->toBe([])->and($run->fresh()->findings)->toBe([])
        ->and($run->fresh()->configuration)->toBe([])->and($dataset->fresh()->records)->toBe([])
        ->and(Storage::disk($input->storageDisk())->exists($input->file_path))->toBeFalse()
        ->and($run->fresh()->input_checksum)->toBe($input->checksum);
});

test('manager and executor screens expose explicit configuration preview execution and admission actions', function () {
    [$actor, $input, $revision, $service] = tabularScenario();
    $this->actingAs($actor)->get(route('processing.tabular.index'))->assertSuccessful()->assertSee('Tabular dataset preparation');
    Livewire::test('pages::processing.tabular.start')
        ->set('versionId', $input->id)->set('revisionId', $revision->id)
        ->call('preview')->assertHasNoErrors()->assertSee('Sample only')->assertSee('0007')
        ->call('execute')->assertHasNoErrors();
    $run = BuiltInPipelineRun::query()->sole();
    $service->process($run->id);
    Livewire::test('pages::processing.tabular.show', ['run' => $run->id])
        ->assertSee('SUCCEEDED')->assertSee('0007')->call('admit')->assertHasNoErrors()->assertSee('Admitted');
    $this->get(route('processing.tabular.create'))->assertSuccessful()->assertSee('Expected source headers');
    $this->get(route('processing.tabular.edit', $revision))->assertSuccessful()->assertSee('Immutable available revision');
});
