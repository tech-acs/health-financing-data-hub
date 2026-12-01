<?php

namespace App\Services;

use App\Models\BuiltInPipelineRun;
use App\Models\DerivedIndicator;
use App\Models\ExchangeAdmissionReview;
use App\Models\ExchangeDataset;
use App\Models\GhedSubmissionPackage;
use App\Models\NationalReportArtifact;
use App\Models\ProcessingRun;
use App\Models\ShaAccount;
use App\Models\SimulatorRun;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceRow;
use App\Models\StagedSource;
use App\Models\StatisticalReleasePackage;
use App\Models\TabularPreparationRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class SourceRetentionPurgeService
{
    /**
     * @param  array{concept: string, period: string, geography: string}  $scope
     * @param  array<string, array<int, int>>  $impact
     */
    public function assertIsolated(SourceAuthorizationGrant $grant, array $scope, array $impact): void
    {
        $country = $grant->country_code;
        $references = $this->revisionReferences($country);
        $affectedRevisions = array_keys(array_filter($references, fn (array $ids): bool => array_intersect($ids, $impact['warehouse']) !== []));
        foreach ($affectedRevisions as $revisionId) {
            if (array_diff($references[$revisionId], $impact['warehouse']) !== []) {
                $this->requiresIsolation('A tabular revision also depends on material outside the withdrawn scope.');
            }
        }
        foreach (BuiltInPipelineRun::query()->where('country_code', $country)->where('pipeline', 'tabular')
            ->where(fn ($query) => $query->whereIn('warehouse_dataset_version_id', $impact['warehouse'])
                ->orWhereIn('tabular_preparation_revision_id', $affectedRevisions))->get() as $run) {
            $runReferences = $references[$run->tabular_preparation_revision_id] ?? [-1];
            if (! in_array($run->warehouse_dataset_version_id, $impact['warehouse'], true)
                || array_diff($runReferences, $impact['warehouse']) !== []) {
                $this->requiresIsolation('A tabular run also depends on material outside the withdrawn scope.');
            }
        }
        foreach (ProcessingRun::query()->where('country_code', $country)->whereIn('id', $impact['processing_run'])->get() as $run) {
            $inputs = $run->getAttribute('inputs');
            if (! is_array($inputs)) {
                $this->requiresIsolation('A processing run has no verifiable input manifest.');
            }
            foreach ($inputs as $input) {
                if (! is_array($input) || ! in_array($input['source'] ?? null, ['warehouse', 'exchange'], true)
                    || ! in_array($input['version_id'] ?? null, $impact[$input['source']], true)) {
                    $this->requiresIsolation('A processing run also consumes material outside the withdrawn scope.');
                }
            }
            if (ExchangeDataset::query()->where('country_code', $country)->where('processing_run_id', $run->id)
                ->whereNotIn('id', $impact['exchange'])->exists()) {
                $this->requiresIsolation('A processing run also produced an unaffected Exchange dataset.');
            }
        }
        foreach (ExchangeDataset::query()->where('country_code', $country)->whereIn('id', $impact['exchange'])->get() as $dataset) {
            $conditions = $dataset->metadata['access_conditions'] ?? null;
            if (! is_array($conditions) || $conditions === [] || collect($conditions)->contains(fn ($condition): bool => ! is_array($condition)
                || ($condition['grant_id'] ?? null) !== $grant->id || ($condition['scope'] ?? null) !== $scope)) {
                $this->requiresIsolation('An Exchange dataset contains other source scopes or has unverifiable access conditions.');
            }
        }
        foreach (ExchangeAdmissionReview::query()->where('country_code', $country)->whereIn('processing_run_id', $impact['processing_run'])->get() as $review) {
            $conditions = $review->getAttribute('access_conditions');
            if (! is_array($conditions) || $conditions === [] || collect($conditions)->contains(fn ($condition): bool => ! is_array($condition)
                || ($condition['grant_id'] ?? null) !== $grant->id || ($condition['scope'] ?? null) !== $scope)) {
                $this->requiresIsolation('A processing review contains material from a different source scope.');
            }
        }
        foreach (ShaAccount::query()->where('country_code', $country)->whereIn('id', $impact['sha_account'])->with('rows')->get() as $account) {
            $lineage = $account->getAttribute('source_lineage');
            if (! is_array($lineage) || $lineage === [] || collect($lineage)->contains(function ($source) use ($impact, $scope, $grant): bool {
                if (! is_array($source)) {
                    return true;
                }
                if (isset($source['exchange_version_id'])) {
                    return ! in_array($source['exchange_version_id'], $impact['exchange'], true);
                }
                $row = SourceRow::query()->withoutGlobalScope('retention')->where('country_code', $grant->country_code)
                    ->where('source_row_id', $source['source_row_id'] ?? null)->first();

                return $row === null || $row->only(['concept', 'period', 'geography']) !== $scope
                    || ! StagedSource::query()->where('country_code', $grant->country_code)
                        ->where('staged_source_id', $source['staged_source_id'] ?? null)
                        ->where('source_authorization_grant_id', $grant->id)->exists();
            }) || $account->rows->contains(fn ($row): bool => $row->canonical_sha_fact_id !== null)) {
                $this->requiresIsolation('A Health Accounts output contains another source or a canonical fact requiring separate disposal.');
            }
        }
        foreach (DerivedIndicator::query()->where('country_code', $country)->whereIn('id', $impact['derived_indicator'])->get() as $indicator) {
            $dependencies = $indicator->getAttribute('dependency_manifest');
            if (! is_array($dependencies) || $dependencies === []
                || ! collect($dependencies)->contains(fn ($dependency): bool => is_array($dependency) && in_array($dependency['sha_account_id'] ?? null, $impact['sha_account'], true))
                || collect($dependencies)->contains(fn ($dependency): bool => ! is_array($dependency)
                    || (isset($dependency['sha_account_id']) && ! in_array($dependency['sha_account_id'], $impact['sha_account'], true))
                    || (! isset($dependency['sha_account_id']) && ! isset($dependency['reference_input_id'])))) {
                $this->requiresIsolation('A derived indicator combines affected and unaffected inputs.');
            }
        }
        foreach (StatisticalReleasePackage::query()->where('country_code', $country)->whereIn('id', $impact['release'])->with('items')->get() as $package) {
            if ($package->items->isEmpty() || $package->items->contains(fn ($item): bool => ! in_array($item->sha_account_id, $impact['sha_account'], true)
                && ! in_array($item->derived_indicator_id, $impact['derived_indicator'], true))) {
                $this->requiresIsolation('A release package includes unaffected outputs.');
            }
        }
        foreach (GhedSubmissionPackage::query()->where('country_code', $country)->whereIn('id', $impact['ghed_submission'])->get() as $submission) {
            if ($submission->storage_identity !== null && (
                GhedSubmissionPackage::query()->withoutInstanceScope()->where('storage_identity', $submission->storage_identity)
                    ->whereNotIn('id', $impact['ghed_submission'])->exists()
                || NationalReportArtifact::query()->withoutInstanceScope()->where('storage_identity', $submission->storage_identity)
                    ->whereNotIn('id', $impact['national_report'])->exists()
            )) {
                $this->requiresIsolation('A generated output file is shared with another scope.');
            }
        }
        foreach (NationalReportArtifact::query()->where('country_code', $country)->whereIn('id', $impact['national_report'])->get() as $report) {
            if ($report->storage_identity !== null && (
                NationalReportArtifact::query()->withoutInstanceScope()->where('storage_identity', $report->storage_identity)
                    ->whereNotIn('id', $impact['national_report'])->exists()
                || GhedSubmissionPackage::query()->withoutInstanceScope()->where('storage_identity', $report->storage_identity)
                    ->whereNotIn('id', $impact['ghed_submission'])->exists()
            )) {
                $this->requiresIsolation('A generated output file is shared with another scope.');
            }
        }
    }

    /** @param array<string, array<int, int>> $impact */
    public function purge(SourceAuthorizationGrant $grant, array $impact): void
    {
        $country = $grant->country_code;
        $affectedRevisions = array_keys(array_filter($this->revisionReferences($country), fn (array $ids): bool => array_intersect($ids, $impact['warehouse']) !== []));
        BuiltInPipelineRun::query()->where('country_code', $country)
            ->where(fn ($query) => $query->whereIn('warehouse_dataset_version_id', $impact['warehouse'])
                ->orWhereIn('tabular_preparation_revision_id', $affectedRevisions))->update([
                    'status' => 'PURGED', 'output' => '[]', 'findings' => '[]', 'configuration' => '[]', 'statistics' => '[]',
                ]);
        TabularPreparationRevision::query()->where('country_code', $country)->whereIn('id', $affectedRevisions)->update([
            'status' => 'PURGED', 'configuration' => '[]',
        ]);
        foreach (GhedSubmissionPackage::query()->where('country_code', $country)->whereIn('id', $impact['ghed_submission'])->get() as $submission) {
            $this->removeFile('local', $submission->storage_identity);
            DB::table('ghed_submission_packages')->where('country_code', $country)->where('id', $submission->id)->update([
                'storage_identity' => null, 'status' => 'PURGED', 'mapping_report' => '[]', 'profile_snapshot' => '[]', 'release_manifest' => '[]',
            ]);
        }
        foreach (NationalReportArtifact::query()->where('country_code', $country)->whereIn('id', $impact['national_report'])->get() as $report) {
            $this->removeFile('local', $report->storage_identity);
            DB::table('national_report_artifacts')->where('country_code', $country)->where('id', $report->id)->update([
                'storage_identity' => null, 'status' => 'WITHDRAWN', 'release_manifest' => '[]', 'template_snapshot' => '[]',
            ]);
        }
        foreach (SimulatorRun::query()->where('country_code', $country)->whereIn('id', $impact['simulator_run'])->get() as $run) {
            DB::table('simulator_results')->where('country_code', $country)->where('simulator_run_id', $run->id)
                ->update(['payload' => '[]', 'lineage' => '[]']);
            DB::table('simulator_runs')->where('country_code', $country)->where('id', $run->id)->update([
                'baseline_manifest' => '[]', 'selected_cells' => '[]', 'external_inputs' => '[]', 'parameters' => '[]',
                'failure_details' => null, 'status' => 'FAILED', 'failure_code' => 'baseline_authorization_withdrawn',
                'failure_reason' => 'Source material purged after retention withdrawal.',
            ]);
        }
        foreach (StatisticalReleasePackage::query()->where('country_code', $country)->whereIn('id', $impact['release'])->get() as $package) {
            DB::table('release_package_items')->where('statistical_release_package_id', $package->id)->update(['lineage' => '[]']);
            DB::table('disclosure_clearances')->where('country_code', $country)->where('statistical_release_package_id', $package->id)
                ->update(['assessment' => '[]', 'source_terms' => '[]', 'transformation' => '[]', 'limitations' => '[]']);
            $manifest = collect($package->getAttribute('dependency_manifest') ?? [])->map(fn (array $entry): array => array_intersect_key($entry,
                array_flip(['type', 'id', 'version', 'period', 'geography', 'disease_code', 'disease_classification_version'])))->all();
            DB::table('statistical_release_packages')->where('country_code', $country)->where('id', $package->id)->update([
                'is_current' => false, 'included_outputs' => '[]', 'excluded_outputs' => '[]', 'quality_assessment' => '[]',
                'domain_gaps' => '[]', 'limitations' => '[]', 'methods' => '[]', 'adjustments' => '[]', 'provenance' => '[]',
                'dependency_manifest' => json_encode($manifest, JSON_THROW_ON_ERROR),
            ]);
        }
        foreach (DerivedIndicator::query()->where('country_code', $country)->whereIn('id', $impact['derived_indicator'])->get() as $indicator) {
            $dependencies = collect($indicator->getAttribute('dependency_manifest') ?? [])->map(fn (array $dependency): array => array_intersect_key($dependency,
                array_flip(['type', 'role', 'version', 'sha_account_id', 'reference_input_id'])))->all();
            DB::table('derived_indicators')->where('country_code', $country)->where('id', $indicator->id)->update([
                'value' => null, 'unrounded_value' => null, 'display_value' => null,
                'numerator_value' => null, 'denominator_value' => null, 'limitations' => '[]', 'lineage' => '[]',
                'dependency_manifest' => json_encode($dependencies, JSON_THROW_ON_ERROR),
            ]);
        }
        foreach (ShaAccount::query()->where('country_code', $country)->whereIn('id', $impact['sha_account'])->get() as $account) {
            DB::table('sha_account_rows')->where('sha_account_id', $account->id)
                ->update(['value' => null, 'lineage' => '[]']);
            DB::table('sha_balancing_adjustments')->where('sha_account_id', $account->id)
                ->update(['value' => null, 'assumptions' => '[purged]', 'lineage' => '[]']);
            DB::table('sha_reconciliation_checks')->where('sha_account_id', $account->id)
                ->update(['expected_value' => null, 'actual_value' => null, 'difference' => null, 'details' => null]);
            DB::table('sha_account_quality_findings')->where('sha_account_id', $account->id)
                ->update(['message' => '[purged]', 'details' => null]);
            $sourceLineage = collect($account->getAttribute('source_lineage') ?? [])->map(fn (array $source): array => array_intersect_key($source,
                array_flip(['exchange_version_id', 'version_number', 'dataset_key', 'selection_reason', 'staged_source_id', 'source_row_id', 'source_decision_id', 'source_checksum'])))->all();
            $account->update(['source_lineage' => $sourceLineage, 'mapping_lineage' => [], 'limitations' => []]);
        }
        foreach (ProcessingRun::query()->where('country_code', $country)->whereIn('id', $impact['processing_run'])->get() as $run) {
            DB::table('processing_runs')->where('country_code', $country)->where('id', $run->id)
                ->update(['results' => '[]', 'findings' => '[]', 'parameters' => '[]']);
        }
        DB::table('exchange_admission_reviews')->where('country_code', $country)
            ->whereIn('processing_run_id', $impact['processing_run'])->update(['findings' => '[]']);
        DB::table('exchange_admission_reviews')->where('country_code', $country)
            ->whereIn('built_in_pipeline_run_id', BuiltInPipelineRun::query()->where('country_code', $country)
                ->whereIn('warehouse_dataset_version_id', $impact['warehouse'])->select('id'))
            ->update(['findings' => '[]']);
        foreach (ExchangeDataset::query()->where('country_code', $country)->whereIn('id', $impact['exchange'])->get() as $dataset) {
            DB::table('exchange_datasets')->where('country_code', $country)->where('id', $dataset->id)
                ->update(['records' => '[]', 'metadata' => json_encode(['access_conditions' => $dataset->metadata['access_conditions']], JSON_THROW_ON_ERROR), 'is_current' => false]);
        }
    }

    /** @return array<int, list<int>> */
    private function revisionReferences(string $country): array
    {
        $references = [];
        foreach (TabularPreparationRevision::query()->where('country_code', $country)->orderBy('id')->get() as $revision) {
            $parent = $revision->configuration['copied_from_revision_id'] ?? null;
            $references[$revision->id] = [
                (int) $revision->reference_version_id,
                ...($parent === null ? [] : ($references[$parent] ?? [-1])),
            ];
        }

        return $references;
    }

    /** @param array<int, int> $versions @return list<int> */
    public function affectedRevisionIds(string $country, array $versions): array
    {
        return array_keys(array_filter($this->revisionReferences($country), fn (array $ids): bool => array_intersect($ids, $versions) !== []));
    }

    private function removeFile(string $disk, ?string $path): void
    {
        if ($path !== null && $path !== '' && Storage::disk($disk)->exists($path) && ! Storage::disk($disk)->delete($path)) {
            throw ValidationException::withMessages(['decision' => 'A derived output file could not be removed. Retry retention review.']);
        }
    }

    private function requiresIsolation(string $message): never
    {
        throw ValidationException::withMessages(['decision' => $message.' Keep the material quarantined until it is isolated.']);
    }
}
