<?php

declare(strict_types=1);

use App\Enums\SourcePeriodType;
use App\Enums\SourceSubmissionStatus;
use App\Models\DataSource;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceIngestionPipeline;
use App\Models\SourceSubmission;
use App\Models\StagedSource;
use App\Models\AccountingRound;
use App\Http\Middleware\PersistAccountingRound;
use App\Services\CrossWalkService;
use App\Services\Warehouse\SourceIngestionPipelineService;
use App\Services\Warehouse\SourceSubmissionService;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

new class extends Component
{
    use WithFileUploads;

    public string $view = 'index';

    public ?string $successMessage = null;

    public ?string $warningMessage = null;

    public ?string $transformationMessage = null;

    /** @var array<int, array{source_row_id: int, source_label: string, reason: string}> */
    public array $transformationErrors = [];

    public $file = null;

    public string $payload = '';

    public ?int $grantId = null;

    public ?int $dataSourceId = null;

    public string $publisher = '';

    public string $sourceName = '';

    public string $sourceSystem = '';

    /** @var array<int, string> */
    public array $concepts = [];

    /** @var array<int, string> */
    public array $periods = [];

    /** @var array<int, string> */
    public array $geographies = [];

    public string $vintage = '';

    public string $periodType = '';

    public string $extractedAt = '';

    public string $contact = '';

    public string $provenanceUri = '';

    public ?int $correctsSubmissionId = null;

    private SourceSubmissionService $submissionService;

    private CrossWalkService $crossWalkService;

    public function boot(SourceSubmissionService $submissionService, CrossWalkService $crossWalkService): void
    {
        $this->submissionService = $submissionService;
        $this->crossWalkService = $crossWalkService;
    }

    public function mount(): void
    {
        if (request()->routeIs('workspace.sources.create')) {
            $this->view = 'create';
        }
    }

    public function updatedDataSourceId(): void
    {
        $this->grantId = null;
        $this->publisher = '';
        $this->sourceName = '';
        $this->sourceSystem = '';
        $this->concepts = [];
        $this->periods = [];
        $this->geographies = [];
        $this->contact = '';
    }

    public function create(): void
    {
        $this->authorize('create', SourceSubmission::class);
        $this->resetValidation();
        $this->successMessage = null;
        $this->warningMessage = null;
        $this->view = 'create';
    }

    public function updatedGrantId(): void
    {
        $grant = $this->grants->firstWhere('id', $this->grantId);
        $this->sourceSystem = (string) ($grant?->dataSource?->code ?? '');
        $this->publisher = (string) ($grant?->sourceOwner?->name ?? '');
        $this->sourceName = (string) ($grant?->source_name ?? '');
        $this->concepts = [];
        $this->periods = [];
        $this->geographies = [];
        if ($this->contact === '') {
            $this->contact = (string) ($grant?->sourceOwner?->contact ?? '');
        }
    }

    public function index(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->successMessage = null;
        $this->warningMessage = null;
        $this->view = 'index';
    }

    public function correct(int $submissionId): void
    {
        $this->authorize('create', SourceSubmission::class);
        $submission = SourceSubmission::query()
            ->whereBelongsTo(auth()->user(), 'submitter')
            ->where('status', SourceSubmissionStatus::Quarantined)
            ->findOrFail($submissionId);
        foreach ($submission->concepts ?? [] as $concept) {
            abort_if(app(\App\Services\SourceAuthorizationGrantService::class)->isUseWithdrawn((int) $submission->source_authorization_grant_id,
                ['concept' => $concept, 'period' => $submission->period, 'geography' => $submission->geography], 'access'), 403);
        }
        /** @var array<string, mixed> $metadata */
        $metadata = is_array($submission->getAttribute('raw_metadata')) ? $submission->getAttribute('raw_metadata') : [];

        $this->resetValidation();
        $this->warningMessage = null;
        $this->successMessage = null;
        $this->correctsSubmissionId = $submission->id;
        $this->dataSourceId = isset($metadata['data_source_id']) ? (int) $metadata['data_source_id'] : null;
        $this->grantId = isset($metadata['grant_id']) ? (int) $metadata['grant_id'] : null;
        $this->publisher = (string) ($metadata['publisher'] ?? '');
        $this->sourceName = (string) ($metadata['source_name'] ?? '');
        $this->sourceSystem = (string) ($metadata['source_system'] ?? '');
        $concepts = $metadata['concepts'] ?? [];
        $this->concepts = is_array($concepts) ? implode(', ', array_map('strval', $concepts)) : (is_scalar($concepts) ? (string) $concepts : '');
        $this->periods = filled($metadata['period'] ?? null) ? [(string) $metadata['period']] : [];
        $this->geographies = filled($metadata['geography'] ?? null) ? [(string) $metadata['geography']] : [];
        $this->vintage = (string) ($metadata['vintage'] ?? '');
        $this->periodType = (string) ($metadata['period_type'] ?? '');
        $this->extractedAt = (string) ($metadata['extracted_at'] ?? '');
        $this->contact = (string) ($metadata['contact'] ?? '');
        $this->provenanceUri = (string) ($metadata['provenance_uri'] ?? '');
        $this->payload = (string) ($submission->payload_content ?? '');
        $this->file = null;
        $this->view = 'create';
    }

    public function transform(int $stagedSourceId): void
    {
        $stagedSource = StagedSource::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($stagedSourceId);
        $round = AccountingRound::query()->where('status', 'OPEN')->findOrFail((int) session(PersistAccountingRound::SESSION_KEY));
        $result = $this->crossWalkService->transformDataset($stagedSource, auth()->user(), $round);

        $this->transformationMessage = $result['facts_created'].' canonical fact(s) created from '.$result['rows_mapped'].' mapped row(s).';
        $this->transformationErrors = $result['errors'];
    }

    public function submit(): void
    {
        $this->authorize('create', SourceSubmission::class);

        $this->validate([
            'concepts' => ['required', 'array', 'min:1'],
            'periods' => ['required', 'array', 'size:1'],
            'geographies' => ['required', 'array', 'size:1'],
        ]);

        $submission = $this->submissionService->create(auth()->user(), [
            'data_source_id' => $this->dataSourceId,
            'country_code' => config('health_financing.instance.country_code'),
            'grant_id' => $this->grantId,
            'publisher' => $this->publisher,
            'source_name' => $this->sourceName,
            'source_system' => $this->sourceSystem,
            'concepts' => $this->concepts,
            'period' => $this->periods[0],
            'period_type' => $this->periodType,
            'geography' => $this->geographies[0],
            'vintage' => $this->vintage,
            'extracted_at' => $this->extractedAt,
            'contact' => $this->contact,
            'provenance_uri' => $this->provenanceUri,
            'payload' => $this->payload,
            'corrects_submission_id' => $this->correctsSubmissionId,
        ], $this->file);

        $this->resetForm();
        $this->successMessage = $submission->getRawOriginal('status') === SourceSubmissionStatus::Staged->value ? 'Source dataset submitted and staged successfully.' : null;
        $this->warningMessage = $submission->getRawOriginal('status') === SourceSubmissionStatus::Quarantined->value ? 'Data submission quarantined. Review the recorded findings before correcting it.' : null;
        $this->view = 'index';
    }

    #[Computed]
    public function grants()
    {
        $user = auth()->user();

        return SourceAuthorizationGrant::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'ACTIVE')
            ->when($this->dataSourceId !== null, fn ($query) => $query->where('data_source_id', $this->dataSourceId))
            ->whereHas('authorizedUsers', fn ($query) => $query->whereKey($user->id))
            ->with(['sourceOwner', 'dataSource.provider'])
            ->latest()
            ->limit(100)
            ->get();
    }

    #[Computed]
    public function submissions()
    {
        $user = auth()->user();
        $canViewAll = $user->hasRole('administrator') && $user->hasPermissionTo('manage:source-grants');

        return SourceSubmission::query()
            ->with(['sourceOwner', 'submitter', 'duplicateOf', 'correctedSubmission', 'stagedSource.ingestionPipeline'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(! $canViewAll, fn ($query) => $query->whereBelongsTo($user, 'submitter'))
            ->latest()
            ->limit(100)
            ->get();
    }

    #[Computed]
    public function dataSources()
    {
        return DataSource::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'ACTIVE')
            ->with('provider')
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function activePipeline(): ?SourceIngestionPipeline
    {
        if ($this->dataSourceId === null) {
            return null;
        }

        return SourceIngestionPipeline::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('data_source_id', $this->dataSourceId)
            ->where('status', 'ACTIVE')
            ->with('steps')
            ->latest('id')
            ->first();
    }

    public function runPipeline(SourceIngestionPipelineService $pipelineService): void
    {
        $this->authorize('create', SourceSubmission::class);
        $this->validate([
            'dataSourceId' => ['required', 'integer'],
            'grantId' => ['required', 'integer'],
            'concepts' => ['required', 'array', 'min:1'],
            'periods' => ['required', 'array', 'size:1'],
            'geographies' => ['required', 'array', 'size:1'],
            'vintage' => ['required', 'string'],
            'periodType' => ['required', Rule::enum(SourcePeriodType::class)],
            'extractedAt' => ['required', 'date'],
            'provenanceUri' => ['required', 'url'],
        ]);

        $pipeline = $this->activePipeline;
        if ($pipeline === null) {
            throw ValidationException::withMessages(['dataSourceId' => 'The selected data source has no active ingestion pipeline.']);
        }

        $firstAdapter = $pipeline->steps->first()?->adapter_key;
        if (! in_array($firstAdapter, ['api_pull', 'sftp_pickup'], true)) {
            throw ValidationException::withMessages(['pipeline' => 'The selected pipeline requires a source file upload.']);
        }

        $submission = $pipelineService->run(auth()->user(), $pipeline, [
            'grant_id' => $this->grantId,
            'concepts' => $this->concepts,
            'period' => $this->periods[0],
            'geography' => $this->geographies[0],
            'vintage' => $this->vintage,
            'period_type' => $this->periodType,
            'extracted_at' => $this->extractedAt,
            'provenance_uri' => $this->provenanceUri,
        ]);

        $this->resetForm();
        $this->successMessage = $submission->wasRecentlyCreated && $submission->getRawOriginal('status') === SourceSubmissionStatus::Staged->value
            ? 'Source dataset retrieved and staged successfully ('.$submission->submission_id.').'
            : null;
        $this->warningMessage = ! $submission->wasRecentlyCreated
            ? 'No new source data was found. The existing staged submission ('.$submission->submission_id.') was reused.'
            : ($this->successMessage === null ? 'The retrieved submission requires review before staging.' : null);
        $this->view = 'index';
    }

    #[Computed]
    public function corrections()
    {
        return SourceSubmission::query()
            ->whereBelongsTo(auth()->user(), 'submitter')
            ->where('status', SourceSubmissionStatus::Quarantined)
            ->latest()
            ->limit(100)
            ->get();
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', SourceSubmission::class);

        return $this->view();
    }

    /** @return array<int, string> */
    private function normalizeList(string $value): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,\r\n]+/', $value) ?: [])));
    }

    private function resetForm(): void
    {
        $this->reset('file', 'payload', 'grantId', 'dataSourceId', 'publisher', 'sourceName', 'sourceSystem', 'concepts', 'periods', 'geographies', 'vintage', 'periodType', 'extractedAt', 'contact', 'provenanceUri', 'correctsSubmissionId');
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data Ingestion'], ['label' => 'Sources'], ['label' => $view === 'index' ? 'Source datasets' : 'Add source dataset']]" />
    @if ($view === 'index')
        <x-layout.page-header eyebrow="Data Ingestion" title="Source datasets" description="Submit governed source datasets and review their staged intake records.">
            <x-slot name="actions"><x-ui.button :href="route('workspace.sources.create')"><x-ui.icon name="plus" size="4" /> Add source dataset</x-ui.button></x-slot>
        </x-layout.page-header>
        @if ($successMessage)<x-ui.alert variant="success" title="Source dataset submitted">{{ $successMessage }}</x-ui.alert>@endif
        @if ($warningMessage)<x-ui.alert variant="warning" title="Review required">{{ $warningMessage }}</x-ui.alert>@endif
        @if ($transformationMessage)<x-ui.alert :variant="count($transformationErrors) > 0 ? 'warning' : 'success'" title="Transformation result">{{ $transformationMessage }}</x-ui.alert>@endif
        <x-ui.panel title="Data-submission intake workspace" description="Staged source datasets remain linked to their authorization grant and submitting actor.">
            @if ($this->submissions->isEmpty())
                <x-ui.empty-state title="No data submissions yet" description="Accepted data submissions will appear here with their status, identity, and checksum." icon="sources" />
            @else
                <x-data.table><table class="min-w-full divide-y divide-border text-left"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Source</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Lineage</th><th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Actions</th></tr></thead><tbody class="divide-y divide-border">
                    @foreach ($this->submissions as $submission)
                        <tr wire:key="submission-{{ $submission->id }}"><td class="px-5 py-4"><p class="text-sm font-semibold text-foreground">{{ $submission->source_name ?? 'Incomplete source submission' }}</p><p class="mt-1 text-xs text-muted">{{ $submission->publisher ?? 'Publisher not recorded' }} · {{ $submission->period ?? 'Period not recorded' }}</p></td><td class="px-5 py-4"><x-ui.badge :variant="$submission->status->value === 'STAGED' ? 'success' : 'warning'">{{ $submission->status->value }}</x-ui.badge>@if ($submission->findings)<p class="mt-1 text-xs text-warning">{{ count($submission->findings) }} finding(s)</p>@endif</td><td class="px-5 py-4 text-xs text-muted">@if ($submission->stagedSource)<p class="font-medium text-foreground">{{ $submission->stagedSource->original_filename ?? 'Preserved source payload' }}</p><p class="mt-1">{{ $submission->stagedSource->adapter_name }} {{ $submission->stagedSource->adapter_version }} · staged {{ $submission->stagedSource->staged_at?->toFormattedDateString() }}</p><p class="mt-1">{{ $submission->source_system ?? 'Source system not recorded' }} · {{ $submission->provenance_uri }}</p><details class="mt-2"><summary class="cursor-pointer font-semibold text-primary">Technical lineage</summary><p class="mt-1 break-all">Submission ID: {{ $submission->submission_id }}<br>Staged source ID: {{ $submission->stagedSource->staged_source_id }}</p></details>@else<p>{{ $submission->provenance_uri ?? 'Provenance not recorded' }}</p><details class="mt-2"><summary class="cursor-pointer font-semibold text-primary">Technical submission ID</summary><p class="mt-1 break-all">{{ $submission->submission_id }}</p></details>@endif</td><td class="px-5 py-4 text-right">@if ($submission->stagedSource)<x-ui.button size="sm" type="button" wire:click="transform({{ $submission->stagedSource->id }})">Transform</x-ui.button>@elseif ($submission->status->value === 'QUARANTINED' && $submission->submitted_by_user_id === auth()->id())<x-ui.button size="sm" variant="secondary" type="button" wire:click="correct({{ $submission->id }})">Correct</x-ui.button>@else<span class="text-xs text-muted">No action</span>@endif</td></tr>
                    @endforeach
                </tbody></table></x-data.table>
            @endif
        </x-ui.panel>
    @else
        <x-layout.page-header eyebrow="Data Ingestion" title="Add source dataset" description="Submit a governed source dataset with its required metadata and provenance."><x-slot name="actions"><x-ui.button type="button" variant="secondary" wire:click="index"><x-ui.icon name="arrow-left" size="4" /> Back to source datasets</x-ui.button></x-slot></x-layout.page-header>
        <x-ui.panel title="Data submission" description="Select the registered data source and authorization grant, then submit the payload required by its ingestion pipeline.">
            <form wire:submit="submit" class="space-y-6">
                <div class="grid gap-4 md:grid-cols-2"><x-ui.select id="data-source-id" label="Data source" wire:model.live="dataSourceId" required><option value="">Select a data source</option>@foreach ($this->dataSources as $dataSource)<option value="{{ $dataSource->id }}">{{ $dataSource->name }} · {{ $dataSource->code }}</option>@endforeach</x-ui.select><x-ui.select id="grant-id" label="Active authorization grant" wire:model.live="grantId" required><option value="">Select an authorized grant</option>@foreach ($this->grants as $grant)<option value="{{ $grant->id }}">{{ $grant->name }} · {{ $grant->dataSource?->code }} ({{ $grant->sourceOwner->name }})</option>@endforeach</x-ui.select></div>
                <div class="grid gap-4 md:grid-cols-3">
                    <x-ui.tag-select id="submission-concepts" label="Concept coverage" property="concepts" :groups="['' => collect($this->grants->firstWhere('id', $grantId)?->concepts ?? [])->map(fn ($concept): array => ['value' => (string) $concept, 'label' => (string) $concept])->all()]" required />
                    <x-ui.tag-select id="submission-periods" label="Reporting period" property="periods" :groups="['' => collect($this->grants->firstWhere('id', $grantId)?->periods ?? [])->map(fn ($period): array => ['value' => (string) $period, 'label' => (string) $period])->all()]" hint="Select exactly one period." required />
                    <x-ui.tag-select id="submission-geographies" label="Geography" property="geographies" :groups="['' => collect($this->grants->firstWhere('id', $grantId)?->geographies ?? [])->map(fn ($geography): array => ['value' => (string) $geography, 'label' => (string) $geography])->all()]" hint="Select exactly one geography." required />
                </div>
                <div class="grid gap-4 md:grid-cols-2"><x-ui.input id="vintage" label="Vintage" wire:model="vintage" required /><x-ui.input id="provenance-uri" label="Provenance URI" type="url" wire:model="provenanceUri" required /><x-ui.select id="period-type" label="Period type" wire:model="periodType" required><option value="">Select period type</option>@foreach (SourcePeriodType::cases() as $type)<option value="{{ $type->value }}">{{ str($type->value)->replace('_', ' ')->headline() }}</option>@endforeach</x-ui.select><x-ui.input id="extracted-at" label="Source extracted at" type="datetime-local" wire:model="extractedAt" required hint="Enter the source's extraction time, not the collection time." /></div>
                @if ($this->activePipeline)
                    <div class="rounded-md border border-border bg-surface-muted p-4"><p class="text-xs font-semibold uppercase tracking-wider text-muted">Active ingestion pipeline</p><p class="mt-1 font-medium text-foreground">{{ $this->activePipeline->name }} · {{ $this->activePipeline->version }}</p><p class="mt-1 text-xs text-muted">First adapter: {{ str($this->activePipeline->steps->first()?->adapter_key ?? 'unavailable')->replace('_', ' ')->headline() }}</p></div>
                    @if (in_array($this->activePipeline->steps->first()?->adapter_key, ['api_pull', 'sftp_pickup'], true))
                        <div class="flex justify-end"><x-ui.button type="button" wire:click="runPipeline" wire:loading.attr="disabled" wire:target="runPipeline"><span wire:loading.remove wire:target="runPipeline">Run pipeline</span><span wire:loading wire:target="runPipeline">Running...</span></x-ui.button></div>
                    @else
                        <div><x-ui.input id="source-file" label="Source file" type="file" wire:model="file" accept=".csv,.json,.xlsx" required /><p wire:loading wire:target="file" class="text-xs text-muted">Uploading source file...</p></div><div class="flex justify-end"><x-ui.button type="submit">Upload source dataset</x-ui.button></div>
                    @endif
                @else
                    <x-ui.empty-state title="Select a data source with an active pipeline" description="The source dataset can be submitted once an active ingestion pipeline is available." icon="sources" />
                @endif
            </form>
        </x-ui.panel>
    @endif
</div>
