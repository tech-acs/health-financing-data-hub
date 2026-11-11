<?php

namespace App\Services;

use App\Enums\DerivedIndicatorQualityStatus;
use App\Enums\GeographyLevel;
use App\Enums\PresentationModule;
use App\Models\DerivedIndicator;
use App\Models\Geography;
use App\Models\PresentationIndicatorFeature;
use App\Models\ReleasePackageItem;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Support\Collection;
use Spatie\SimpleExcel\SimpleExcelWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IndicatorExplorerService
{
    public function __construct(private readonly PresentationEvidenceService $evidence) {}

    /** @param array<string, mixed> $filters */
    public function query(?User $user, array $filters = [], string $operation = 'reuse'): IndicatorExplorerResult
    {
        $evidence = $this->evidence->resolve($user, PresentationModule::IndicatorExplorer, null, $operation);
        if (! $evidence->available || $evidence->package === null) {
            return new IndicatorExplorerResult(false, $evidence->reason ?? 'No discoverable indicators are available for this audience.', null, [], [], [], [], [], $evidence->unavailableReasons);
        }

        /** @var list<array{package: StatisticalReleasePackage, indicator: DerivedIndicator}> $discoverable */
        $discoverable = [];
        $packages = $evidence->packages !== [] ? $evidence->packages : [$evidence->package];
        foreach ($packages as $package) {
            if (! $package instanceof StatisticalReleasePackage) {
                continue;
            }
            $items = collect($package->items)->filter(fn (ReleasePackageItem $item): bool => $item->output_type === 'derived_indicator');
            foreach (PresentationIndicatorFeature::query()->with(['indicator.contract'])->where('statistical_release_package_id', $package->id)->whereIn('derived_indicator_id', $items->pluck('derived_indicator_id'))->get() as $feature) {
                if ($feature->indicator instanceof DerivedIndicator) {
                    $discoverable[] = ['package' => $package, 'indicator' => $feature->indicator];
                }
            }
        }
        $geographyCatalog = Geography::query()->where('is_active', true)->whereIn('code', collect($discoverable)->map(fn (array $entry): string => $entry['indicator']->geography)->unique())->get()->keyBy('code');
        $discoverable = array_values(array_filter($discoverable, fn (array $entry): bool => $this->geographyIsValid($entry['indicator'], $geographyCatalog)));
        $indicators = collect(array_map(fn (array $entry): DerivedIndicator => $entry['indicator'], $discoverable));
        $periods = $indicators->pluck('period')->filter()->unique()->sort()->values()->all();
        $geographies = $indicators->pluck('geography')->filter()->unique()->sort()->values()->all();
        $domains = $indicators->map(fn (DerivedIndicator $indicator): ?string => $indicator->contract?->getAttribute('domain'))->filter()->unique()->sort()->values()->all();
        $diseases = $indicators->pluck('disease_code')->filter()->unique()->sort()->values()->all();
        if ($indicators->isEmpty()) {
            return new IndicatorExplorerResult(false, 'No discoverable indicators are available for this audience.', $evidence->package, [], $periods, $geographies, $domains, []);
        }

        $rows = [];
        foreach ($discoverable as $entry) {
            $indicator = $entry['indicator'];
            if (! $this->matches($indicator->code, $filters['indicators'] ?? null)
                || ! $this->matches($indicator->period, $filters['period'] ?? null)
                || ! $this->matches($indicator->geography, $filters['geography'] ?? null)
                || ! $this->matches($indicator->contract?->getAttribute('domain'), $filters['domain'] ?? null)
                || ! $this->matches($indicator->disease_code, $filters['disease'] ?? null)) {
                continue;
            }
            $rows[] = [
                'code' => $indicator->code,
                'derived_indicator_id' => $indicator->derived_indicator_id,
                'result_version' => $indicator->result_version,
                'contract_version' => $indicator->contract_version,
                'title' => $indicator->contract?->getAttribute('title') ?? $indicator->code,
                'domain' => $indicator->contract?->getAttribute('domain'),
                'period' => $indicator->period,
                'geography' => $indicator->geography,
                'geography_id' => $geographyCatalog->get($indicator->geography)?->id,
                'geography_name' => $geographyCatalog->get($indicator->geography)?->name,
                'geography_level' => $this->geographyLevel($geographyCatalog->get($indicator->geography)),
                'disease_code' => $indicator->disease_code,
                'disease_classification_version' => $indicator->disease_classification_version,
                'value' => $indicator->display_value ?? $indicator->value,
                'underlying_value' => $indicator->unrounded_value,
                'display_precision' => $indicator->display_precision,
                'unit' => $indicator->unit,
                'data_type' => $indicator->data_type,
                'quality' => $indicator->getRawOriginal('quality_status'),
                'availability' => $indicator->is_restricted ? 'restricted' : ($indicator->getRawOriginal('quality_status') === DerivedIndicatorQualityStatus::Partial->value ? 'partial' : ($indicator->getRawOriginal('value') === null ? 'missing' : 'available')),
                'lineage' => $indicator->lineage ?? [],
                'limitations' => $indicator->limitations ?? [],
                'release' => $entry['package']->version,
                'release_id' => $entry['package']->id,
                'release_reference_period' => $entry['package']->reference_period,
            ];
        }

        return new IndicatorExplorerResult(true, null, $evidence->package, $rows, $periods, $geographies, $domains, $indicators->pluck('code')->unique()->sort()->values()->all(), $evidence->unavailableReasons, $diseases);
    }

    /** @param array<string, mixed> $filters */
    public function export(?User $user, array $filters = []): StreamedResponse
    {
        $result = $this->query($user, $filters, 'export');
        abort_unless($result->available, 404, $result->reason);
        $format = $filters['format'] ?? 'csv';

        if ($format === 'json') {
            return response()->streamDownload(function () use ($result): void {
                echo json_encode(['release' => $result->package?->version, 'rows' => $result->rows], JSON_THROW_ON_ERROR);
            }, 'indicator-explorer.json', ['Content-Type' => 'application/json']);
        }

        if ($format === 'xlsx') {
            $rows = collect($result->rows)->sortBy([
                ['code', 'asc'],
                ['period', 'asc'],
                ['geography', 'asc'],
                ['disease_code', 'asc'],
                ['release_id', 'asc'],
            ])->values();
            $filters = array_filter($filters, fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
            unset($filters['format']);
            $sorting = 'code, period, geography, disease_code, release_id ascending';
            $releases = $rows->map(fn (array $row): array => ['id' => $row['release_id'], 'version' => $row['release'], 'reference_period' => $row['release_reference_period']])->unique('id')->values()->all();

            return response()->streamDownload(function () use ($result, $rows, $filters, $sorting, $releases): void {
                $temporaryPath = tempnam(sys_get_temp_dir(), 'indicator-explorer-');
                $path = $temporaryPath.'.xlsx';
                try {
                    $writer = SimpleExcelWriter::create($path);
                    $writer->addHeader(['row_type', 'derived_indicator_id', 'result_version', 'contract_version', 'code', 'title', 'domain', 'period', 'geography', 'geography_id', 'geography_name', 'geography_level', 'disease_code', 'disease_classification_version', 'value', 'underlying_value', 'display_precision', 'unit', 'data_type', 'quality', 'availability', 'release', 'release_id', 'release_reference_period', 'lineage', 'limitations', 'filters', 'sorting', 'available_periods', 'available_geographies', 'available_domains', 'available_diseases', 'unavailable_reasons', 'releases']);
                    $writer->addRow(['row_type' => 'metadata', 'derived_indicator_id' => null, 'result_version' => null, 'contract_version' => null, 'code' => null, 'title' => null, 'domain' => null, 'period' => null, 'geography' => null, 'geography_id' => null, 'geography_name' => null, 'geography_level' => null, 'disease_code' => null, 'disease_classification_version' => null, 'value' => null, 'underlying_value' => null, 'display_precision' => null, 'unit' => null, 'data_type' => null, 'quality' => null, 'availability' => null, 'release' => implode(', ', array_column($releases, 'version')), 'release_id' => implode(', ', array_column($releases, 'id')), 'release_reference_period' => implode(', ', array_column($releases, 'reference_period')), 'lineage' => null, 'limitations' => null, 'filters' => json_encode($filters, JSON_THROW_ON_ERROR), 'sorting' => $sorting, 'available_periods' => json_encode($result->periods, JSON_THROW_ON_ERROR), 'available_geographies' => json_encode($result->geographies, JSON_THROW_ON_ERROR), 'available_domains' => json_encode($result->domains, JSON_THROW_ON_ERROR), 'available_diseases' => json_encode($result->diseases, JSON_THROW_ON_ERROR), 'unavailable_reasons' => implode(' ', $result->unavailableReasons), 'releases' => json_encode($releases, JSON_THROW_ON_ERROR)]);
                    foreach ($rows as $row) {
                        $writer->addRow(['row_type' => 'data', 'derived_indicator_id' => $row['derived_indicator_id'], 'result_version' => $row['result_version'], 'contract_version' => $row['contract_version'], 'code' => $row['code'], 'title' => $row['title'], 'domain' => $row['domain'], 'period' => $row['period'], 'geography' => $row['geography'], 'geography_id' => $row['geography_id'], 'geography_name' => $row['geography_name'], 'geography_level' => $row['geography_level'], 'disease_code' => $row['disease_code'], 'disease_classification_version' => $row['disease_classification_version'], 'value' => $row['value'], 'underlying_value' => $row['underlying_value'], 'display_precision' => $row['display_precision'], 'unit' => $row['unit'], 'data_type' => $row['data_type'], 'quality' => $row['quality'], 'availability' => $row['availability'], 'release' => $row['release'], 'release_id' => $row['release_id'], 'release_reference_period' => $row['release_reference_period'], 'lineage' => json_encode($row['lineage'], JSON_THROW_ON_ERROR), 'limitations' => json_encode($row['limitations'], JSON_THROW_ON_ERROR), 'filters' => null, 'sorting' => null, 'available_periods' => null, 'available_geographies' => null, 'available_domains' => null, 'available_diseases' => null, 'unavailable_reasons' => null, 'releases' => null]);
                    }
                    $writer->close();
                    readfile($path);
                } finally {
                    if (is_file($path)) {
                        unlink($path);
                    }
                    if (is_file($temporaryPath)) {
                        unlink($temporaryPath);
                    }
                }
            }, 'indicator-explorer.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
        }

        return response()->streamDownload(function () use ($result): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['code', 'title', 'domain', 'period', 'geography', 'geography_id', 'geography_name', 'geography_level', 'disease_code', 'disease_classification_version', 'value', 'unit', 'quality', 'release', 'release_id', 'lineage', 'limitations']);
            foreach ($result->rows as $row) {
                fputcsv($handle, [$row['code'], $row['title'], $row['domain'], $row['period'], $row['geography'], $row['geography_id'], $row['geography_name'], $row['geography_level'], $row['disease_code'], $row['disease_classification_version'], $row['value'], $row['unit'], $row['quality'], $row['release'], $row['release_id'], json_encode($row['lineage'], JSON_THROW_ON_ERROR), json_encode($row['limitations'], JSON_THROW_ON_ERROR)]);
            }
            fclose($handle);
        }, 'indicator-explorer.csv', ['Content-Type' => 'text/csv']);
    }

    private function matches(?string $value, mixed $filter): bool
    {
        if ($filter === null || $filter === '' || $filter === []) {
            return true;
        }

        return in_array($value, is_array($filter) ? $filter : [$filter], true);
    }

    private function geographyLevel(?Geography $geography): ?string
    {
        if ($geography === null) {
            return null;
        }
        $level = $geography->getAttribute('level');

        return ($level instanceof GeographyLevel ? $level : GeographyLevel::from((string) $level))->value;
    }

    /** @param Collection<string, Geography> $geographyCatalog */
    private function geographyIsValid(DerivedIndicator $indicator, Collection $geographyCatalog): bool
    {
        return $indicator->geography_id !== null && $geographyCatalog->get($indicator->geography)?->id === $indicator->geography_id;
    }
}
