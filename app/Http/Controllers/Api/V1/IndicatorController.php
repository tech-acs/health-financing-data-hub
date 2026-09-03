<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\IndicatorResource;
use App\Models\SdmxMappingProfile;
use App\Services\IndicatorExplorerResult;
use App\Services\IndicatorExplorerService;
use App\Services\SdmxMappingProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IndicatorController extends Controller
{
    public function __construct(private readonly IndicatorExplorerService $explorer, private readonly SdmxMappingProfileService $profiles) {}

    public function sdmx(Request $request): StreamedResponse|JsonResponse
    {
        $filters = $request->validate(['period' => ['sometimes', 'string', 'max:100'], 'geography' => ['sometimes', 'string', 'max:100'], 'indicators' => ['sometimes', 'array'], 'indicators.*' => ['string', 'max:100'], 'profile' => ['sometimes', 'string', 'max:100']]);
        $profile = SdmxMappingProfile::query()->where('status', 'ACTIVE')->when(isset($filters['profile']), fn ($query) => $query->where('version', $filters['profile']))->latest('activated_at')->first();
        abort_unless($profile !== null, 404, 'No active SDMX mapping profile is available.');
        $result = $this->explorer->query($request->user(), $filters);
        if (! $result->available) {
            return response()->json(['message' => $result->reason], 404);
        }
        $mapping = $profile->mappingDefinition();
        $codelists = $profile->codelistDefinitions();
        $this->profiles->validateMapping($mapping, $codelists);
        $rows = $result->rows;
        foreach ($rows as $row) {
            foreach ($codelists as $column => $values) {
                $field = $mapping['attributes'][$column] ?? $mapping['dimensions'][$column] ?? null;
                $value = $field === 'value' ? $row['value'] : ($field === null ? null : ($row[$field] ?? null));
                if ($value !== null && ! in_array((string) $value, $values, true)) {
                    return response()->json(['message' => 'The indicator result contains a value outside the configured codelist.'], 422);
                }
            }
        }

        return response()->streamDownload(function () use ($profile, $result, $rows, $mapping): void {
            $handle = fopen('php://output', 'w');
            $columns = ['REF_AREA', 'INDICATOR', 'TIME_PERIOD', 'OBS_VALUE', ...array_keys($mapping['attributes'] ?? []), 'RELEASE_VERSION', 'MAPPING_PROFILE_VERSION'];
            fputcsv($handle, array_values(array_unique($columns)));
            foreach ($rows as $row) {
                $values = ['REF_AREA' => $row['geography'], 'INDICATOR' => $row['code'], 'TIME_PERIOD' => $row['period'], 'OBS_VALUE' => $row['value']];
                foreach ($mapping['attributes'] ?? [] as $column => $field) {
                    $values[$column] = $field === 'value' ? $row['value'] : ($row[$field] ?? null);
                }
                $values['RELEASE_VERSION'] = $result->package?->version;
                $values['MAPPING_PROFILE_VERSION'] = $profile->version;
                fputcsv($handle, array_map(fn (string $column): mixed => $values[$column] ?? null, array_values(array_unique($columns))));
            }
            fclose($handle);
        }, 'indicators.sdmx.csv', ['Content-Type' => 'text/csv']);
    }

    public function __invoke(Request $request): JsonResponse|StreamedResponse|AnonymousResourceCollection
    {
        $filters = $request->validate([
            'indicators' => ['sometimes', 'array'],
            'indicators.*' => ['string', 'max:100'],
            'period' => ['sometimes', 'string', 'max:100'],
            'geography' => ['sometimes', 'string', 'max:100'],
            'domain' => ['sometimes', 'string', 'max:100'],
            'disease' => ['sometimes', 'string', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'format' => ['sometimes', 'in:json,csv'],
        ]);

        $result = $this->explorer->query($request->user(), $filters);
        if (! $result->available) {
            $status = $request->user() === null && str_contains((string) $result->reason, 'Sign-in')
                ? 401
                : ($request->user() !== null && (str_contains((string) $result->reason, 'permission')
                    || str_contains((string) $result->reason, 'verification')
                    || str_contains((string) $result->reason, 'configured country')) ? 403 : 404);

            return response()->json(['message' => $result->reason], $status);
        }

        $rows = collect($result->rows)->sortBy([
            ['code', 'asc'],
            ['period', 'asc'],
            ['geography', 'asc'],
            ['disease_code', 'asc'],
            ['release_id', 'asc'],
        ])->values();
        $perPage = (int) ($filters['per_page'] ?? 25);
        $page = (int) ($filters['page'] ?? 1);
        $paginator = new LengthAwarePaginator($rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        if (($filters['format'] ?? 'json') === 'csv' || $request->routeIs('api.v1.indicators.csv')) {
            return $this->csv($paginator, $result);
        }

        $releases = $rows->map(fn (array $row): array => [
            'id' => $row['release_id'],
            'version' => $row['release'],
            'reference_period' => $row['release_reference_period'],
        ])->unique('id')->values()->all();

        return IndicatorResource::collection($paginator)->additional(['meta' => [
            'releases' => $releases,
            'available_periods' => $result->periods,
            'available_geographies' => $result->geographies,
            'available_domains' => $result->domains,
            'available_diseases' => $result->diseases,
            'unavailable_reasons' => $result->unavailableReasons,
        ]]);
    }

    private function csv(LengthAwarePaginator $paginator, IndicatorExplorerResult $result): StreamedResponse
    {
        return response()->streamDownload(function () use ($paginator): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['code', 'title', 'domain', 'period', 'geography', 'geography_id', 'geography_name', 'geography_level', 'disease_code', 'disease_classification_version', 'value', 'unit', 'data_type', 'quality', 'limitations', 'lineage', 'release_id', 'release_version', 'release_reference_period']);
            foreach ($paginator->items() as $row) {
                fputcsv($handle, [$row['code'], $row['title'], $row['domain'], $row['period'], $row['geography'], $row['geography_id'], $row['geography_name'], $row['geography_level'], $row['disease_code'], $row['disease_classification_version'], $row['value'], $row['unit'], $row['data_type'], $row['quality'], json_encode($row['limitations'], JSON_THROW_ON_ERROR), json_encode($row['lineage'], JSON_THROW_ON_ERROR), $row['release_id'], $row['release'], $row['release_reference_period']]);
            }
            fclose($handle);
        }, 'indicators.csv', ['Content-Type' => 'text/csv']);
    }
}
