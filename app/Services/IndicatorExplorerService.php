<?php

namespace App\Services;

use App\Enums\PresentationModule;
use App\Models\DerivedIndicator;
use App\Models\PresentationIndicatorFeature;
use App\Models\ReleasePackageItem;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IndicatorExplorerService
{
    public function __construct(private readonly PresentationEvidenceService $evidence) {}

    /** @param array<string, mixed> $filters */
    public function query(?User $user, array $filters = []): IndicatorExplorerResult
    {
        $evidence = $this->evidence->resolve($user, PresentationModule::IndicatorExplorer);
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
            $items = collect($package->items)->filter(fn ($item): bool => $item instanceof ReleasePackageItem && $item->output_type === 'derived_indicator');
            foreach (PresentationIndicatorFeature::query()->with(['indicator.contract'])->where('statistical_release_package_id', $package->id)->whereIn('derived_indicator_id', $items->pluck('derived_indicator_id'))->get() as $feature) {
                if ($feature->indicator instanceof DerivedIndicator) {
                    $discoverable[] = ['package' => $package, 'indicator' => $feature->indicator];
                }
            }
        }
        $indicators = collect(array_map(fn (array $entry): DerivedIndicator => $entry['indicator'], $discoverable));
        $periods = $indicators->pluck('period')->filter()->unique()->sort()->values()->all();
        $geographies = $indicators->pluck('geography')->filter()->unique()->sort()->values()->all();
        $domains = $indicators->map(fn (DerivedIndicator $indicator): ?string => $indicator->contract?->getAttribute('domain'))->filter()->unique()->sort()->values()->all();
        if ($indicators->isEmpty()) {
            return new IndicatorExplorerResult(false, 'No discoverable indicators are available for this audience.', $evidence->package, [], $periods, $geographies, $domains, []);
        }

        $rows = [];
        foreach ($discoverable as $entry) {
            $indicator = $entry['indicator'];
            if (! $this->matches($indicator->code, $filters['indicators'] ?? null)
                || ! $this->matches($indicator->period, $filters['period'] ?? null)
                || ! $this->matches($indicator->geography, $filters['geography'] ?? null)
                || ! $this->matches($indicator->contract?->getAttribute('domain'), $filters['domain'] ?? null)) {
                continue;
            }
            $rows[] = [
                'code' => $indicator->code,
                'title' => $indicator->contract?->getAttribute('title') ?? $indicator->code,
                'domain' => $indicator->contract?->getAttribute('domain'),
                'period' => $indicator->period,
                'geography' => $indicator->geography,
                'value' => $indicator->display_value ?? $indicator->value,
                'unit' => $indicator->unit,
                'data_type' => $indicator->data_type,
                'quality' => $indicator->getRawOriginal('quality_status'),
                'lineage' => $indicator->lineage ?? [],
                'limitations' => $indicator->limitations ?? [],
                'release' => $entry['package']->version,
                'release_id' => $entry['package']->id,
                'release_reference_period' => $entry['package']->reference_period,
            ];
        }

        return new IndicatorExplorerResult(true, null, $evidence->package, $rows, $periods, $geographies, $domains, $indicators->pluck('code')->unique()->sort()->values()->all(), $evidence->unavailableReasons);
    }

    /** @param array<string, mixed> $filters */
    public function export(?User $user, array $filters = []): StreamedResponse
    {
        $result = $this->query($user, $filters);
        abort_unless($result->available, 404, $result->reason);
        $format = $filters['format'] ?? 'csv';

        if ($format === 'json') {
            return response()->streamDownload(function () use ($result): void {
                echo json_encode(['release' => $result->package?->version, 'rows' => $result->rows], JSON_THROW_ON_ERROR);
            }, 'indicator-explorer.json', ['Content-Type' => 'application/json']);
        }

        return response()->streamDownload(function () use ($result): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['code', 'title', 'domain', 'period', 'geography', 'value', 'unit', 'quality', 'release', 'release_id', 'lineage', 'limitations']);
            foreach ($result->rows as $row) {
                fputcsv($handle, [$row['code'], $row['title'], $row['domain'], $row['period'], $row['geography'], $row['value'], $row['unit'], $row['quality'], $row['release'], $row['release_id'], json_encode($row['lineage'], JSON_THROW_ON_ERROR), json_encode($row['limitations'], JSON_THROW_ON_ERROR)]);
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
}
