<?php

namespace App\Services;

use App\Enums\DerivedIndicatorQualityStatus;
use App\Enums\GeographyLevel;
use App\Enums\ReferenceInputDataType;
use App\Enums\ReferenceInputStatus;
use App\Enums\ShaAccountStatus;
use App\Enums\ShaValueType;
use App\Models\AccountingRound;
use App\Models\DerivedIndicator;
use App\Models\Geography;
use App\Models\IchaClassification;
use App\Models\IndicatorContract;
use App\Models\IndicatorContractDependency;
use App\Models\ShaAccount;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DerivedIndicatorService
{
    /**
     * @var array<string, array{divides: bool, multiplier: string, denominator_required: bool}>
     */
    private const CALCULATIONS = [
        'CHE_GDP' => ['divides' => true, 'multiplier' => '100', 'denominator_required' => true],
        'GGHE_GGE' => ['divides' => true, 'multiplier' => '100', 'denominator_required' => true],
        'CHE_PC' => ['divides' => true, 'multiplier' => '1', 'denominator_required' => true],
        'OOP_CHE' => ['divides' => true, 'multiplier' => '100', 'denominator_required' => true],
        'BUDGET_EXECUTION' => ['divides' => true, 'multiplier' => '100', 'denominator_required' => true],
        'WORKFORCE_POPULATION' => ['divides' => true, 'multiplier' => '1000', 'denominator_required' => true],
        'PREPAREDNESS_SPENDING' => ['divides' => false, 'multiplier' => '1', 'denominator_required' => false],
    ];

    /**
     * Calculate a new immutable result from one approved contract version.
     */
    public function calculate(User $analyst, IndicatorContract $contract, string $period, string $geography, AccountingRound $round, ?string $diseaseCode = null): DerivedIndicator
    {
        Gate::forUser($analyst)->authorize('calculate', $contract);
        $this->assertApprovedContract($contract);
        $diseaseClassificationVersion = $contract->disease_classification_version;
        if ($contract->disease_applicability === 'specific') {
            if ($diseaseCode === null) {
                throw ValidationException::withMessages(['disease_code' => 'A disease-specific indicator requires a disease code.']);
            }
            $classification = IchaClassification::query()->where('dimension', 'DIS')->where('version', $diseaseClassificationVersion)->first();
            if ($classification === null || ! $classification->isVerified() || ! in_array($diseaseCode, $contract->disease_scope ?? [], true) || ! $classification->codes()->where('code', $diseaseCode)->where('is_selectable', true)->exists()) {
                throw ValidationException::withMessages(['disease_code' => 'The disease code must be selectable in the verified contract classification.']);
            }
        } elseif ($diseaseCode !== null) {
            throw ValidationException::withMessages(['disease_code' => 'This indicator contract does not support disease scope.']);
        }
        $geographyRecord = Geography::query()->where('code', $geography)->where('is_active', true)->first();
        if ($geographyRecord === null) {
            throw ValidationException::withMessages(['geography' => 'The requested geography must be an active geography catalogue entry.']);
        }
        $rawGeographyLevel = $geographyRecord->getAttribute('level');
        $geographyLevel = $rawGeographyLevel instanceof GeographyLevel ? $rawGeographyLevel : GeographyLevel::from((string) $rawGeographyLevel);
        $geographyApplicability = $contract->geography_applicability ?? 'national_only';
        if (($geographyLevel === GeographyLevel::National && $geographyApplicability === 'regional') || ($geographyLevel !== GeographyLevel::National && $geographyApplicability === 'national_only') || ($geographyLevel !== GeographyLevel::National && ! in_array($geographyLevel->value, $contract->geography_levels ?? [], true))) {
            throw ValidationException::withMessages(['geography' => 'This indicator contract does not support the requested geography level.']);
        }
        if ($geographyLevel !== GeographyLevel::National && $contract->geography_aggregation === null) {
            throw ValidationException::withMessages(['geography_aggregation' => 'Regional indicators must declare aggregation behavior.']);
        }
        if ($round->country_code !== config('health_financing.instance.country_code') || $round->getRawOriginal('status') !== 'OPEN' || ! $round->periods()->where('label', $period)->exists()) {
            throw ValidationException::withMessages(['accounting_round_id' => 'The selected accounting round must be open and declare the indicator period.']);
        }
        $dependencies = $contract->dependencies()->with(['shaAccount.rows.dimensions.classification', 'shaAccount.rows.dimensions.code', 'referenceInput'])->get();
        $this->assertDependencies($dependencies, $period, $geography, $round);

        $diseaseAggregation = $contract->disease_aggregation ?? 'sum';
        $diseaseFilters = $contract->disease_applicability === 'specific'
            ? ['disease_code' => $diseaseCode, 'disease_classification_version' => $diseaseClassificationVersion]
            : ['disease_code' => null, 'disease_classification_version' => null];
        $numerator = $this->dependencyValue($dependencies, 'numerator', $diseaseFilters, $diseaseAggregation);
        $denominator = $this->dependencyValue($dependencies, 'denominator', $diseaseFilters, $diseaseAggregation);
        $calculation = self::CALCULATIONS[$contract->code] ?? null;
        if ($calculation === null) {
            throw ValidationException::withMessages(['contract' => 'This indicator contract has no supported calculation method.']);
        }
        if ($numerator === null) {
            throw ValidationException::withMessages(['dependencies' => 'This indicator requires an approved numerator dependency.']);
        }
        if ($calculation['denominator_required'] && $denominator === null) {
            throw ValidationException::withMessages(['dependencies' => 'This indicator requires an approved denominator dependency.']);
        }
        if ($calculation['divides'] && $denominator !== null && $denominator->isZero()) {
            throw ValidationException::withMessages(['denominator' => 'A derived indicator cannot divide by a zero denominator.']);
        }

        $exactValue = BigRational::of($numerator);
        if ($calculation['divides']) {
            $exactValue = $exactValue->dividedBy($denominator);
        }
        $exactValue = $exactValue->multipliedBy($calculation['multiplier']);
        $value = $calculation['divides']
            ? $numerator->dividedBy($denominator, 12, RoundingMode::HalfUp)->multipliedBy($calculation['multiplier'])
            : $numerator->multipliedBy($calculation['multiplier']);
        $this->assertEvidenceGatedContract($contract, $dependencies);
        $existing = DerivedIndicator::query()
            ->where('indicator_contract_id', $contract->id)
            ->where('period', $period)
            ->where('geography', $geography)
            ->where('disease_code', $diseaseCode)
            ->where('accounting_round_id', $round->id)
            ->oldest('id')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $precision = $this->displayPrecision($contract);
        $quality = $this->quality($dependencies);
        $limitations = $this->limitations($contract, $dependencies, $quality);

        return DB::transaction(function () use ($analyst, $contract, $period, $geography, $geographyRecord, $geographyLevel, $round, $diseaseCode, $diseaseClassificationVersion, $dependencies, $numerator, $denominator, $value, $exactValue, $precision, $quality, $limitations): DerivedIndicator {
            $existing = DerivedIndicator::query()
                ->where('indicator_contract_id', $contract->id)
                ->where('period', $period)
                ->where('geography', $geography)
                ->where('disease_code', $diseaseCode)
                ->where('accounting_round_id', $round->id)
                ->oldest('id')
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $resultVersion = 'derived-v'.((int) DerivedIndicator::query()
                ->where('indicator_contract_id', $contract->id)
                ->where('period', $period)
                ->where('geography', $geography)
                ->lockForUpdate()
                ->count() + 1);
            $dependencyManifest = $this->dependencyManifest($dependencies);

            return DerivedIndicator::create([
                'derived_indicator_id' => (string) Str::uuid(),
                'country_code' => config('health_financing.instance.country_code'),
                'accounting_round_id' => $round->id,
                'indicator_contract_id' => $contract->id,
                'contract_version' => $contract->version,
                'code' => $contract->code,
                'result_version' => $resultVersion,
                'period' => $period,
                'geography' => $geography,
                'geography_id' => $geographyRecord->id,
                'disease_code' => $diseaseCode,
                'disease_classification_version' => $diseaseClassificationVersion,
                'value' => $value->toScale(12, RoundingMode::HalfUp)->__toString(),
                'unrounded_value' => $exactValue->toRepeatingDecimalString(),
                'display_value' => $value->toScale($precision, RoundingMode::HalfUp)->__toString(),
                'display_precision' => $precision,
                'unit' => $contract->unit,
                'data_type' => $this->dataType($dependencies),
                'numerator_value' => $numerator->toScale(12, RoundingMode::HalfUp)->__toString(),
                'numerator_unit' => $this->dependencyUnit($dependencies, 'numerator'),
                'denominator_value' => $denominator?->toScale(12, RoundingMode::HalfUp)->__toString(),
                'denominator_unit' => $this->dependencyUnit($dependencies, 'denominator'),
                'quality_status' => $quality,
                'limitations' => $limitations,
                'lineage' => ['contract_id' => $contract->contract_id, 'contract_version' => $contract->version, 'source_path' => $contract->source_path, 'reviewer_user_id' => $contract->reviewer_user_id, 'period' => $period, 'geography' => $geography, 'geography_id' => $geographyRecord->id, 'geography_level' => $geographyLevel->value, 'geography_name' => $geographyRecord->name, 'disease_code' => $diseaseCode, 'disease_classification_version' => $diseaseClassificationVersion, 'calculation_method' => $contract->calculation_method, 'dependency_manifest' => $dependencyManifest],
                'dependency_manifest' => $dependencyManifest,
                'calculation_method' => $contract->calculation_method,
                'calculated_by_user_id' => $analyst->id,
            ]);
        });
    }

    private function assertApprovedContract(IndicatorContract $contract): void
    {
        if ($contract->country_code !== config('health_financing.instance.country_code') || $contract->getRawOriginal('status') !== 'APPROVED') {
            throw ValidationException::withMessages(['contract' => 'Only an approved Ethiopia indicator contract can be calculated.']);
        }
    }

    private function assertEvidenceGatedContract(IndicatorContract $contract, Collection $dependencies): void
    {
        if ($contract->code !== 'PREPAREDNESS_SPENDING') {
            return;
        }
        $rules = $contract->getAttribute('quality_rules');
        $rules = is_array($rules) ? $rules : [];
        $hasEvidenceDependency = $dependencies->contains(function ($dependency): bool {
            return $dependency instanceof IndicatorContractDependency
                && $dependency->dependency_type === 'reference_input'
                && in_array($dependency->dependency_role, ['reference', 'quality'], true);
        });
        if (($rules['evidence_gated'] ?? false) !== true || ! $hasEvidenceDependency) {
            throw ValidationException::withMessages(['quality' => 'Preparedness spending requires an explicitly evidence-gated contract and approved evidence dependency.']);
        }
    }

    private function assertDependencies(Collection $dependencies, string $period, string $geography, AccountingRound $round): void
    {
        if ($dependencies->isEmpty()) {
            throw ValidationException::withMessages(['dependencies' => 'An approved contract must have pinned dependencies.']);
        }
        foreach ($dependencies as $dependency) {
            if (! $dependency instanceof IndicatorContractDependency) {
                throw ValidationException::withMessages(['dependencies' => 'The contract contains an invalid dependency record.']);
            }
            if ($dependency->dependency_type === 'sha_account') {
                $account = $dependency->shaAccount;
                if (! $account instanceof ShaAccount || $account->accounting_round_id !== $round->id || $account->getAttribute('country_code') !== config('health_financing.instance.country_code') || $account->getRawOriginal('status') !== ShaAccountStatus::Approved->value || $account->getAttribute('version') !== $dependency->version_snapshot || $account->getAttribute('period') !== $period || $account->getAttribute('geography') !== $geography) {
                    throw ValidationException::withMessages(['dependencies' => 'Every SHA account dependency must belong to the selected round and be approved, Ethiopia-scoped, version-matched, and aligned to the requested period and geography.']);
                }
                if (! $account->rows()->exists() || $account->qualityFindings()->where('severity', 'CRITICAL')->where('resolved', false)->exists() || $account->rows()->where('value_type', ShaValueType::Unknown->value)->exists()) {
                    throw ValidationException::withMessages(['quality' => 'Critical or unknown SHA account quality issues block calculation.']);
                }
            } elseif ($dependency->dependency_type === 'reference_input') {
                $input = $dependency->referenceInput;
                if ($input === null || $input->getAttribute('country_code') !== config('health_financing.instance.country_code') || $input->getRawOriginal('status') !== ReferenceInputStatus::Approved->value || $input->getAttribute('version') !== $dependency->version_snapshot || $input->getAttribute('period') !== $period) {
                    throw ValidationException::withMessages(['dependencies' => 'Every reference dependency must be approved, Ethiopia-scoped, version-matched, and aligned to the requested period.']);
                }
            } else {
                throw ValidationException::withMessages(['dependencies' => 'The contract contains an unsupported dependency type.']);
            }
        }
    }

    private function dependencyValue(Collection $dependencies, string $role, array $diseaseFilters = [], string $aggregation = 'sum'): ?BigDecimal
    {
        $value = null;
        foreach ($dependencies->where('dependency_role', $role) as $dependency) {
            if (! $dependency instanceof IndicatorContractDependency) {
                continue;
            }
            $lineage = $dependency->getAttribute('lineage');
            $lineage = is_array($lineage) ? $lineage : [];
            $rowFilters = is_array($lineage['row_filters'] ?? null) ? $lineage['row_filters'] : [];
            $rowFilters = [...$rowFilters, ...$diseaseFilters];
            $current = $dependency->shaAccount instanceof ShaAccount
                ? $this->accountValue($dependency->shaAccount, $rowFilters, $aggregation)
                : BigDecimal::of((string) $dependency->referenceInput?->getAttribute('value'));
            if ($current === null) {
                continue;
            }
            $value = $value === null ? $current : $value->plus($current);
        }

        return $value;
    }

    /** @param array<string, scalar|null> $rowFilters */
    private function accountValue(ShaAccount $account, array $rowFilters = [], string $aggregation = 'sum'): ?BigDecimal
    {
        $values = [];
        foreach ($account->rows as $row) {
            foreach ($rowFilters as $attribute => $expected) {
                $actual = match ($attribute) {
                    'disease_code' => $row->coordinate('DIS'),
                    'disease_classification_version' => $row->coordinateVersion('DIS'),
                    default => $row->getAttribute($attribute),
                };
                if ($actual !== $expected) {
                    continue 2;
                }
            }
            $values[] = BigDecimal::of((string) $row->getAttribute('value'));
        }

        if ($aggregation === 'non_additive' && count($values) > 1) {
            throw ValidationException::withMessages(['disease_aggregation' => 'Non-additive disease indicators cannot aggregate multiple matching account rows.']);
        }
        if ($values === []) {
            return null;
        }
        $value = array_reduce($values, fn (BigDecimal $total, BigDecimal $current): BigDecimal => $total->plus($current), BigDecimal::of('0'));

        return $aggregation === 'average' ? $value->dividedBy((string) count($values), 12, RoundingMode::HalfUp) : $value;
    }

    private function dependencyUnit(Collection $dependencies, string $role): ?string
    {
        $dependency = $dependencies->firstWhere('dependency_role', $role);
        if (! $dependency instanceof IndicatorContractDependency) {
            return null;
        }

        return $dependency->shaAccount instanceof ShaAccount
            ? $dependency->shaAccount->rows->first()?->getAttribute('unit')
            : $dependency->referenceInput?->getAttribute('unit');
    }

    private function quality(Collection $dependencies): string
    {
        foreach ($dependencies as $dependency) {
            if (! $dependency instanceof IndicatorContractDependency) {
                continue;
            }
            if ($dependency->shaAccount instanceof ShaAccount && ($dependency->shaAccount->getAttribute('is_partial') || $dependency->shaAccount->rows->contains(fn ($row): bool => $row->getAttribute('value_type') !== ShaValueType::Reported))) {
                return DerivedIndicatorQualityStatus::Partial->value;
            }
            $referenceType = $dependency->referenceInput?->getAttribute('data_type');
            if ($referenceType !== null && $referenceType !== ReferenceInputDataType::Reported) {
                return DerivedIndicatorQualityStatus::Partial->value;
            }
        }

        return DerivedIndicatorQualityStatus::Pass->value;
    }

    private function dataType(Collection $dependencies): string
    {
        $types = [];
        foreach ($dependencies as $dependency) {
            if (! $dependency instanceof IndicatorContractDependency) {
                continue;
            }
            foreach ($dependency->shaAccount instanceof ShaAccount ? $dependency->shaAccount->rows : [] as $row) {
                $valueType = $row->getAttribute('value_type');
                if ($valueType instanceof ShaValueType) {
                    $types[] = $valueType->value;
                }
            }
            $referenceType = $dependency->referenceInput?->getAttribute('data_type');
            if ($referenceType instanceof ReferenceInputDataType) {
                $types[] = $referenceType->value;
            }
        }
        foreach (['MODELED', 'EXTRAPOLATED', 'INTERPOLATED', 'ESTIMATED', 'REPORTED'] as $type) {
            if (in_array($type, $types, true)) {
                return $type;
            }
        }

        return 'REPORTED';
    }

    private function displayPrecision(IndicatorContract $contract): int
    {
        $rawRules = $contract->getAttribute('quality_rules');
        $rules = is_array($rawRules) ? $rawRules : [];
        $precision = $rules['display_precision'] ?? 2;

        return is_int($precision) && $precision >= 0 && $precision <= 6 ? $precision : 2;
    }

    private function limitations(IndicatorContract $contract, Collection $dependencies, string $quality): array
    {
        $rawLimitations = $contract->getAttribute('limitations');
        $limitations = is_array($rawLimitations) ? $rawLimitations : [];
        if ($quality === DerivedIndicatorQualityStatus::Partial->value) {
            $limitations['inherited_quality'] = 'At least one approved dependency is estimated, interpolated, extrapolated, modeled, or partial.';
        }
        foreach ($dependencies as $dependency) {
            if (! $dependency instanceof IndicatorContractDependency) {
                continue;
            }
            if ($dependency->shaAccount instanceof ShaAccount && $dependency->shaAccount->getAttribute('is_partial')) {
                $limitations['sha_account_partial_scope'] = $dependency->shaAccount->getAttribute('partial_scope');
            }
            $accountLimitations = $dependency->shaAccount?->getAttribute('limitations');
            if ($accountLimitations !== null) {
                $limitations['sha_account_limitations'] = $accountLimitations;
            }
        }

        return $limitations;
    }

    private function dependencyManifest(Collection $dependencies): array
    {
        return $dependencies->filter(fn ($dependency): bool => $dependency instanceof IndicatorContractDependency)->map(function (IndicatorContractDependency $dependency): array {
            $lineage = $dependency->getAttribute('lineage');
            $lineage = is_array($lineage) ? $lineage : [];
            if ($dependency->shaAccount instanceof ShaAccount) {
                $lineage['source_lineage'] = $dependency->shaAccount->getAttribute('source_lineage');
                $lineage['mapping_lineage'] = $dependency->shaAccount->getAttribute('mapping_lineage');
            } elseif ($dependency->referenceInput !== null) {
                $lineage['source_path'] = $dependency->referenceInput->getAttribute('source_path');
                $lineage['reference_lineage'] = $dependency->referenceInput->getAttribute('lineage');
            }

            return ['type' => $dependency->dependency_type, 'role' => $dependency->dependency_role, 'version' => $dependency->version_snapshot, 'sha_account_id' => $dependency->sha_account_id, 'reference_input_id' => $dependency->reference_input_id, 'lineage' => $lineage];
        })->values()->all();
    }
}
