<?php

namespace App\Services;

use App\Models\SdmxMappingProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SdmxMappingProfileService
{
    private const REQUIRED_DIMENSIONS = ['REF_AREA' => 'geography', 'INDICATOR' => 'code', 'TIME_PERIOD' => 'period'];

    private const SUPPORTED_FIELDS = ['code', 'period', 'geography', 'disease_code', 'unit', 'quality', 'value'];

    /** @param array<string, mixed> $attributes */
    public function create(User $administrator, array $attributes): SdmxMappingProfile
    {
        Gate::forUser($administrator)->authorize('manage sdmx mapping profiles');
        $mapping = $attributes['mapping'];
        $codelists = $attributes['codelists'] ?? [];
        $this->validateMapping($mapping, $codelists);

        return SdmxMappingProfile::create([...$attributes, 'country_code' => config('health_financing.instance.country_code'), 'profile_id' => (string) str()->uuid(), 'status' => 'DRAFT', 'created_by_user_id' => $administrator->id]);
    }

    public function activate(User $administrator, SdmxMappingProfile $profile): void
    {
        Gate::forUser($administrator)->authorize('manage sdmx mapping profiles');
        $this->validateMapping($profile->mappingDefinition(), $profile->codelistDefinitions());

        DB::transaction(function () use ($profile): void {
            SdmxMappingProfile::query()->where('country_code', $profile->country_code)->where('name', $profile->name)->where('id', '<>', $profile->id)->where('status', 'ACTIVE')->update(['status' => 'RETIRED']);
            $profile->update(['status' => 'ACTIVE', 'activated_at' => now()]);
        });
    }

    /** @param array<string, mixed> $mapping @param array<string, mixed> $codelists @return list<string> */
    public function validateMapping(array $mapping, array $codelists): array
    {
        $errors = [];
        $dimensions = $mapping['dimensions'] ?? [];
        foreach (self::REQUIRED_DIMENSIONS as $name => $field) {
            if (($dimensions[$name] ?? null) !== $field) {
                $errors["dimensions.$name"] = "The $name dimension must map to $field.";
            }
        }
        foreach ([...$dimensions, ...($mapping['attributes'] ?? [])] as $field) {
            if (! in_array($field, self::SUPPORTED_FIELDS, true)) {
                $errors[] = "The mapping field $field is not supported.";
            }
        }
        foreach ($codelists as $name => $values) {
            if (! is_array($values) || $values === [] || count($values) !== count(array_unique($values))) {
                $errors["codelists.$name"] = 'Codelists must contain one or more unique values.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [];
    }
}
