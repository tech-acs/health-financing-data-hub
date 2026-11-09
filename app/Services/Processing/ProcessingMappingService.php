<?php

namespace App\Services\Processing;

use App\Models\ProcessingMapping;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ProcessingMappingService
{
    /** @param array<string, mixed> $definition */
    public function configure(User $actor, array $definition): ProcessingMapping
    {
        $this->authorizeManager($actor);
        $data = Validator::make($definition, [
            'name' => ['required', 'string', 'max:255'],
            'fields' => ['required', 'array', 'min:1', 'max:100'],
            'fields.*.source' => ['required', 'string', 'max:100'],
            'fields.*.target' => ['required', 'string', 'max:100'],
            'fields.*.required' => ['required', 'boolean'],
            'fields.*.replacements' => ['sometimes', 'array'],
            'fields.*.replacements.*' => ['string', 'max:500'],
            'fields.*.source_meaning' => ['sometimes', 'string', 'max:500'],
            'fields.*.target_meaning' => ['sometimes', 'string', 'max:500'],
            'fields.*.meaning_resolution' => ['sometimes', 'string', 'min:10', 'max:2000'],
        ])->validate();
        if (count(array_unique(array_column($data['fields'], 'target'))) !== count($data['fields'])) {
            throw ValidationException::withMessages(['fields' => 'Each mapped target field must be unique.']);
        }
        foreach ($data['fields'] as $field) {
            foreach (array_keys($field['replacements'] ?? []) as $value) {
                if (mb_strlen((string) $value) > 500) {
                    throw ValidationException::withMessages(['fields' => 'Replacement keys must be at most 500 characters.']);
                }
            }
        }

        return Cache::lock('processing-mapping-version:'.$actor->country_code.':'.hash('sha256', $data['name']), 10)->block(5, function () use ($actor, $data): ProcessingMapping {
            return DB::transaction(function () use ($actor, $data): ProcessingMapping {
                $previous = ProcessingMapping::query()->where('name', $data['name'])->max('version');

                return ProcessingMapping::create([...$data, 'version' => ($previous ?? 0) + 1,
                    'country_code' => $actor->country_code, 'created_by_user_id' => $actor->id]);
            });
        });
    }

    /** @return Collection<int, ProcessingMapping> */
    public function mappings(User $actor): Collection
    {
        $this->authorizeManager($actor);

        return ProcessingMapping::query()->latest('id')->get();
    }

    public function version(User $actor, int $id): ProcessingMapping
    {
        $this->authorizeManager($actor);

        return ProcessingMapping::findOrFail($id);
    }

    private function authorizeManager(User $actor): void
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code') && $actor->hasPermissionTo('manage:ingestion-pipelines'), 403);
    }
}
