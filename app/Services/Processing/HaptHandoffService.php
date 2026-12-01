<?php

namespace App\Services\Processing;

use App\Models\ProcessingRun;
use App\Models\ProcessingWorkflow;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class HaptHandoffService
{
    public const OUTPUT = 'hapt_rows';

    public function __construct(
        private readonly WarehouseCollectionService $lake,
        private readonly ProcessingMappingService $mappings,
        private readonly ProcessingWorkflowService $workflows,
    ) {}

    /** @return Collection<int, WarehouseDatasetVersion> */
    public function inputs(User $actor): Collection
    {
        return WarehouseDatasetVersion::query()->with('edition.series.dataSource')
            ->where('country_code', $actor->country_code)->whereIn('format', ['CSV', 'XLSX'])
            ->whereNotNull('source_authorization_grant_id')->latest('id')->limit(200)->get()
            ->filter(function (WarehouseDatasetVersion $version) use ($actor): bool {
                try {
                    $this->lake->authorizeProcessing($actor, $version);

                    return true;
                } catch (AuthorizationException|HttpException|ValidationException) {
                    return false;
                }
            })->values();
    }

    /** @param array<string, mixed> $attributes */
    public function configure(User $actor, int $versionId, array $attributes): ProcessingWorkflow
    {
        Gate::forUser($actor)->authorize('manage:ingestion-pipelines');
        $version = $this->lake->processingVersion($actor, $versionId);
        $this->lake->authorizeProcessing($actor, $version);
        if (! in_array($version->format, ['CSV', 'XLSX'], true) || $version->source_authorization_grant_id === null) {
            throw ValidationException::withMessages(['version' => 'Select an authorized CSV or XLSX lake original for independent admission.']);
        }
        $data = Validator::make($attributes, [
            'name' => ['required', 'string', 'max:255'],
            'target_series' => ['required', 'alpha_dash:ascii', 'lowercase', 'max:100'],
            'amount_column' => ['required', 'string', 'max:100'],
            'currency_column' => ['required', 'string', 'max:100', 'different:amount_column'],
            'budget_column' => ['required', 'string', 'max:100', 'different:amount_column', 'different:currency_column'],
            'data_type' => ['required', 'string', 'max:100'],
            'collection_method' => ['required', 'string', 'max:100'],
        ])->validate();
        $records = $this->lake->processingRecords($actor, $version);
        $columns = array_keys($records[0]['record'] ?? []);
        if ($records === [] || array_diff([$data['amount_column'], $data['currency_column'], $data['budget_column']], $columns) !== []) {
            throw ValidationException::withMessages(['columns' => 'The selected original must contain all three mapped columns and at least one row.']);
        }
        $manifest = $version->getAttribute('pipeline_manifest');
        $descriptions = collect(is_array($manifest) ? ($manifest['field_descriptions'] ?? []) : [])->keyBy('name');
        $targets = [
            'amount_column' => ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Expenditure amount'],
            'currency_column' => ['name' => 'currency', 'type' => 'string', 'meaning' => 'Expenditure currency'],
            'budget_column' => ['name' => 'budget_line', 'type' => 'string', 'meaning' => 'Source budget line'],
        ];
        $fields = [];
        $mappingFields = [];
        foreach ($targets as $key => $target) {
            $description = $descriptions->get($data[$key]);
            $mappingFields[] = [
                'source' => $data[$key], 'target' => $target['name'], 'required' => true,
                ...(! is_array($description) || ! filled($description['meaning'] ?? null) ? [] : [
                    'source_meaning' => $description['meaning'],
                    'target_meaning' => $target['meaning'],
                    'meaning_resolution' => 'Explicit HAPT handoff field binding reviewed by the processing manager.',
                ]),
            ];
            $fields[] = $target;
        }
        $mapping = $this->mappings->configure($actor, ['name' => $data['name'].' HAPT field bindings', 'fields' => $mappingFields]);
        $source = $version->edition->series->dataSource;

        return $this->workflows->configure($actor, [
            'name' => 'HAPT handoff: '.$data['name'],
            'inputs' => [['name' => 'source', 'source' => 'warehouse', 'default_version_id' => $version->id]],
            'steps' => [['type' => 'map', 'input' => 'source', 'output' => self::OUTPUT, 'mapping_id' => $mapping->id]],
            'outputs' => [self::OUTPUT],
            'exchange' => [self::OUTPUT => [
                'dataset_key' => $data['target_series'], 'name' => $data['name'],
                'coverage' => $version->edition->coverage, 'requires_review' => true, 'fields' => $fields,
                'handoff' => [
                    'kind' => 'hapt', 'source_id' => $source->id, 'source_name' => $source->name,
                    'data_type' => $data['data_type'], 'collection_method' => $data['collection_method'],
                    'guide_status' => 'unverified',
                ],
            ]],
        ]);
    }

    public function execute(User $actor, ProcessingWorkflow $workflow): ProcessingRun
    {
        abort_unless($this->isHaptWorkflow($workflow), 404);

        return $this->workflows->execute($actor, $workflow, ['source' => $workflow->inputs[0]['default_version_id']]);
    }

    public function isHaptWorkflow(ProcessingWorkflow $workflow): bool
    {
        $contracts = $workflow->getAttribute('exchange');

        return is_array($contracts) && ($contracts[self::OUTPUT]['handoff']['kind'] ?? null) === 'hapt'
            && count($workflow->inputs) === 1 && count($workflow->steps) === 1
            && $workflow->steps[0]['type'] === 'map';
    }
}
