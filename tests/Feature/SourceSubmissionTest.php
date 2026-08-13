<?php

use App\Enums\SourceSubmissionChannel;
use App\Enums\SourceSubmissionStatus;
use App\Livewire\SourceSubmissionIntake;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceSubmission;
use App\Models\User;
use App\Services\SourceSubmissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function activeGrantFor(User $submitter): SourceAuthorizationGrant
{
    $administrator = User::factory()->instanceAdministrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'status' => 'ACTIVE',
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addYear(),
        'operations' => ['access', 'staging'],
        'concepts' => ['total_health_expenditure'],
        'periods' => ['2024'],
        'geographies' => ['national'],
    ]);
    $grant->authorizedUsers()->attach($submitter);

    return $grant;
}

function submissionAttributes(SourceAuthorizationGrant $grant, SourceSubmissionChannel $channel = SourceSubmissionChannel::File): array
{
    return [
        'channel' => $channel->value,
        'grant_id' => $grant->id,
        'publisher' => 'Ministry of Health',
        'source_name' => 'Ethiopia IFMIS health expenditure export',
        'source_system' => 'IFMIS',
        'concepts' => ['total_health_expenditure'],
        'period' => '2024',
        'period_type' => 'calendar_year',
        'geography' => 'national',
        'grain' => 'national_total',
        'format' => 'CSV',
        'units' => 'ETB',
        'currency_basis' => 'current_local_currency',
        'vintage' => '2024 release',
        'extracted_at' => '2025-01-15 12:00:00',
        'contact' => 'health-financing@example.test',
        'provenance_uri' => 'https://example.test/ifmis',
        'external_reference' => $channel === SourceSubmissionChannel::ExternalReference ? 'https://example.test/reference' : null,
    ];
}

test('an authorized submitter can stage a file with its metadata envelope', function () {
    Storage::fake(config('filesystems.default'));
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $file = UploadedFile::fake()->create('ifmis.csv', 10, 'text/csv');

    $submission = app(SourceSubmissionService::class)->create($submitter, submissionAttributes($grant), $file);

    expect($submission->status)->toBe(SourceSubmissionStatus::Staged)
        ->and($submission->channel)->toBe(SourceSubmissionChannel::File)
        ->and($submission->source_authorization_grant_id)->toBe($grant->id)
        ->and($submission->submitted_by_user_id)->toBe($submitter->id)
        ->and($submission->checksum)->toHaveLength(64)
        ->and($submission->original_filename)->toBe('ifmis.csv');

    Storage::disk(config('filesystems.default'))->assertExists($submission->file_path);
});

test('an authorized submitter can stage an external reference and manual fallback', function () {
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $service = app(SourceSubmissionService::class);

    $reference = $service->create($submitter, submissionAttributes($grant, SourceSubmissionChannel::ExternalReference));
    $manual = $service->create($submitter, submissionAttributes($grant, SourceSubmissionChannel::ManualFallback));

    expect($reference->channel)->toBe(SourceSubmissionChannel::ExternalReference)
        ->and($reference->external_reference)->toBe('https://example.test/reference')
        ->and($reference->file_path)->toBeNull()
        ->and($reference->checksum)->toHaveLength(64)
        ->and($manual->channel)->toBe(SourceSubmissionChannel::ManualFallback)
        ->and($manual->external_reference)->toBeNull()
        ->and($manual->checksum)->toHaveLength(64);
});

test('source submission requires the metadata envelope before authorization or storage', function () {
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $attributes = submissionAttributes($grant);
    unset($attributes['publisher']);

    expect(fn () => app(SourceSubmissionService::class)->create($submitter, $attributes, UploadedFile::fake()->create('source.csv', 2, 'text/csv')))
        ->toThrow(ValidationException::class);

    expect(SourceSubmission::query()->count())->toBe(0);
});

test('source submission requires an active staging authorization grant', function () {
    $submitter = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'REVOKED',
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addYear(),
    ]);

    expect(fn () => app(SourceSubmissionService::class)->create($submitter, submissionAttributes($grant), UploadedFile::fake()->create('source.csv', 2, 'text/csv')))
        ->toThrow(AuthorizationException::class);

    expect(SourceSubmission::query()->count())->toBe(0);
});

test('submitters see their own intake records and administrators see the Ethiopia queue', function () {
    $submitter = User::factory()->create();
    $otherSubmitter = User::factory()->create();
    $firstGrant = activeGrantFor($submitter);
    $secondGrant = activeGrantFor($otherSubmitter);
    $service = app(SourceSubmissionService::class);

    $first = $service->create($submitter, submissionAttributes($firstGrant, SourceSubmissionChannel::ManualFallback));
    $second = $service->create($otherSubmitter, submissionAttributes($secondGrant, SourceSubmissionChannel::ManualFallback));

    $this->actingAs($submitter)
        ->get('/sources')
        ->assertSuccessful()
        ->assertSeeLivewire(SourceSubmissionIntake::class)
        ->assertSee($first->submission_id)
        ->assertDontSee($second->submission_id);

    $administrator = User::factory()->instanceAdministrator()->create();

    $this->actingAs($administrator)
        ->get('/sources')
        ->assertSuccessful()
        ->assertSee($first->submission_id)
        ->assertSee($second->submission_id);
});

test('the intake workspace can submit through Livewire', function () {
    Storage::fake(config('filesystems.default'));
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $attributes = submissionAttributes($grant);

    Livewire::actingAs($submitter)
        ->test(SourceSubmissionIntake::class)
        ->assertSet('view', 'index')
        ->call('create')
        ->assertSet('view', 'create')
        ->set('grantId', $grant->id)
        ->set('publisher', $attributes['publisher'])
        ->set('sourceName', $attributes['source_name'])
        ->set('sourceSystem', $attributes['source_system'])
        ->set('concepts', 'total_health_expenditure')
        ->set('period', $attributes['period'])
        ->set('geography', $attributes['geography'])
        ->set('grain', $attributes['grain'])
        ->set('format', $attributes['format'])
        ->set('units', $attributes['units'])
        ->set('currencyBasis', $attributes['currency_basis'])
        ->set('vintage', $attributes['vintage'])
        ->set('contact', $attributes['contact'])
        ->set('provenanceUri', $attributes['provenance_uri'])
        ->set('file', UploadedFile::fake()->create('livewire.csv', 2, 'text/csv'))
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('view', 'index')
        ->assertSet('successMessage', 'Source submitted and staged successfully.');

    expect(SourceSubmission::query()->where('source_name', $attributes['source_name'])->exists())->toBeTrue();
});

test('the intake workspace defaults to the index and opens the form explicitly', function () {
    $submitter = User::factory()->create();

    Livewire::actingAs($submitter)
        ->test(SourceSubmissionIntake::class)
        ->assertSet('view', 'index')
        ->assertSee('Intake workspace')
        ->assertDontSee('Source submission')
        ->call('create')
        ->assertSet('view', 'create')
        ->assertSee('Source submission')
        ->call('index')
        ->assertSet('view', 'index')
        ->assertSee('Intake workspace')
        ->assertDontSee('Source submission');
});

test('staged source submissions are immutable', function () {
    $submission = SourceSubmission::factory()->create();

    expect(fn () => $submission->update(['publisher' => 'Changed']))->toThrow(LogicException::class)
        ->and(fn () => $submission->delete())->toThrow(LogicException::class);
});
