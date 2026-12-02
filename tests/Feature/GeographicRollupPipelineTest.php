<?php

use App\Models\ExchangeAdmissionReview;
use App\Models\Geography;
use App\Models\ProcessingWorkflow;
use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

test('geographic roll-up appears next to tabular preparation and has its own start and run pages', function () {
    $user = User::factory()->administrator()->create();

    $this->actingAs($user)->get(route('processing.pipelines.index'))
        ->assertSuccessful()->assertSee('Tabular dataset preparation')
        ->assertSee('Choose a pipeline')->assertSee('CSV, XLS, or XLSX lake version')
        ->assertSee('Table for warehouse review')->assertSee('View tabular pipeline')
        ->assertSee(route('processing.tabular.index'))
        ->assertSee('Geographic roll-up')->assertSee(route('processing.geography.index'))
        ->assertSee('Geographic outputs for warehouse review')->assertSee('View geographic pipeline')
        ->assertSee('HAPT handoff')->assertSee('View HAPT pipeline')
        ->assertSee('Nothing is sent to HAPT automatically.')
        ->assertSee(route('processing.hapt.index'))
        ->assertDontSee('Provider register preparation')
        ->assertSee('Advanced processing workflows')
        ->assertDontSee('Workflows &amp; runs', false);
    expect(Route::has('processing.pipelines.create'))->toBeFalse()
        ->and(Route::has('processing.pipelines.runs.show'))->toBeFalse();
    $this->get(route('processing.workflows.index'))->assertSuccessful();
    $this->get(route('processing.geography.index'))->assertSuccessful()
        ->assertSee('Start a roll-up')->assertSee('No geographic roll-up runs');
    $this->get(route('processing.geography.start'))->assertSuccessful()
        ->assertSee('Output geography levels')->assertSee('No geographic roll-up recipes');
    $this->actingAs(User::factory()->create())->get(route('processing.pipelines.index'))
        ->assertSuccessful()->assertDontSee('Advanced processing workflows')
        ->assertDontSee('Workflows &amp; runs', false);
});

test('the geographic pipeline configures multiple levels and runs a selected lake version without touching the tabular pipeline', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $contributor = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach($contributor);
    $national = Geography::query()->where('code', 'national')->firstOrFail();
    $region = Geography::factory()->create(['code' => 'et01', 'level' => 'region', 'parent_id' => $national->id]);
    $woreda = Geography::factory()->create(['code' => 'et0101', 'level' => 'woreda', 'parent_id' => $region->id]);
    $version = app(WarehouseCollectionService::class)->collect($contributor,
        ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'],
        UploadedFile::fake()->createWithContent('budget.csv', "place_code,year,amount\n{$woreda->code},2024,12.50"));
    $contracts = [];
    foreach (['national', 'region'] as $level) {
        $contracts['totals_'.$level] = ['dataset_key' => 'budget-'.$level, 'name' => 'Budget by '.$level, 'coverage' => '2024',
            'requires_review' => true, 'fields' => [
                ['name' => 'geography', 'type' => 'string', 'meaning' => 'Geography code at '.$level.' level'],
                ['name' => 'year', 'type' => 'string', 'meaning' => 'Calendar year'],
                ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget amount'],
            ]];
    }
    Livewire::actingAs($manager)->test('pages::processing.geography.start')
        ->set('name', 'Budget by geography')->set('geographyField', 'place_code')->set('groupBy', 'year')
        ->set('levels', ['national', 'region'])->set('exchangeContract', json_encode($contracts))
        ->call('configure')->assertHasNoErrors()->assertSee('Recipe saved');
    $workflow = ProcessingWorkflow::query()->sole();
    expect($workflow->outputs)->toBe(['totals_national', 'totals_region']);

    Livewire::actingAs($contributor)->test('pages::processing.geography.start')
        ->call('configure')->assertForbidden();
    Livewire::actingAs($contributor)->test('pages::processing.geography.start')
        ->assertDontSee('Configure a roll-up recipe')->assertSee('Budget by geography')
        ->set('workflowId', $workflow->id)->set('versionId', $version->id)
        ->assertSee('Ready for processing.')
        ->call('execute')->assertRedirect(route('processing.geography.show', 1));

    $this->actingAs($contributor)->get(route('processing.geography.index'))
        ->assertSuccessful()->assertSee('Run #1');
    $this->get(route('processing.geography.show', 1))->assertSuccessful()
        ->assertSee('totals_national')->assertSee('totals_region')
        ->assertSee('Pending admission review')->assertSee('12.5');
    expect(ExchangeAdmissionReview::query()->pluck('output_name')->sort()->values()->all())->toBe(['totals_national', 'totals_region'])
        ->and(Storage::disk(config('filesystems.default'))->get($version->file_path))->toContain('place_code,year,amount');
    $this->actingAs($manager)->get(route('processing.geography.show', 1))->assertSuccessful();
});
