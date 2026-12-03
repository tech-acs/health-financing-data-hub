<?php

use App\Models\ExchangeAdmissionPolicy;
use App\Models\ExchangeDataset;
use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\Processing\PassThroughService;
use App\Services\Warehouse\WarehouseCollectionService;
use Database\Seeders\IchaCodeListSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

function passThroughInput(string $csv): array
{
    Storage::fake('local');
    $actor = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'],
        'operations' => ['staging', 'access', 'transformation', 'reuse'],
    ]);
    $grant->authorizedUsers()->attach($actor->id);
    $input = app(WarehouseCollectionService::class)->collect($actor, [
        'grant_id' => $grant->id, 'series_name' => 'Classified test input', 'coverage' => '2024',
        'concept' => 'budget', 'period' => '2024', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('classified.csv', $csv));

    return [$actor, $grant, $input];
}

test('pass-through admits the original CSV values and names without a mapping or transformation', function () {
    $csv = file_get_contents(base_path('sample_data/synthetic-nha-report-ready.csv'));
    [$actor, , $input] = passThroughInput($csv);
    $run = app(PassThroughService::class)->run($actor, $input->id);

    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->statistics['transformed_rows'])->toBe(0)
        ->and($run->output)->toHaveCount(5);
    $dataset = ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->sole();
    expect(array_column($dataset->metadata['fields'], 'name'))->toBe(['period', 'geography', 'expenditure_type', 'value', 'currency', 'HC', 'HC_version', 'HF', 'HF_version'])
        ->and($dataset->records[0]['data']['HC'])->toBe('HC.1.1')
        ->and($dataset->records[0]['data']['value'])->toBe('100.00')
        ->and($dataset->records[4]['data']['HC'])->toBe('')
        ->and(Storage::disk($input->storageDisk())->get($input->file_path))->toBe($csv);

    $this->seed(IchaCodeListSeeder::class);
    $this->actingAs($actor)->get(route('applications.nha.report', ['dataset' => $dataset->id]))
        ->assertSuccessful()->assertSee('Inpatient curative care')->assertSee('200.00');
});

test('pass-through blocks malformed CSV without creating a warehouse version', function () {
    [$actor, , $input] = passThroughInput("period,value\n2024,12.00,extra\n");
    $run = app(PassThroughService::class)->run($actor, $input->id);

    expect($run->status)->toBe('FAILED')
        ->and($run->findings[0]['message'])->toContain('different number of fields')
        ->and(ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->exists())->toBeFalse();
});

test('pass-through refuses source checksum drift and independently reviewed series', function () {
    [$actor, , $input] = passThroughInput("code,value\nHC.1,12.00\n");
    Storage::disk($input->storageDisk())->put($input->file_path, "code,value\nHC.1,13.00\n");
    $drifted = app(PassThroughService::class)->run($actor, $input->id);
    expect($drifted->status)->toBe('FAILED')
        ->and($drifted->findings[0]['message'])->toContain('checksum');

    Storage::disk($input->storageDisk())->put($input->file_path, "code,value\nHC.1,12.00\n");
    ExchangeAdmissionPolicy::create([
        'country_code' => $actor->country_code, 'dataset_key' => 'pass-through-'.$input->id,
        'requires_review' => true, 'configured_by_user_id' => $actor->id,
    ]);
    $reviewed = app(PassThroughService::class)->run($actor, $input->id);
    expect($reviewed->status)->toBe('FAILED')
        ->and($reviewed->findings[0]['message'])->toContain('requires independent review')
        ->and(ExchangeDataset::query()->count())->toBe(0);
});

test('the separate pipeline explains no transformation and lists authorized inputs', function () {
    [$actor, , $input] = passThroughInput("code,value\nHC.1,12.00\n");

    Livewire::actingAs($actor)->test('pages::processing.pass-through.index')
        ->assertSee('No processing or transformation takes place')
        ->assertSee('does not rename columns')
        ->assertSee('Classified test input')
        ->set('versionId', $input->id)->call('execute')
        ->assertRedirect(route('processing.pass-through.show', ['run' => 1]));
});

test('pass-through rechecks source authorization and cannot be run by an unauthorized user', function () {
    [$actor, $grant, $input] = passThroughInput("code,value\nHC.1,12.00\n");
    $other = User::factory()->administrator()->create();

    Livewire::actingAs($other)->test('pages::processing.pass-through.index')
        ->set('versionId', $input->id)->call('execute')->assertForbidden();
    $grant->update(['operations' => ['access']]);
    Livewire::actingAs($actor)->test('pages::processing.pass-through.index')
        ->assertDontSee('Classified test input');
});
