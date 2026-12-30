<?php

namespace App\Services;

use App\Models\ExchangeDataset;
use App\Models\IchaClassification;
use App\Models\ReportingPeriod;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Support\Collection;

class NhaInputInventoryService
{
    private const FAMILIES = [
        'existing_nha' => 'Existing NHA or HAPT records',
        'government_actuals' => 'Government actual expenditure',
        'partner_actuals' => 'Partner actual expenditure and transfers',
        'insurer_accounts' => 'Insurer accounts and claims',
        'household_surveys' => 'Household expenditure surveys',
        'provider_finances' => 'Provider financial records',
        'reference_files' => 'Provider registers and programme classifications',
    ];

    private const TABLES = [
        'Current expenditure by HF' => ['ACTUAL_EXPENDITURE', ['HF']],
        'Current expenditure by HP' => ['ACTUAL_EXPENDITURE', ['HP']],
        'Current expenditure by HC' => ['ACTUAL_EXPENDITURE', ['HC']],
        'HF × HP current expenditure' => ['ACTUAL_EXPENDITURE', ['HF', 'HP']],
        'HF × HC current expenditure' => ['ACTUAL_EXPENDITURE', ['HF', 'HC']],
        'FS × HF financing revenues' => ['FINANCING_REVENUE', ['FS', 'HF']],
        'HC × HP current expenditure' => ['ACTUAL_EXPENDITURE', ['HC', 'HP']],
    ];

    public function __construct(
        private readonly ExchangeDatasetService $exchange,
        private readonly WarehouseCollectionService $lake,
    ) {}

    /** @return list<string> */
    public function reportingYears(): array
    {
        return ReportingPeriod::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('is_active', true)
            ->pluck('label')
            ->filter(fn (string $label): bool => preg_match('/^\d{4}$/D', $label) === 1)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();
    }

    /** @return array{lake: Collection, warehouse: Collection, gaps: array<int, string>, tables: array<int, array<string, string>>} */
    public function assess(User $actor, string $year): array
    {
        $lake = $this->lake->catalogue($actor)
            ->filter(fn (WarehouseDatasetVersion $version): bool => $this->containsYear($version->edition->coverage, $year)
                && (($version->authorized_scope['period'] ?? null) === '*'
                    || $this->containsYear($version->authorized_scope['period'] ?? null, $year)))->values();
        $visibleLakeIds = $lake->pluck('id')->all();
        $visibleLake = $lake->keyBy('id');
        $classifications = IchaClassification::query()->where('verification_status', 'VERIFIED')
            ->with('codes')->get()->keyBy(fn (IchaClassification $classification): string => $classification->dimension.':'.$classification->version);
        $warehouse = $this->exchange->catalogue($actor)
            ->filter(fn (ExchangeDataset $dataset): bool => collect($dataset->records)->contains(
                fn (array $row): bool => ($row['data']['period'] ?? null) === $year
            ) || $this->containsYear($dataset->metadata['coverage'] ?? null, $year))
            ->map(function (ExchangeDataset $dataset) use ($year, $visibleLakeIds, $visibleLake, $classifications): array {
                $metadata = $dataset->metadata;
                $rows = collect($dataset->records)->pluck('data')
                    ->filter(fn ($row): bool => is_array($row) && ($row['period'] ?? null) === $year)->values();
                $fields = $metadata['fields'] ?? [];
                $evidenceType = $this->evidenceKind($metadata, $fields);
                $sourceIds = collect($this->lakeLineage($metadata['provenance']['inputs'] ?? []))
                    ->filter(fn (int $id): bool => in_array($id, $visibleLakeIds, true))->unique()->values();

                return [
                    'id' => $dataset->id, 'version' => $dataset->version_number,
                    'name' => $metadata['name'] ?? $metadata['dataset_key'] ?? 'Unnamed warehouse dataset',
                    'coverage' => $metadata['coverage'] ?? 'Unknown',
                    'type' => $this->evidenceType($evidenceType),
                    'evidence_type' => $evidenceType,
                    'family' => self::FAMILIES[$metadata['nha_source_family'] ?? ''] ?? 'Unclassified source family',
                    'family_key' => $metadata['nha_source_family'] ?? null,
                    'fields' => collect($fields)->filter(fn ($field): bool => is_array($field))->values(),
                    'quality' => $metadata['quality']['status'] ?? 'Unknown',
                    'terms' => collect($metadata['access_conditions'] ?? [])->pluck('terms')->filter()->unique()->values(),
                    'source_ids' => $sourceIds,
                    'sources' => $sourceIds->map(fn (int $id): string => $visibleLake->get($id)->edition->series->dataSource->name),
                    'provenance' => $metadata['provenance']['workflow'] ?? 'Not recorded',
                    'readiness' => $this->classifications($fields, $evidenceType === 'ACTUAL_EXPENDITURE'
                        ? $rows->filter(fn (array $row): bool => ($row['expenditure_type'] ?? null) === 'CURRENT')
                        : $rows, $classifications),
                    'boundary' => $this->boundary($fields, $rows),
                    'scope' => $this->scope($fields, $rows),
                    'complete' => ($metadata['nha_coverage_status'] ?? null) === 'COMPLETE'
                        && ($metadata['quality']['status'] ?? null) === 'PASSED'
                        && $rows->isNotEmpty(),
                ];
            })->values();

        $families = $warehouse->pluck('family_key')->merge($lake->map(
            fn (WarehouseDatasetVersion $version) => data_get($version->pipeline_manifest, 'nha_source_family')
        ))->all();

        return [
            'lake' => $lake,
            'warehouse' => $warehouse,
            'gaps' => collect(self::FAMILIES)->except($families)->values()->all(),
            'tables' => $this->tables($warehouse),
        ];
    }

    private function containsYear(mixed $period, string $year): bool
    {
        return is_string($period) && preg_match('/(?<!\d)'.preg_quote($year, '/').'(?!\d)/', $period) === 1;
    }

    private function evidenceType(mixed $type): string
    {
        return match ($type) {
            'ACTUAL_EXPENDITURE' => 'Actual expenditure',
            'FINANCING_REVENUE' => 'Financing revenues',
            'REFERENCE' => 'Supporting reference data',
            'BUDGET_ALLOCATION' => 'Budget allocation — not observed expenditure',
            default => 'Financial role unverified — not counted as expenditure',
        };
    }

    /** @param array<string, mixed> $metadata @param array<int, array<string, mixed>> $fields */
    private function evidenceKind(array $metadata, array $fields): ?string
    {
        if (in_array($metadata['data_type'] ?? null, ['MODELED', 'PROJECTED'], true)) {
            return null;
        }
        $meanings = collect($fields)->pluck('meaning', 'name');
        if (($metadata['nha_evidence_type'] ?? null) === 'BUDGET_ALLOCATION'
            || ($metadata['nha_evidence_type'] ?? null) === 'REFERENCE') {
            return $metadata['nha_evidence_type'];
        }

        if ($meanings->get('expenditure_type') === 'SHA expenditure type'
            && $meanings->get('value') === 'health expenditure amount') {
            return 'ACTUAL_EXPENDITURE';
        }
        if ($meanings->get('value') === 'financing scheme revenue'
            && $meanings->get('FS') === 'SHA 2011 source of financing'
            && $meanings->get('HF') === 'SHA 2011 health care financing scheme') {
            return 'FINANCING_REVENUE';
        }

        return null;
    }

    /** @return array<int, int> */
    private function lakeLineage(mixed $inputs): array
    {
        if (! is_array($inputs)) {
            return [];
        }
        if (($inputs['source'] ?? null) === 'lake' && is_int($inputs['version_id'] ?? null)) {
            return [$inputs['version_id']];
        }

        return collect($inputs)->flatMap(fn ($input): array => $this->lakeLineage($input))->all();
    }

    /** @param array<int, array<string, mixed>> $fields */
    private function boundary(array $fields, Collection $rows): string
    {
        if (! collect($fields)->contains(fn ($field): bool => ($field['name'] ?? null) === 'expenditure_type'
            && ($field['meaning'] ?? null) === 'SHA expenditure type')) {
            return 'Current/capital expenditure boundary not established by the field contract';
        }
        if ($rows->isEmpty() || ! $rows->contains(fn (array $row): bool => ($row['expenditure_type'] ?? null) === 'CURRENT')) {
            return 'No confirmed current expenditure rows for this year';
        }
        if ($rows->contains(fn (array $row): bool => ! in_array($row['expenditure_type'] ?? null, ['CURRENT', 'CAPITAL'], true))) {
            return 'Unknown current/capital expenditure values';
        }

        return '';
    }

    /** @param array<int, array<string, mixed>> $fields */
    private function scope(array $fields, Collection $rows): string
    {
        $names = collect($fields)->pluck('name')->all();
        if (array_diff(['geography', 'currency', 'value'], $names) !== []) {
            return 'Missing geography, currency or amount field in the admitted contract';
        }
        if ($rows->isEmpty() || $rows->contains(fn (array $row): bool => ! filled($row['geography'] ?? null)
            || ! filled($row['currency'] ?? null) || ! is_scalar($row['value'] ?? null)
            || preg_match('/^\d+(?:\.\d+)?$/D', (string) $row['value']) !== 1)) {
            return 'Unknown geography, currency or amount in year rows';
        }
        if ($rows->pluck('geography')->unique()->count() !== 1 || $rows->pluck('currency')->unique()->count() !== 1) {
            return 'Multiple geographies or currencies require separate reporting scopes';
        }

        return '';
    }

    /** @param array<int, array<string, mixed>> $fields @return array<string, array{status: string, reason: string}> */
    private function classifications(array $fields, Collection $rows, Collection $classifications): array
    {
        $names = collect($fields)->pluck('name')->all();
        $result = [];
        foreach (['HF', 'HP', 'HC', 'FS'] as $dimension) {
            if (! in_array($dimension, $names, true) || ! in_array($dimension.'_version', $names, true)) {
                $result[$dimension] = ['status' => 'missing', 'reason' => "Missing {$dimension} code or classification version field"];
            } elseif ($rows->isEmpty()) {
                $result[$dimension] = ['status' => 'unknown', 'reason' => "No rows for the selected year to verify {$dimension} coverage"];
            } elseif ($rows->contains(fn (array $row): bool => ! filled($row[$dimension] ?? null) || ! filled($row[$dimension.'_version'] ?? null))) {
                $result[$dimension] = ['status' => 'partial', 'reason' => "Unclassified {$dimension} values or versions"];
            } else {
                $field = collect($fields)->firstWhere('name', $dimension);
                $valid = str_contains(mb_strtolower((string) ($field['meaning'] ?? '')), 'sha')
                    && $rows->every(function (array $row) use ($dimension, $classifications): bool {
                        $classification = $classifications->get($dimension.':'.$row[$dimension.'_version']);

                        return $classification instanceof IchaClassification
                            && $classification->codes->contains('code', $row[$dimension]);
                    });
                $result[$dimension] = $valid
                    ? ['status' => 'present', 'reason' => "{$dimension} values match a verified classification version"]
                    : ['status' => 'partial', 'reason' => "Unverified {$dimension} field meaning, code or classification version"];
            }
        }

        return $result;
    }

    /** @return array<int, array<string, string>> */
    private function tables(Collection $warehouse): array
    {
        $result = [];
        foreach (self::TABLES as $name => [$type, $dimensions]) {
            $candidates = $warehouse->filter(fn (array $dataset): bool => $dataset['evidence_type'] === $type);
            $joint = $candidates->filter(fn (array $dataset): bool => collect($dimensions)->every(
                fn (string $dimension): bool => $dataset['readiness'][$dimension]['status'] !== 'missing'
            ));
            if ($joint->isEmpty()) {
                $status = 'Unavailable';
                $reason = $candidates->isEmpty()
                    ? ($type === 'FINANCING_REVENUE' ? 'No eligible financing revenue evidence' : 'No eligible actual expenditure evidence')
                    : 'No single version has joint '.implode(' and ', $dimensions).' classification fields for the selected year';
            } else {
                $complete = $type === 'FINANCING_REVENUE' && $joint->contains(fn (array $dataset): bool => $dataset['complete']
                    && $dataset['scope'] === ''
                    && collect($dimensions)->every(fn (string $dimension): bool => $dataset['readiness'][$dimension]['status'] === 'present'));
                $status = $complete ? 'Ready' : 'Partial';
                $issues = $joint->flatMap(fn (array $dataset) => collect($dimensions)
                    ->filter(fn (string $dimension): bool => $dataset['readiness'][$dimension]['status'] !== 'present')
                    ->map(fn (string $dimension): string => $dataset['readiness'][$dimension]['reason']))->unique()->values()->all();
                if (! $complete) {
                    $issues[] = $type === 'ACTUAL_EXPENDITURE'
                        ? 'Coverage is not confirmed complete as national CHE; competing sources and overlap require reconciliation'
                        : 'Coverage is not confirmed complete for the selected country and year';
                }
                if ($type === 'ACTUAL_EXPENDITURE') {
                    $issues = [...$issues, ...$joint->pluck('boundary')->filter()->all()];
                }
                $issues = [...$issues, ...$joint->pluck('scope')->filter()->all()];
                if ($joint->contains(fn (array $dataset): bool => $dataset['quality'] !== 'PASSED')) {
                    $issues[] = 'Admission quality checks are not passed';
                }
                $reason = $complete
                    ? 'Declared complete coverage and classified year rows in a single version; reconcile overlaps before assembly'
                    : implode('; ', array_unique($issues));
            }
            $result[] = ['name' => $name, 'status' => $status, 'reason' => $reason];
        }

        return $result;
    }
}
