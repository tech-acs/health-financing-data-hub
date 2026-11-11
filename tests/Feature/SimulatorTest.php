<?php

use App\Contracts\SimulatorRunner;
use App\Enums\SimulatorRunStatus;
use App\Jobs\ProcessSimulatorRun;
use App\Models\SimulatorResult;
use App\Models\SimulatorRun;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\ReleaseOutputService;
use App\Services\SimulatorRunService;
use Database\Seeders\ApplicationRolesAndPermissionsSeeder;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

use function Pest\Laravel\mock;

function simulatorUser(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(['view:simulator', 'create:simulator-runs', 'cancel:simulator-runs', 'view:modeled-results']);

    return $user;
}

function currentSimulatorBaseline(array $attributes = []): StatisticalReleasePackage
{
    return StatisticalReleasePackage::factory()->create(array_merge([
        'status' => 'APPROVED',
        'is_current' => true,
        'included_outputs' => [['type' => 'derived_indicator', 'code' => 'CHE_TOTAL', 'version' => 'result-v1']],
        'dependency_manifest' => [['type' => 'sha_account', 'id' => 1, 'version' => 'sha-v1']],
    ], $attributes));
}

function simulatorAttributes(StatisticalReleasePackage $package): array
{
    return [
        'baseline_package_id' => $package->id,
        'selected_cells' => ['CHE_TOTAL'],
        'external_inputs' => [['key' => 'gdp', 'version' => 'reference-v1']],
        'parameters' => ['scenario' => 'baseline', 'unit' => 'ETB'],
        'model_version' => 'model-v1',
        'calibration_version' => 'calibration-v1',
        'horizon' => '2025-2030',
        'contract_version' => 'simulator-contract-v1',
        'environment' => 'testing',
    ];
}

test('an authorized user queues a run with an immutable release baseline', function () {
    Queue::fake();
    $user = simulatorUser();
    $package = currentSimulatorBaseline();

    $run = app(SimulatorRunService::class)->submit($user, simulatorAttributes($package));

    expect($run->status)->toBe(SimulatorRunStatus::Queued)
        ->and($run->baseline_package_id)->toBe($package->package_id)
        ->and($run->baseline_manifest)->toBe($package->dependency_manifest)
        ->and($run->bundle_fingerprint)->toHaveLength(64);
    expect($run->getRawOriginal('status'))->toBe(SimulatorRunStatus::Queued->value);
    Queue::assertPushed(ProcessSimulatorRun::class, fn (ProcessSimulatorRun $job): bool => $job->runId === $run->id);
});

test('simulator navigation is provided by the sidebar while status filters remain available', function () {
    $user = simulatorUser();

    $this->actingAs($user)
        ->get('/workspace/simulator/runs')
        ->assertSuccessful()
        ->assertDontSee('aria-label="Simulator views"', false)
        ->assertSee('aria-label="Simulator run status tabs"', false);
});

test('only an approved current Ethiopia package can be selected as a baseline', function () {
    $user = simulatorUser();
    $package = currentSimulatorBaseline(['status' => 'REVIEW', 'is_current' => false]);

    expect(fn () => app(SimulatorRunService::class)->submit($user, simulatorAttributes($package)))
        ->toThrow(ValidationException::class);
});

test('selected cells must belong to the pinned package', function () {
    $user = simulatorUser();
    $package = currentSimulatorBaseline();

    expect(fn () => app(SimulatorRunService::class)->submit($user, array_merge(simulatorAttributes($package), ['selected_cells' => ['NOT_IN_PACKAGE']])))
        ->toThrow(ValidationException::class);
});

test('a deterministic runner creates modeled results without touching observed release data', function () {
    Queue::fake();
    $user = simulatorUser();
    $package = currentSimulatorBaseline();
    $run = app(SimulatorRunService::class)->submit($user, simulatorAttributes($package));
    $runner = mock(SimulatorRunner::class);
    $runner->shouldReceive('run')->once()->andReturn([
        'result_version' => 'result-v1',
        'payload' => ['cells' => [['code' => 'CHE_TOTAL', 'value' => 123.45]]],
        'lineage' => ['bundle_fingerprint' => $run->bundle_fingerprint],
    ]);

    (new ProcessSimulatorRun($run->id))->handle($runner, app(ReleaseOutputService::class));

    expect($run->fresh()->status)->toBe(SimulatorRunStatus::Succeeded)
        ->and(SimulatorResult::query()->whereBelongsTo($run, 'run')->count())->toBe(1)
        ->and($run->fresh()->result->data_type)->toBe('MODELED')
        ->and($run->fresh()->result->value_type)->toBe('PROJECTED');
    expect(StatisticalReleasePackage::query()->findOrFail($package->id)->included_outputs)->toHaveCount(1);
});

test('the unavailable adapter records explicit incompatibility and no result', function () {
    Queue::fake();
    $user = simulatorUser();
    $package = currentSimulatorBaseline();
    $run = app(SimulatorRunService::class)->submit($user, simulatorAttributes($package));

    (new ProcessSimulatorRun($run->id))->handle(app(SimulatorRunner::class), app(ReleaseOutputService::class));

    expect($run->fresh()->status)->toBe(SimulatorRunStatus::Failed)
        ->and($run->fresh()->failure_code)->toBe('simulator_adapter_unavailable')
        ->and(SimulatorResult::query()->whereBelongsTo($run, 'run')->exists())->toBeFalse();
});

test('a queued run can be cancelled without running the adapter', function () {
    Queue::fake();
    $user = simulatorUser();
    $package = currentSimulatorBaseline();
    $run = app(SimulatorRunService::class)->submit($user, simulatorAttributes($package));

    app(SimulatorRunService::class)->cancel($user, $run);

    expect($run->fresh()->status)->toBe(SimulatorRunStatus::Cancelled);
});

test('a matching completed bundle reuses the prior modeled result', function () {
    Queue::fake();
    $user = simulatorUser();
    $package = currentSimulatorBaseline();
    $firstRun = app(SimulatorRunService::class)->submit($user, simulatorAttributes($package));
    $runner = mock(SimulatorRunner::class);
    $runner->shouldReceive('run')->once()->andReturn(['result_version' => 'result-v1', 'payload' => ['value' => 123], 'lineage' => []]);
    (new ProcessSimulatorRun($firstRun->id))->handle($runner, app(ReleaseOutputService::class));

    $secondRun = app(SimulatorRunService::class)->submit($user, simulatorAttributes($package));
    (new ProcessSimulatorRun($secondRun->id))->handle(mock(SimulatorRunner::class), app(ReleaseOutputService::class));

    expect($secondRun->fresh()->status)->toBe(SimulatorRunStatus::Succeeded)
        ->and($secondRun->fresh()->result->payload)->toBe($firstRun->fresh()->result->payload);
});

test('the simulator workspace is country and permission scoped', function () {
    $user = simulatorUser();

    $this->actingAs($user)
        ->get(route('workspace.simulator.index'))
        ->assertSuccessful()
        ->assertSee('Queuing run...')
        ->assertDontSee('Q U E U E D');

    $user->revokePermissionTo('view:simulator');

    $this->actingAs($user)->get(route('workspace.simulator.index'))->assertForbidden();
});

test('simulator runs filter and paginate through URL state', function () {
    $user = simulatorUser();
    $package = StatisticalReleasePackage::factory()->create();
    SimulatorRun::factory()
        ->count(16)
        ->sequence(fn (Sequence $sequence): array => [
            'submitted_by_user_id' => $user->id,
            'statistical_release_package_id' => $package->id,
            'baseline_version' => 'run-filter-'.$sequence->index,
            'status' => SimulatorRunStatus::Queued,
        ])
        ->create();

    Livewire::withQueryParams(['q' => 'run-filter', 'status' => 'QUEUED'])
        ->actingAs($user)
        ->test('pages::simulator.index')
        ->assertSet('search', 'run-filter')
        ->assertSet('statusFilter', 'QUEUED')
        ->set('view', 'runs')
        ->assertSee('Page 1 of 2');

    Livewire::actingAs($user)
        ->test('pages::simulator.index')
        ->assertSee('Advanced configuration');
});

test('users see only their own runs while administrators see all current-country runs', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);

    $user = simulatorUser();
    $otherUser = simulatorUser();
    $admin = User::factory()->create();
    $admin->assignRole('administrator');

    $package = currentSimulatorBaseline();
    $ownRun = SimulatorRun::factory()->create([
        'submitted_by_user_id' => $user->id,
        'statistical_release_package_id' => $package->id,
    ]);
    $otherRun = SimulatorRun::factory()->create([
        'submitted_by_user_id' => $otherUser->id,
        'statistical_release_package_id' => $package->id,
    ]);

    expect(collect(app(SimulatorRunService::class)->runs($user))->pluck('id')->all())
        ->toContain($ownRun->id)
        ->not->toContain($otherRun->id)
        ->and(collect(app(SimulatorRunService::class)->runs($admin))->pluck('id')->all())
        ->toContain($ownRun->id)
        ->toContain($otherRun->id);
});

test('administrators can cancel another users queued run', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);

    $owner = simulatorUser();
    $admin = User::factory()->create();
    $admin->assignRole('administrator');
    $package = currentSimulatorBaseline();
    $run = SimulatorRun::factory()->create([
        'submitted_by_user_id' => $owner->id,
        'statistical_release_package_id' => $package->id,
        'status' => SimulatorRunStatus::Queued,
    ]);

    app(SimulatorRunService::class)->cancel($admin, $run);

    expect($run->fresh()->status)->toBe(SimulatorRunStatus::Cancelled);
});
