<?php

namespace App\Services;

use App\Enums\SimulatorRunStatus;
use App\Jobs\ProcessSimulatorRun;
use App\Models\SimulatorResult;
use App\Models\SimulatorRun;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SimulatorRunService
{
    public function __construct(private readonly ReleaseOutputService $outputs) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function submit(User $user, array $attributes): SimulatorRun
    {
        Gate::forUser($user)->authorize('create', SimulatorRun::class);
        $validated = validator($attributes, [
            'baseline_package_id' => ['required', 'integer'],
            'selected_cells' => ['required', 'array', 'min:1'],
            'selected_cells.*' => ['required', 'string', 'max:255'],
            'external_inputs' => ['required', 'array'],
            'parameters' => ['required', 'array'],
            'model_version' => ['required', 'string', 'max:100'],
            'calibration_version' => ['required', 'string', 'max:100'],
            'horizon' => ['required', 'string', 'max:100'],
            'contract_version' => ['required', 'string', 'max:100'],
            'environment' => ['required', 'string', 'max:255'],
        ])->validate();

        $package = StatisticalReleasePackage::query()
            ->whereKey($validated['baseline_package_id'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'APPROVED')
            ->where('is_current', true)
            ->first();

        if ($package === null) {
            throw ValidationException::withMessages(['baseline_package_id' => 'Select an approved current Ethiopia release package.']);
        }
        if (! $this->outputs->canPresent($package)) {
            throw ValidationException::withMessages(['baseline_package_id' => 'The selected release is unavailable pending source authorization review.']);
        }

        $includedCodes = collect($package->included_outputs ?? [])->pluck('code')->filter()->values();
        if (collect($validated['selected_cells'])->diff($includedCodes)->isNotEmpty()) {
            throw ValidationException::withMessages(['selected_cells' => 'Every selected cell must belong to the baseline package.']);
        }

        $bundle = [
            'country_code' => config('health_financing.instance.country_code'),
            'baseline_package_id' => $package->package_id,
            'baseline_version' => $package->version,
            'baseline_manifest' => $package->dependency_manifest,
            'selected_cells' => array_values($validated['selected_cells']),
            'external_inputs' => $validated['external_inputs'],
            'parameters' => $validated['parameters'],
            'model_version' => $validated['model_version'],
            'calibration_version' => $validated['calibration_version'],
            'horizon' => $validated['horizon'],
            'contract_version' => $validated['contract_version'],
            'environment' => $validated['environment'],
        ];

        $fingerprint = hash('sha256', json_encode($this->canonicalize($bundle), JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($user, $package, $bundle, $fingerprint): SimulatorRun {
            $run = SimulatorRun::create([
                'run_id' => (string) Str::uuid(),
                'country_code' => $bundle['country_code'],
                'statistical_release_package_id' => $package->id,
                'baseline_package_id' => $bundle['baseline_package_id'],
                'baseline_version' => $bundle['baseline_version'],
                'baseline_manifest' => $bundle['baseline_manifest'],
                'selected_cells' => $bundle['selected_cells'],
                'external_inputs' => $bundle['external_inputs'],
                'parameters' => $bundle['parameters'],
                'model_version' => $bundle['model_version'],
                'calibration_version' => $bundle['calibration_version'],
                'horizon' => $bundle['horizon'],
                'contract_version' => $bundle['contract_version'],
                'environment' => $bundle['environment'],
                'bundle_fingerprint' => $fingerprint,
                'status' => SimulatorRunStatus::Queued,
                'submitted_by_user_id' => $user->id,
            ]);

            ProcessSimulatorRun::dispatch($run->id)->afterCommit();

            return $run;
        });
    }

    public function cancel(User $user, SimulatorRun $run): SimulatorRun
    {
        Gate::forUser($user)->authorize('cancel', $run);
        $updated = SimulatorRun::query()->whereKey($run->id)->whereIn('status', [SimulatorRunStatus::Queued->value, SimulatorRunStatus::Running->value])->update([
            'status' => SimulatorRunStatus::Cancelled,
            'cancelled_at' => now(),
            'completed_at' => now(),
        ]);

        if ($updated === 0) {
            throw ValidationException::withMessages(['run' => 'The run is no longer available for cancellation.']);
        }

        return $run->refresh();
    }

    /** @return array<int, StatisticalReleasePackage> */
    public function availableBaselines(User $user): array
    {
        Gate::forUser($user)->authorize('viewAny', SimulatorRun::class);

        return StatisticalReleasePackage::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'APPROVED')
            ->where('is_current', true)
            ->latest()
            ->limit(50)
            ->get()->filter(fn (StatisticalReleasePackage $package): bool => $this->outputs->canPresent($package))
            ->all();
    }

    /** @return array<int, SimulatorRun> */
    public function runs(User $user): array
    {
        Gate::forUser($user)->authorize('viewAny', SimulatorRun::class);

        return SimulatorRun::query()
            ->with(['package', 'result'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(! $user->hasRole('administrator'), fn ($query) => $query->whereBelongsTo($user, 'submitter'))
            ->latest()
            ->limit(100)
            ->get()->map(fn (SimulatorRun $run): SimulatorRun => $this->redactRestrictedRun($run))
            ->all();
    }

    public function paginateRuns(User $user, string $search = '', string $status = 'all'): LengthAwarePaginator
    {
        Gate::forUser($user)->authorize('viewAny', SimulatorRun::class);

        return SimulatorRun::query()
            ->with(['package', 'result'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(! $user->hasRole('administrator'), fn ($query) => $query->whereBelongsTo($user, 'submitter'))
            ->when(trim($search) !== '', function ($query) use ($search): void {
                $term = '%'.trim($search).'%';
                $query->where(function ($query) use ($term): void {
                    $query->where('run_id', 'like', $term)
                        ->orWhere('baseline_version', 'like', $term)
                        ->orWhere('model_version', 'like', $term);
                });
            })
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->latest()
            ->paginate(15)->through(fn (SimulatorRun $run): SimulatorRun => $this->redactRestrictedRun($run));
    }

    /** @return array<string, int> */
    public function runStatusCounts(User $user, string $search = ''): array
    {
        Gate::forUser($user)->authorize('viewAny', SimulatorRun::class);

        $query = SimulatorRun::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(! $user->hasRole('administrator'), fn ($query) => $query->whereBelongsTo($user, 'submitter'))
            ->when(trim($search) !== '', function ($query) use ($search): void {
                $term = '%'.trim($search).'%';
                $query->where(function ($query) use ($term): void {
                    $query->where('run_id', 'like', $term)
                        ->orWhere('baseline_version', 'like', $term)
                        ->orWhere('model_version', 'like', $term);
                });
            });

        $counts = $query->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');

        return ['all' => (int) $counts->sum(), ...collect(SimulatorRunStatus::cases())->mapWithKeys(fn (SimulatorRunStatus $status): array => [$status->value => (int) ($counts[$status->value] ?? 0)])->all()];
    }

    /** @return array<int, SimulatorResult> */
    public function results(User $user): array
    {
        Gate::forUser($user)->authorize('viewResults', SimulatorRun::class);

        return SimulatorResult::query()
            ->with('run.package')
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(! $user->hasRole('administrator'), fn ($query) => $query->whereHas('run', fn ($query) => $query->whereBelongsTo($user, 'submitter')))
            ->latest()
            ->limit(100)
            ->get()->filter(function (SimulatorResult $result): bool {
                $run = $result->getRelationValue('run');
                $package = $run instanceof SimulatorRun ? $run->getRelationValue('package') : null;

                return $package instanceof StatisticalReleasePackage && $this->outputs->canPresent($package);
            })
            ->all();
    }

    private function redactRestrictedRun(SimulatorRun $run): SimulatorRun
    {
        $package = $run->getRelationValue('package');
        if (! $package instanceof StatisticalReleasePackage || ! $this->outputs->canPresent($package)) {
            $run->setRelation('result', null);
            $run->setRelation('package', null);
            $run->setAttribute('baseline_manifest', []);
            $run->setAttribute('selected_cells', []);
            $run->setAttribute('external_inputs', []);
        }

        return $run;
    }

    /** @param array<string, mixed> $value @return array<string, mixed> */
    private function canonicalize(array $value): array
    {
        ksort($value);
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }

        return $value;
    }
}
