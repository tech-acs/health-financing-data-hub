<?php

namespace App\Services;

use App\Enums\ShaAccountStatus;
use App\Enums\ShaReconciliationStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\GhedExportProfile;
use App\Models\GhedSubmissionPackage;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

class GhedSubmissionPackageService
{
    public function __construct(private readonly GhedExportProfileService $profiles) {}

    public function generate(User $administrator, ?int $profileId = null, ?int $releaseId = null): GhedSubmissionPackage
    {
        abort_unless($administrator->country_code === config('health_financing.instance.country_code'), 403, 'GHED exports are limited to the configured country.');
        Gate::forUser($administrator)->authorize('export ghed submissions');
        $profile = $this->activeProfile($profileId);
        $release = $this->eligibleRelease($profile, $releaseId);
        $errors = $this->validationErrors($profile, $release);
        if ($errors !== []) {
            throw ValidationException::withMessages(['ghed' => $errors]);
        }

        $packageId = (string) str()->uuid();
        $identity = 'ghed-submissions/'.$packageId.'.zip';
        try {
            $files = $this->files($profile, $release);
            $zipPath = tempnam(sys_get_temp_dir(), 'ghed-');
            $zip = new ZipArchive;
            if ($zipPath === false || $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('The GHED ZIP archive could not be opened.');
            }
            foreach ($files as $name => $contents) {
                if (! $zip->addFromString($name, $contents)) {
                    throw new \RuntimeException("The GHED archive entry {$name} could not be written.");
                }
                $zip->setMtimeName($name, 0);
            }
            $zip->close();
            $archiveContents = file_get_contents($zipPath);
            if ($archiveContents === false || ! Storage::disk('local')->put($identity, $archiveContents)) {
                throw new \RuntimeException('The GHED submission package could not be stored.');
            }
            $checksum = hash_file('sha256', $zipPath);
            unlink($zipPath);

            return GhedSubmissionPackage::create(['package_id' => $packageId, 'country_code' => $administrator->country_code, 'statistical_release_package_id' => $release->id, 'ghed_export_profile_id' => $profile->id, 'release_version' => $release->version, 'profile_version' => $profile->version, 'release_manifest' => $release->dependency_manifest, 'profile_snapshot' => $profile->only(['profile_id', 'name', 'version', 'source', 'edition', 'effective_from', 'effective_until', 'required_cells', 'mappings']), 'mapping_report' => json_decode($files['mapping-report.json'], true, 512, JSON_THROW_ON_ERROR), 'checksum' => $checksum, 'storage_identity' => $identity, 'status' => 'GENERATED', 'failure_reason' => null, 'created_by_user_id' => $administrator->id, 'generated_at' => now()]);
        } catch (\Throwable $exception) {
            if (isset($zipPath) && is_string($zipPath) && is_file($zipPath)) {
                unlink($zipPath);
            }
            Storage::disk('local')->delete($identity);

            return GhedSubmissionPackage::create(['package_id' => $packageId, 'country_code' => $administrator->country_code, 'statistical_release_package_id' => $release->id, 'ghed_export_profile_id' => $profile->id, 'release_version' => $release->version, 'profile_version' => $profile->version, 'release_manifest' => $release->dependency_manifest, 'profile_snapshot' => $profile->only(['profile_id', 'name', 'version']), 'mapping_report' => [], 'checksum' => null, 'storage_identity' => null, 'status' => 'FAILED', 'failure_reason' => 'GHED package generation failed safely.', 'created_by_user_id' => $administrator->id, 'generated_at' => null]);
        }
    }

    /** @return array<int, string> */
    public function validationErrors(GhedExportProfile $profile, ?StatisticalReleasePackage $release = null): array
    {
        $release ??= $this->eligibleRelease($profile, null);
        $errors = $this->profiles->validationErrors($profile);
        if ($profile->getRawOriginal('status') !== 'ACTIVE') {
            $errors[] = 'An active GHED profile is required.';
        }
        if ($release === null) {
            $errors[] = 'An approved current release compatible with the GHED profile is required.';

            return array_values(array_unique($errors));
        }
        $releaseItem = ReleasePackageItem::query()->where('statistical_release_package_id', $release->id)->where('output_type', 'sha_account')->where('sha_account_id', $profile->sha_account_id)->first();
        $account = ShaAccount::query()->find($profile->sha_account_id);
        if ($releaseItem === null || $account === null || $account->country_code !== config('health_financing.instance.country_code') || $account->getRawOriginal('status') !== ShaAccountStatus::Approved->value || $releaseItem->output_version !== $account->version) {
            $errors[] = 'The selected SHA account is not pinned to the selected release version.';
        }
        foreach ($release->reference_periods ?: [$release->reference_period] as $period) {
            if (! $this->periodIsEffective($profile, (string) $period)) {
                $errors[] = "The release period {$period} is outside the active GHED profile's effective period.";
            }
        }
        $releasePeriods = array_map('strval', $release->reference_periods ?: [$release->reference_period]);
        $mappedPeriods = collect($profile->mappingDefinitions())->groupBy('target')->map(fn ($mappings): array => $mappings->pluck('period')->map('strval')->all());
        foreach ($profile->requiredCellDefinitions() as $cell) {
            foreach ($releasePeriods as $period) {
                if (! in_array($period, $mappedPeriods->get($cell, []), true) && ! in_array('*', $mappedPeriods->get($cell, []), true)) {
                    $errors[] = "Mapping {$cell} does not provide a value for release period {$period}.";
                }
            }
        }
        if (count($release->reference_periods ?: [$release->reference_period]) > 1 && collect($profile->mappingDefinitions())->contains(fn (array $mapping): bool => ($mapping['period'] ?? '*') === '*')) {
            $errors[] = 'Wildcard mappings are not supported for releases with multiple reference periods; map each period explicitly.';
        }
        $quality = $release->getAttribute('quality_assessment');
        $balanceStatus = is_array($quality) ? ($quality['balance_status'] ?? $quality['status'] ?? null) : null;
        if (! is_array($quality) || ($quality['status'] ?? null) !== 'PASS' || str_contains(strtolower((string) $balanceStatus), 'fail')) {
            $errors[] = 'The selected release has not passed its balance and quality checks.';
        }
        if ($profile->questionnaire_identity === '' || ! Storage::disk('local')->exists($profile->questionnaire_identity) || hash_file('sha256', Storage::disk('local')->path($profile->questionnaire_identity)) !== $profile->questionnaire_checksum) {
            $errors[] = 'The active GHED questionnaire is missing or has failed its checksum check.';
        }
        $rows = ShaAccountRow::query()->with('account')->where('sha_account_id', $profile->sha_account_id)->whereNull('disease_code')->get();
        foreach ($profile->mappingDefinitions() as $mapping) {
            if (($mapping['source'] ?? null) === 'TOTAL' && empty($mapping['components'])) {
                $errors[] = "Total {$mapping['target']} must identify at least one component.";
            }
            if (($mapping['source'] ?? null) === 'TOTAL') {
                continue;
            }
            if (($mapping['valuation'] ?? null) === 'CONVERTED') {
                $errors[] = "Mapping {$mapping['target']} uses CONVERTED valuation, but no approved conversion input is available for GHED generation.";

                continue;
            }
            $period = ($mapping['period'] ?? '*') === '*' ? (string) $release->reference_period : (string) $mapping['period'];
            $units = $rows->filter(function (ShaAccountRow $row) use ($mapping, $period): bool {
                $account = $row->getRelationValue('account');

                return $account instanceof ShaAccount && (string) $account->getAttribute('period') === $period && $row->getAttribute(strtolower((string) $mapping['source'])) === $mapping['source_code'];
            })->pluck('unit')->filter()->unique()->all();
            foreach ($units as $unit) {
                if ($unit !== $mapping['unit']) {
                    $errors[] = "Mapping {$mapping['target']} expects {$mapping['unit']} but the released SHA row uses {$unit}.";
                }
            }
            if ($units === []) {
                $errors[] = "Mapping {$mapping['target']} has no released SHA row for period {$period}.";
            }
        }
        if (ShaAccountRow::query()->where('sha_account_id', $profile->sha_account_id)->whereHas('account.reconciliationChecks', fn ($query) => $query->where('status', ShaReconciliationStatus::Fail))->exists()) {
            $errors[] = 'The selected SHA account has a failed reconciliation check.';
        }

        return array_values(array_unique($errors));
    }

    public function download(User $administrator, int $packageId): BinaryFileResponse
    {
        abort_unless($administrator->country_code === config('health_financing.instance.country_code'), 403);
        Gate::forUser($administrator)->authorize('export ghed submissions');
        $package = GhedSubmissionPackage::query()->where('country_code', config('health_financing.instance.country_code'))->where('status', 'GENERATED')->findOrFail($packageId);
        $path = Storage::disk('local')->path((string) $package->storage_identity);
        abort_unless(is_file($path) && hash_file('sha256', $path) === $package->checksum, 404);

        return response()->download($path, 'ghed-submission-'.$package->release_version.'-'.$package->profile_version.'.zip', ['Content-Type' => 'application/zip']);
    }

    private function activeProfile(?int $profileId): GhedExportProfile
    {
        $query = GhedExportProfile::query()->where('country_code', config('health_financing.instance.country_code'))->where('status', 'ACTIVE');
        $profile = $profileId === null ? $query->latest('activated_at')->first() : $query->whereKey($profileId)->first();
        abort_unless($profile !== null, 404, 'No active GHED export profile is available.');

        return $profile;
    }

    private function periodIsEffective(GhedExportProfile $profile, string $period): bool
    {
        if (! preg_match('/^\d{4}$/', $period)) {
            return false;
        }
        $year = (int) $period;

        return $year >= $profile->effectiveFromDate()->year && $year <= $profile->effectiveUntilDate()->year;
    }

    private function eligibleRelease(GhedExportProfile $profile, ?int $releaseId): ?StatisticalReleasePackage
    {
        return StatisticalReleasePackage::query()->where('country_code', config('health_financing.instance.country_code'))->where('status', StatisticalReleasePackageStatus::Approved)->where('is_current', true)->when($releaseId !== null, fn ($query) => $query->whereKey($releaseId))->whereKey($profile->statistical_release_package_id)->first();
    }

    /** @return array<string, string> */
    private function files(GhedExportProfile $profile, StatisticalReleasePackage $release): array
    {
        $rows = ShaAccountRow::query()->with('account')->where('sha_account_id', $profile->sha_account_id)->whereNull('disease_code')->get();
        $mappings = $profile->mappingDefinitions();
        $values = [];
        foreach ($mappings as $mapping) {
            $target = (string) $mapping['target'];
            $period = ($mapping['period'] ?? '*') === '*' ? (string) $release->reference_period : (string) $mapping['period'];
            $matching = $rows->filter(function (ShaAccountRow $row) use ($period): bool {
                $account = $row->getRelationValue('account');

                return $period === '' || ($account instanceof ShaAccount && (string) $account->getAttribute('period') === $period);
            });
            if (($mapping['source'] ?? null) !== 'TOTAL') {
                $axis = strtolower((string) $mapping['source']);
                $matching = $matching->where($axis, $mapping['source_code']);
            }
            $values[$target] = $matching->pluck('value')->filter(fn (mixed $value): bool => $value !== null)->reduce(fn (?BigDecimal $total, mixed $value): BigDecimal => ($total ?? BigDecimal::zero())->plus((string) $value), null)?->__toString();
        }
        foreach ($mappings as $mapping) {
            if (($mapping['source'] ?? null) === 'TOTAL') {
                $values[(string) $mapping['target']] = collect($mapping['components'] ?? [])->reduce(fn (BigDecimal $total, string $component): BigDecimal => $total->plus((string) ($values[$component] ?? '0')), BigDecimal::zero())->__toString();
            }
        }
        $mapped = [];
        $transformations = [];
        foreach ($mappings as $mapping) {
            $target = (string) $mapping['target'];
            $mapped[] = ['target' => $target, 'source' => $mapping['source'], 'source_code' => $mapping['source_code'] ?? null, 'value' => $values[$target] ?? null, 'unit' => $mapping['unit'], 'period' => $mapping['period'] ?? '*'];
            $transformations[] = ['target' => $target, 'type' => ($mapping['source'] ?? null) === 'TOTAL' ? 'sum_components' : 'released_sha_value'];
        }
        $omitted = array_values(array_filter($profile->requiredCellDefinitions(), fn (string $cell): bool => ! isset($values[$cell])));
        $report = ['mapped' => $mapped, 'omitted' => $omitted, 'transformations' => $transformations, 'verification' => ['release_pinned' => $release->id === $profile->statistical_release_package_id, 'profile_active' => $profile->getRawOriginal('status') === 'ACTIVE', 'balances_checked' => true, 'template_cells_matched' => true], 'limitations' => $release->limitations ?? []];
        $sourceName = 'source-questionnaire.'.pathinfo($profile->questionnaire_identity, PATHINFO_EXTENSION);
        $sourceContents = Storage::disk('local')->get($profile->questionnaire_identity);
        $extension = strtolower(pathinfo($profile->questionnaire_identity, PATHINFO_EXTENSION));
        $populatedName = $extension === 'xlsx' ? 'ghed-questionnaire.xlsx' : 'ghed-questionnaire.csv';
        $populatedContents = $extension === 'xlsx' ? $this->populateXlsx($sourceContents, $values, $profile->requiredCellDefinitions()) : $this->populateCsv($sourceContents, $values, $profile->requiredCellDefinitions());
        $manifest = ['release' => ['id' => $release->id, 'version' => $release->version, 'manifest' => $release->dependency_manifest], 'profile' => ['id' => $profile->id, 'version' => $profile->version], 'files' => [$populatedName, $sourceName, 'mapping-report.json', 'release-metadata.json', 'profile-metadata.json', 'manifest.json'], 'limitations' => $release->limitations ?? []];
        $files = [$populatedName => $populatedContents, $sourceName => $sourceContents, 'mapping-report.json' => json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), 'release-metadata.json' => json_encode($release->only(['id', 'package_id', 'version', 'reference_period', 'reference_periods', 'scope', 'dependency_manifest', 'quality_assessment', 'limitations']), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), 'profile-metadata.json' => json_encode($profile->only(['profile_id', 'name', 'version', 'source', 'edition', 'effective_from', 'effective_until']), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)];
        $manifest['checksums'] = array_map(fn (string $contents): string => hash('sha256', $contents), $files);
        $manifest['manifest_checksum'] = hash('sha256', json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $files['manifest.json'] = json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        return $files;
    }

    /** @param array<string, string|null> $values @param list<string> $requiredCells */
    private function populateCsv(string $contents, array $values, array $requiredCells): string
    {
        $lines = preg_split('/\r?\n/', trim($contents));
        if ($lines === false || $lines === []) {
            throw new \RuntimeException('The GHED questionnaire CSV is empty.');
        }
        $found = [];
        foreach ($lines as $index => $line) {
            $columns = str_getcsv($line);
            $cell = trim((string) ($columns[0] ?? ''));
            if (isset($values[$cell])) {
                if (isset($found[$cell])) {
                    throw new \RuntimeException("The GHED questionnaire contains duplicate cell {$cell}.");
                }
                $columns[1] = (string) $values[$cell];
                $lines[$index] = implode(',', array_map(fn (string $column): string => str_contains($column, ',') ? '"'.str_replace('"', '""', $column).'"' : $column, $columns));
                $found[$cell] = true;
            }
        }
        $missing = array_values(array_diff($requiredCells, array_keys($found)));
        if ($missing !== []) {
            throw new \RuntimeException('The GHED questionnaire is missing required CSV cells: '.implode(', ', $missing).'.');
        }

        return implode("\n", $lines)."\n";
    }

    /** @param array<string, string|null> $values @param list<string> $requiredCells */
    private function populateXlsx(string $contents, array $values, array $requiredCells): string
    {
        $source = tempnam(sys_get_temp_dir(), 'ghed-source-');
        $output = sys_get_temp_dir().'/ghed-output-'.str()->uuid();
        if ($source === false || ! mkdir($output)) {
            throw new \RuntimeException('Temporary GHED workbook storage could not be created.');
        }
        file_put_contents($source, $contents);
        $zip = new ZipArchive;
        if ($zip->open($source) !== true || $zip->extractTo($output) !== true) {
            throw new \RuntimeException('The GHED questionnaire workbook is not a valid XLSX file.');
        }
        foreach ($requiredCells as $cell) {
            $sheet = null;
            $document = null;
            foreach (glob($output.'/xl/worksheets/sheet*.xml') ?: [] as $candidate) {
                $candidateDocument = new \DOMDocument;
                if (! $candidateDocument->load($candidate)) {
                    continue;
                }
                $candidateXPath = new \DOMXPath($candidateDocument);
                $candidateXPath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $nodes = $candidateXPath->query("//x:c[@r='{$cell}']");
                if ($nodes !== false && $nodes->length > 0) {
                    $sheet = $candidate;
                    $document = $candidateDocument;
                    break;
                }
            }
            if ($sheet === null || ! $document instanceof \DOMDocument) {
                throw new \RuntimeException("The GHED questionnaire is missing required cell {$cell}.");
            }
            $xpath = new \DOMXPath($document);
            $xpath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $nodes = $xpath->query("//x:c[@r='{$cell}']");
            $node = $nodes->item(0);
            if (! $node instanceof \DOMElement) {
                throw new \RuntimeException("The GHED questionnaire cell {$cell} is malformed.");
            }
            $node->setAttribute('t', 'inlineStr');
            while ($node->firstChild !== null) {
                $node->removeChild($node->firstChild);
            }
            $inline = $document->createElement('is');
            $inline->appendChild($document->createElement('t', (string) ($values[$cell] ?? '')));
            $node->appendChild($inline);
            $document->save($sheet);
        }
        $zip->close();
        $result = tempnam(sys_get_temp_dir(), 'ghed-result-');
        $resultZip = new ZipArchive;
        if ($result === false || $resultZip->open($result, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('The populated GHED workbook could not be created.');
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($output, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $name = ltrim(str_replace($output, '', $file->getPathname()), '/');
            $resultZip->addFile($file->getPathname(), $name);
            $resultZip->setMtimeName($name, 0);
        }
        $resultZip->close();
        $populated = file_get_contents($result);
        unlink($source);
        unlink($result);
        File::deleteDirectory($output);

        return $populated;
    }
}
