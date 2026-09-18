<?php

namespace App\Services;

use App\Enums\ShaAccountStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\GhedExportProfile;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class GhedExportProfileService
{
    private const ALLOWED_EXTENSIONS = ['csv', 'xlsx'];

    private const ALLOWED_UNITS = ['COUNT', 'ETB', 'PERCENT', 'USD'];

    private const ALLOWED_SOURCES = ['FS', 'HF', 'HP', 'HC', 'TOTAL'];

    /** @param array<string, mixed> $attributes */
    public function register(User $administrator, UploadedFile $questionnaire, array $attributes): GhedExportProfile
    {
        Gate::forUser($administrator)->authorize('manage:ghed-export-profiles');
        $this->validateUpload($questionnaire);
        validator($attributes, ['name' => ['required', 'string', 'max:255'], 'version' => ['required', 'string', 'max:50'], 'source' => ['required', 'string', 'max:255'], 'edition' => ['required', 'string', 'max:50'], 'effective_from' => ['required', 'date'], 'effective_until' => ['required', 'date', 'after_or_equal:effective_from'], 'statistical_release_package_id' => ['required', 'integer', Rule::exists('statistical_release_packages', 'id')->where('country_code', config('health_financing.instance.country_code'))->where('status', StatisticalReleasePackageStatus::Approved->value)->where('is_current', true)], 'sha_account_id' => ['required', 'integer', Rule::exists('sha_accounts', 'id')->where('country_code', config('health_financing.instance.country_code'))->where('status', ShaAccountStatus::Approved->value)], 'required_cells' => ['required', 'array', 'min:1'], 'required_cells.*' => ['required', 'string', 'max:100'], 'mappings' => ['required', 'array']])->validate();
        $identity = 'ghed-questionnaires/'.Str::uuid().'.'.$questionnaire->getClientOriginalExtension();
        Storage::disk('local')->putFileAs('ghed-questionnaires', $questionnaire, basename($identity));

        return GhedExportProfile::create([...$attributes, 'profile_id' => (string) Str::uuid(), 'country_code' => config('health_financing.instance.country_code'), 'questionnaire_identity' => $identity, 'questionnaire_checksum' => hash_file('sha256', $questionnaire->getRealPath()), 'status' => 'DRAFT', 'created_by_user_id' => $administrator->id]);
    }

    public function createVersion(User $administrator, GhedExportProfile $profile, UploadedFile $questionnaire, array $attributes = []): GhedExportProfile
    {
        Gate::forUser($administrator)->authorize('manage:ghed-export-profiles');
        abort_unless($profile->country_code === config('health_financing.instance.country_code'), 404);

        return $this->register($administrator, $questionnaire, [...$profile->only(['name', 'source', 'edition', 'effective_from', 'effective_until', 'statistical_release_package_id', 'sha_account_id', 'required_cells', 'mappings']), ...$attributes, 'supersedes_id' => $profile->id]);
    }

    public function activate(User $administrator, GhedExportProfile $profile): void
    {
        Gate::forUser($administrator)->authorize('manage:ghed-export-profiles');
        abort_unless($profile->country_code === config('health_financing.instance.country_code'), 404);
        $errors = $this->validationErrors($profile);
        if ($errors !== []) {
            throw ValidationException::withMessages(['profile' => $errors]);
        }
        DB::transaction(function () use ($profile): void {
            GhedExportProfile::query()->where('country_code', $profile->country_code)->where('name', $profile->name)->where('id', '<>', $profile->id)->where('status', 'ACTIVE')->update(['status' => 'RETIRED']);
            $profile->update(['status' => 'ACTIVE', 'activated_at' => now()]);
        });
    }

    /** @return list<string> */
    public function validationErrors(GhedExportProfile $profile): array
    {
        $errors = [];
        $mappings = $profile->mappingDefinitions();
        $package = StatisticalReleasePackage::query()->where('country_code', config('health_financing.instance.country_code'))->where('status', StatisticalReleasePackageStatus::Approved)->where('is_current', true)->find($profile->statistical_release_package_id);
        if ($package === null) {
            $errors[] = 'The mapping must target an approved current release package from the configured country.';
        } elseif (! ReleasePackageItem::query()->where('statistical_release_package_id', $package->id)->where('output_type', 'sha_account')->whereIn('sha_account_id', ShaAccount::query()->where('status', ShaAccountStatus::Approved)->pluck('id'))->exists()) {
            $errors[] = 'The selected release has no eligible approved SHA output.';
        }
        $accountIds = $package?->items()->where('output_type', 'sha_account')->where('sha_account_id', $profile->sha_account_id)->pluck('sha_account_id')->all() ?? [];
        $targets = array_map(fn (array $mapping): string => (string) ($mapping['target'] ?? ''), $mappings);
        foreach ($profile->requiredCellDefinitions() as $cell) {
            if (! in_array($cell, $targets, true)) {
                $errors[] = "Missing mapping for questionnaire cell $cell.";
            }
        }
        foreach (array_count_values($targets) as $target => $count) {
            if ($target !== '' && $count > 1) {
                $errors[] = "Questionnaire cell $target has duplicate mappings.";
            }
        }
        foreach ($mappings as $mapping) {
            $target = (string) ($mapping['target'] ?? 'unknown');
            if (! in_array($mapping['source'] ?? null, self::ALLOWED_SOURCES, true)) {
                $errors[] = "Mapping $target uses an unsupported SHA source dimension.";
            }
            if (($mapping['source'] ?? null) !== 'TOTAL' && ! is_string($mapping['source_code'] ?? null)) {
                $errors[] = "Mapping $target must identify a released SHA dimension code.";
            } elseif (($mapping['source'] ?? null) !== 'TOTAL' && ! ShaAccountRow::query()->whereIn('sha_account_id', $accountIds)->whereHas('dimensions', function ($query) use ($mapping): void {
                $query->whereHas('classification', fn ($classificationQuery) => $classificationQuery->where('dimension', (string) $mapping['source']))
                    ->whereHas('code', fn ($codeQuery) => $codeQuery->where('code', (string) $mapping['source_code']));
            })->exists()) {
                $errors[] = "Mapping $target does not resolve to a dimension in the selected release.";
            }
            if (! in_array($mapping['unit'] ?? null, self::ALLOWED_UNITS, true)) {
                $errors[] = "Mapping $target uses unsupported unit ".($mapping['unit'] ?? 'unknown').'.';
            }
            if (! in_array($mapping['valuation'] ?? null, ['LOCAL', 'CONVERTED'], true)) {
                $errors[] = "Mapping $target uses unsupported valuation ".($mapping['valuation'] ?? 'unknown').'.';
            }
            $period = (string) ($mapping['period'] ?? '');
            if ($period !== '*' && ! $this->periodIsEffective($profile, $period)) {
                $errors[] = "Mapping $target uses period $period outside the effective period.";
            }
            if (($mapping['source'] ?? null) === 'TOTAL') {
                $components = is_array($mapping['components'] ?? null) ? $mapping['components'] : [];
                foreach ($components as $component) {
                    if (! in_array($component, $targets, true)) {
                        $errors[] = "Total $target references unresolved component $component.";
                    }
                }
            }
        }

        return array_values(array_unique($errors));
    }

    private function periodIsEffective(GhedExportProfile $profile, string $period): bool
    {
        if (! preg_match('/^\d{4}$/', $period)) {
            return false;
        }
        $year = (int) $period;

        return $year >= $profile->effectiveFromDate()->year && $year <= $profile->effectiveUntilDate()->year;
    }

    private function validateUpload(UploadedFile $questionnaire): void
    {
        $mimeTypes = ['csv' => ['text/csv', 'text/plain', 'application/csv'], 'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']];
        $extension = strtolower($questionnaire->getClientOriginalExtension());
        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true) || ! in_array($questionnaire->getMimeType(), $mimeTypes[$extension], true) || $questionnaire->getSize() > 10 * 1024 * 1024) {
            throw ValidationException::withMessages(['questionnaire' => 'Questionnaire must be a CSV or XLSX file no larger than 10 MB.']);
        }
    }
}
