<?php

use App\Models\User;
use App\Services\Processing\BuiltInPipelineService;
use App\Services\Warehouse\WarehouseCollectionService;
use Database\Seeders\ApplicationRolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

test('a user explicitly prepares a pinned provider register and inspects the run', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $file = UploadedFile::fake()->createWithContent('register.csv', "facility_id,facility_name\n001,Clinic A\n");
    $version = app(WarehouseCollectionService::class)->collectOriginal($user, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], $file);

    $this->actingAs($user);
    Livewire::test('pages::processing.pipelines.index')
        ->set('versionId', $version->id)
        ->set('idColumn', 'facility_id')
        ->set('nameColumn', 'facility_name')
        ->call('execute')
        ->assertHasNoErrors()
        ->assertSee('SUCCEEDED')
        ->assertSee('Clinic A')
        ->assertSee('facility_id')
        ->assertSee($version->checksum);
});

test('unsuitable inputs and mappings produce retained processing findings', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $version = app(WarehouseCollectionService::class)->collectOriginal($user, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,other\n1,Clinic\n"));

    $this->actingAs($user);
    Livewire::test('pages::processing.pipelines.index')
        ->set('versionId', $version->id)
        ->set('idColumn', 'id')
        ->set('nameColumn', 'name')
        ->call('execute')
        ->assertHasNoErrors()
        ->assertSee('FAILED')
        ->assertSee('configured columns must exist');
});

test('lake originals and their runs remain private to the collector', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $owner = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $other = User::factory()->create(['country_code' => $owner->country_code]);
    $version = app(WarehouseCollectionService::class)->collectOriginal($owner, ['source_name' => 'Source', 'series_name' => 'Private providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    $run = app(BuiltInPipelineService::class)->execute($owner, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']);

    $this->get(route('processing.pipelines.index'))->assertRedirect();
    $this->actingAs($other)->get(route('processing.pipelines.index'))->assertDontSee('Private providers');
    $this->get(route('processing.pipelines.runs.show', $run->id))->assertForbidden();
    Livewire::test('pages::processing.pipelines.index')->set('versionId', $version->id)->set('idColumn', 'id')->set('nameColumn', 'name')->call('execute')->assertForbidden();
});

test('processing preserves each explicitly selected version and configuration', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $lake = app(WarehouseCollectionService::class);
    $pipeline = app(BuiltInPipelineService::class);
    $attributes = ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'];
    $first = $lake->collectOriginal($user, $attributes, UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Old clinic\n"));
    expect($pipeline->runs($user))->toHaveCount(0);
    $run = $pipeline->execute($user, 'provider-register', $first->id, ['id_column' => 'id', 'name_column' => 'name']);
    $second = $lake->collectOriginal($user, $attributes, UploadedFile::fake()->createWithContent('register.csv', "code,title\n2,New clinic\n"));
    expect($pipeline->runs($user))->toHaveCount(1);
    $newRun = $pipeline->execute($user, 'provider-register', $second->id, ['id_column' => 'code', 'name_column' => 'title']);

    expect($pipeline->view($user, $run->fresh())->output[0]['data']['provider_name'])->toBe('Old clinic')
        ->and($pipeline->view($user, $newRun)->output[0]['data']['provider_name'])->toBe('New clinic')
        ->and($run->configuration_version)->not->toBe($newRun->configuration_version);
});

test('processing records a failure if the preserved bytes no longer match the pinned checksum', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $version = app(WarehouseCollectionService::class)->collectOriginal($user, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    Storage::disk('local')->put($version->file_path, "id,name\n1,Changed\n");

    $run = app(BuiltInPipelineService::class)->execute($user, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']);
    expect($run->status)->toBe('FAILED')
        ->and($run->findings)->toContain('The original file checksum does not match the pinned version.')
        ->and($run->output)->toBeEmpty();
});

test('multiline fields retain logical source record numbers', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $version = app(WarehouseCollectionService::class)->collectOriginal($user, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,\"Clinic\nA\"\n2,Clinic B\n"));
    $run = app(BuiltInPipelineService::class)->execute($user, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']);

    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->output[1]['lineage']['record'])->toBe(2)
        ->and($run->output[1]['data']['provider_name'])->toBe('Clinic B');
});
