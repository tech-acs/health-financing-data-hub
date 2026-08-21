<?php

namespace App\Services;

use App\Enums\SourceAuthorizationGrantStatus;
use App\Enums\SourceAuthorizationOperation;
use App\Enums\SourceIngestionPipelineStatus;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceIngestionPipeline;
use App\Models\User;
use App\Services\SourceIngestionPipelines\SourceIngestionAdapterRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SourceIngestionPipelineService
{
    public function __construct(private readonly SourceIngestionAdapterRegistry $registry) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $administrator, array $attributes): SourceIngestionPipeline
    {
        Gate::forUser($administrator)->authorize('create', SourceIngestionPipeline::class);
        $validated = $this->validateAttributes($attributes);
        $grant = SourceAuthorizationGrant::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($validated['source_authorization_grant_id']);

        return DB::transaction(function () use ($administrator, $grant, $validated): SourceIngestionPipeline {
            $pipeline = SourceIngestionPipeline::create([
                'pipeline_id' => (string) Str::uuid(),
                'source_authorization_grant_id' => $grant->id,
                'country_code' => $grant->country_code,
                'name' => $validated['name'],
                'description' => $validated['description'],
                'version' => $validated['version'],
                'status' => SourceIngestionPipelineStatus::Draft,
                'created_by_user_id' => $administrator->id,
            ]);
            $pipeline->steps()->createMany($this->stepAttributes($validated['steps']));

            return $pipeline->load('steps', 'grant');
        });
    }

    public function activate(User $administrator, SourceIngestionPipeline $pipeline): SourceIngestionPipeline
    {
        Gate::forUser($administrator)->authorize('update', $pipeline);
        $pipeline->loadMissing('grant', 'steps');
        $grant = $pipeline->grant;
        $operations = is_array($grant->operations) ? $grant->operations : [];

        if ($grant->status !== SourceAuthorizationGrantStatus::Active) {
            throw ValidationException::withMessages(['pipeline' => 'The attached source authorization grant must be active before the pipeline can be activated.']);
        }
        if (! in_array(SourceAuthorizationOperation::Staging->value, $operations, true)) {
            throw ValidationException::withMessages(['pipeline' => 'The attached source authorization grant must permit staging.']);
        }
        if ($pipeline->status !== SourceIngestionPipelineStatus::Draft) {
            throw ValidationException::withMessages(['pipeline' => 'Only draft pipelines can be activated.']);
        }
        foreach ($pipeline->steps as $step) {
            if (! $this->registry->isExecutable($step->adapter_key)) {
                throw ValidationException::withMessages(['pipeline' => "The adapter [{$step->adapter_key}] is not executable in this release."]);
            }
        }

        return DB::transaction(function () use ($administrator, $pipeline): SourceIngestionPipeline {
            SourceIngestionPipeline::query()
                ->where('source_authorization_grant_id', $pipeline->source_authorization_grant_id)
                ->where('status', SourceIngestionPipelineStatus::Active->value)
                ->update([
                    'status' => SourceIngestionPipelineStatus::Retired->value,
                    'retired_at' => now(),
                    'retirement_reason' => 'Superseded by pipeline version '.$pipeline->version.'.',
                ]);
            $pipeline->update([
                'status' => SourceIngestionPipelineStatus::Active,
                'activated_by_user_id' => $administrator->id,
                'activated_at' => now(),
            ]);

            return $pipeline->refresh();
        });
    }

    public function retire(User $administrator, SourceIngestionPipeline $pipeline, string $reason): SourceIngestionPipeline
    {
        Gate::forUser($administrator)->authorize('update', $pipeline);
        if ($pipeline->status !== SourceIngestionPipelineStatus::Active) {
            throw ValidationException::withMessages(['pipeline' => 'Only active pipelines can be retired.']);
        }

        $pipeline->update([
            'status' => SourceIngestionPipelineStatus::Retired,
            'retired_at' => now(),
            'retirement_reason' => $reason,
        ]);

        return $pipeline->refresh();
    }

    /** @return array<string, mixed> */
    private function validateAttributes(array $attributes): array
    {
        return Validator::make($attributes, [
            'source_authorization_grant_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'version' => ['required', 'string', 'max:50', 'regex:/^\\d+\\.\\d+\\.\\d+$/'],
            'steps' => ['required', 'array', 'min:1'],
            'steps.*.adapter_key' => ['required', 'string', Rule::in(array_keys($this->registry->descriptors()))],
            'steps.*.adapter_version' => ['required', 'string', 'max:50'],
            'steps.*.configuration' => ['nullable', 'array'],
        ])->validate();
    }

    /** @param array<int, array<string, mixed>> $steps */
    private function stepAttributes(array $steps): array
    {
        return collect($steps)->values()->map(fn (array $step, int $position): array => [
            'position' => $position + 1,
            'adapter_key' => $step['adapter_key'],
            'adapter_version' => $step['adapter_version'],
            'configuration' => $step['configuration'] ?? [],
        ])->all();
    }
}
