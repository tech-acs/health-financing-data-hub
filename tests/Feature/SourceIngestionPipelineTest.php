<?php

use App\Enums\SourceIngestionPipelineStatus;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceIngestionPipeline;
use App\Models\SourceIngestionPipelineStep;
use App\Models\User;
use App\Services\SourceIngestionPipelines\IngestionPipelineContext;
use App\Services\SourceIngestionPipelines\SourceIngestionPipelineRunner;
use App\Services\SourceIngestionPipelineService;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function pipelineGrant(User $administrator, string $status = 'ACTIVE'): SourceAuthorizationGrant
{
    return SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'status' => $status,
        'operations' => ['access', 'staging'],
        'evidence_reference' => 'PIPELINE-GRANT-001',
    ]);
}

test('an administrator can create a draft file pipeline attached to a grant', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $grant = pipelineGrant($administrator, 'DRAFT');

    $pipeline = app(SourceIngestionPipelineService::class)->create($administrator, [
        'source_authorization_grant_id' => $grant->id,
        'name' => 'IFMIS file pipeline',
        'description' => 'Parse the governed IFMIS export.',
        'version' => '1.0.0',
        'steps' => [[
            'adapter_key' => 'file_parser',
            'adapter_version' => '1.0.0',
            'configuration' => [],
        ]],
    ]);

    expect($pipeline->grant->is($grant))->toBeTrue()
        ->and($pipeline->status)->toBe(SourceIngestionPipelineStatus::Draft)
        ->and($pipeline->steps)->toHaveCount(1)
        ->and($pipeline->steps->first()->adapter_key)->toBe('file_parser');
});

test('an active pipeline can parse a CSV through Laravel Pipeline', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $grant = pipelineGrant($administrator);
    $pipeline = $grant->activeIngestionPipeline()->with('steps')->firstOrFail();

    $context = app(SourceIngestionPipelineRunner::class)->run($pipeline, new IngestionPipelineContext(
        actor: $administrator,
        payload: "concept,source_label,value,unit,period,geography,grain\ntotal_health_expenditure,IFMIS,125,ETB,2024,national,national_total",
        metadata: [
            'format' => 'CSV',
            'concepts' => ['total_health_expenditure'],
            'units' => 'ETB',
            'period' => '2024',
            'geography' => 'national',
            'grain' => 'national_total',
        ],
    ));

    expect($context->records)->toHaveCount(1)
        ->and($context->records[0]['value'])->toBe('125')
        ->and($context->manifest['pipeline_id'])->toBe($pipeline->pipeline_id);
});

test('a pipeline cannot be activated until its grant is active and staging is permitted', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $grant = pipelineGrant($administrator, 'DRAFT');
    $pipeline = SourceIngestionPipeline::factory()->create(['source_authorization_grant_id' => $grant->id, 'version' => '2.0.0']);
    SourceIngestionPipelineStep::create([
        'source_ingestion_pipeline_id' => $pipeline->id,
        'position' => 1,
        'adapter_key' => 'file_parser',
        'adapter_version' => '1.0.0',
        'configuration' => [],
    ]);

    expect(fn () => app(SourceIngestionPipelineService::class)->activate($administrator, $pipeline))
        ->toThrow(ValidationException::class);
});

test('reserved adapters cannot be activated in this release', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $grant = pipelineGrant($administrator);
    $pipeline = SourceIngestionPipeline::factory()->create(['source_authorization_grant_id' => $grant->id, 'version' => '2.0.0']);
    $pipeline->steps()->create([
        'position' => 1,
        'adapter_key' => 'aggregation',
        'adapter_version' => 'reserved',
        'configuration' => [],
    ]);

    expect(fn () => app(SourceIngestionPipelineService::class)->activate($administrator, $pipeline))
        ->toThrow(ValidationException::class);
});

test('pipeline administration is available in the system area', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    $this->actingAs($administrator)
        ->get(route('administration.ingestion-pipelines'))
        ->assertSuccessful()
        ->assertSee('Ingestion pipelines')
        ->assertSee('System')
        ->assertSee('File parser')
        ->assertSee('Aggregation');
});

test('the pipeline builder creates a draft from Livewire', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'status' => 'DRAFT',
    ]);

    Livewire::actingAs($administrator)
        ->test('pages::administration.ingestion-pipelines.index')
        ->set('sourceAuthorizationGrantId', $grant->id)
        ->set('name', 'IFMIS file pipeline')
        ->set('description', 'Initial file parser pipeline.')
        ->set('version', '1.0.0')
        ->call('createPipeline')
        ->assertHasNoErrors()
        ->assertSet('message', 'Pipeline draft created.');

    expect(SourceIngestionPipeline::query()->where('source_authorization_grant_id', $grant->id)->exists())->toBeTrue();
});
