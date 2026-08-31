<?php

declare(strict_types=1);

use App\Enums\CurrencyBasis;
use App\Enums\SourceFormat;
use App\Enums\SourcePeriodType;
use App\Enums\SourceSubmissionChannel;
use App\Enums\SourceSubmissionStatus;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceSubmission;
use App\Models\StagedSource;
use App\Services\CrossWalkService;
use App\Services\SourceSubmissionService;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

new class extends Component
{
    use WithFileUploads;

    public string $view = 'index';

    public ?string $successMessage = null;

    public ?string $warningMessage = null;

    public ?string $transformationMessage = null;

    /** @var array<int, array{source_row_id: int, source_label: string, reason: string}> */
    public array $transformationErrors = [];

    public string $channel = 'file';

    public $file = null;

    public string $payload = '';

    public ?int $grantId = null;

    public string $publisher = '';

    public string $sourceName = '';

    public string $sourceSystem = '';

    public string $concepts = '';

    public string $period = '';

    public string $periodType = 'calendar_year';

    public string $geography = '';

    public string $format = '';

    public string $units = '';

    public string $currencyBasis = '';

    public string $vintage = '';

    public string $extractedAt = '';

    public string $contact = '';

    public string $provenanceUri = '';

    public string $externalReference = '';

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
        $this->extractedAt = now()->format('Y-m-d\TH:i');
        if (request()->routeIs('workspace.sources.create')) {
            $this->view = 'create';
        }
    }

    public function create(): void
    {
        $this->authorize('create', SourceSubmission::class);
        $this->resetValidation();
        $this->successMessage = null;
        $this->warningMessage = null;
        $this->extractedAt = now()->format('Y-m-d\TH:i');
        $this->view = 'create';
    }

    public function updatedGrantId(): void
    {
        $grant = $this->grants->firstWhere('id', $this->grantId);
        $this->sourceSystem = (string) ($grant?->dataSource?->code ?? '');
        $this->publisher = (string) ($grant?->sourceOwner?->name ?? '');
        $this->sourceName = (string) ($grant?->source_name ?? '');
        $this->concepts = (string) (($grant?->concepts ?? [])[0] ?? '');
        $this->period = (string) (($grant?->periods ?? [])[0] ?? '');
        $this->geography = (string) (($grant?->geographies ?? [])[0] ?? '');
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
        /** @var array<string, mixed> $metadata */
        $metadata = is_array($submission->getAttribute('raw_metadata')) ? $submission->getAttribute('raw_metadata') : [];

        $this->resetValidation();
        $this->warningMessage = null;
        $this->successMessage = null;
        $this->correctsSubmissionId = $submission->id;
        $this->channel = $metadata['channel'] ?? SourceSubmissionChannel::File->value;
        $this->grantId = isset($metadata['grant_id']) ? (int) $metadata['grant_id'] : null;
        $this->publisher = (string) ($metadata['publisher'] ?? '');
        $this->sourceName = (string) ($metadata['source_name'] ?? '');
        $this->sourceSystem = (string) ($metadata['source_system'] ?? '');
        $concepts = $metadata['concepts'] ?? [];
        $this->concepts = is_array($concepts) ? implode(', ', array_map('strval', $concepts)) : (is_scalar($concepts) ? (string) $concepts : '');
        $this->period = (string) ($metadata['period'] ?? '');
        $this->periodType = (string) ($metadata['period_type'] ?? 'calendar_year');
        $this->geography = (string) ($metadata['geography'] ?? '');
        $this->format = (string) ($metadata['format'] ?? '');
        $this->units = (string) ($metadata['units'] ?? '');
        $this->currencyBasis = (string) ($metadata['currency_basis'] ?? '');
        $this->vintage = (string) ($metadata['vintage'] ?? '');
        $this->extractedAt = (string) ($metadata['extracted_at'] ?? now()->format('Y-m-d\TH:i'));
        $this->contact = (string) ($metadata['contact'] ?? '');
        $this->provenanceUri = (string) ($metadata['provenance_uri'] ?? '');
        $this->externalReference = (string) ($metadata['external_reference'] ?? '');
        $this->payload = (string) ($submission->payload_content ?? '');
        $this->file = null;
        $this->view = 'create';
    }

    public function transform(int $stagedSourceId): void
    {
        $stagedSource = StagedSource::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($stagedSourceId);
        $result = $this->crossWalkService->transformDataset($stagedSource, auth()->user());

        $this->transformationMessage = $result['facts_created'].' canonical fact(s) created from '.$result['rows_mapped'].' mapped row(s).';
        $this->transformationErrors = $result['errors'];
    }

    public function submit(): void
    {
        $this->authorize('create', SourceSubmission::class);

        $submission = $this->submissionService->create(auth()->user(), [
            'channel' => $this->channel,
            'country_code' => config('health_financing.instance.country_code'),
            'grant_id' => $this->grantId,
            'publisher' => $this->publisher,
            'source_name' => $this->sourceName,
            'source_system' => $this->sourceSystem,
            'concepts' => $this->normalizeList($this->concepts),
            'period' => $this->period,
            'period_type' => $this->periodType,
            'geography' => $this->geography,
            'format' => $this->format,
            'units' => $this->units,
            'currency_basis' => $this->currencyBasis,
            'vintage' => $this->vintage,
            'extracted_at' => $this->extractedAt,
            'contact' => $this->contact,
            'provenance_uri' => $this->provenanceUri,
            'external_reference' => $this->externalReference ?: null,
            'payload' => $this->payload,
            'corrects_submission_id' => $this->correctsSubmissionId,
        ], $this->file);

        $this->reset('file', 'payload', 'grantId', 'publisher', 'sourceName', 'sourceSystem', 'concepts', 'period', 'geography', 'format', 'units', 'currencyBasis', 'vintage', 'contact', 'provenanceUri', 'externalReference', 'correctsSubmissionId');
        $this->channel = SourceSubmissionChannel::File->value;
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
        $canViewAll = $user->hasRole('instance-administrator') && $user->hasPermissionTo('manage source grants');

        return SourceSubmission::query()
            ->with(['sourceOwner', 'submitter', 'duplicateOf', 'correctedSubmission', 'stagedSource.ingestionPipeline'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(! $canViewAll, fn ($query) => $query->whereBelongsTo($user, 'submitter'))
            ->latest()
            ->limit(100)
            ->get();
    }

    #[Computed]
    public function channels(): array
    {
        return array_values(array_filter(SourceSubmissionChannel::cases(), fn (SourceSubmissionChannel $channel): bool => $channel !== SourceSubmissionChannel::Unknown && $channel !== SourceSubmissionChannel::Sftp));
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
        $this->reset('file', 'payload', 'grantId', 'publisher', 'sourceName', 'sourceSystem', 'concepts', 'period', 'geography', 'format', 'units', 'currencyBasis', 'vintage', 'contact', 'provenanceUri', 'externalReference', 'correctsSubmissionId');
        $this->channel = SourceSubmissionChannel::File->value;
        $this->extractedAt = now()->format('Y-m-d\TH:i');
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Overview', 'url' => route('dashboard')], ['label' => 'Sources']]" />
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
                <x-data.table><table class="min-w-full divide-y divide-border text-left"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Source</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Channel</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Lineage</th><th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Actions</th></tr></thead><tbody class="divide-y divide-border">
                    @foreach ($this->submissions as $submission)
                        <tr wire:key="submission-{{ $submission->id }}"><td class="px-5 py-4"><p class="text-sm font-semibold text-foreground">{{ $submission->source_name ?? 'Incomplete source submission' }}</p><p class="mt-1 text-xs text-muted">{{ $submission->publisher ?? 'Publisher not recorded' }} · {{ $submission->period ?? 'Period not recorded' }}</p></td><td class="px-5 py-4 text-sm text-muted">{{ str($submission->channel->name)->headline() }}</td><td class="px-5 py-4"><x-ui.badge :variant="$submission->status->value === 'STAGED' ? 'success' : 'warning'">{{ $submission->status->value }}</x-ui.badge>@if ($submission->findings)<p class="mt-1 text-xs text-warning">{{ count($submission->findings) }} finding(s)</p>@endif</td><td class="px-5 py-4 text-xs text-muted">@if ($submission->stagedSource)<span class="block text-success">Submission {{ $submission->submission_id }}</span><span class="mt-1 block text-success">Staged {{ $submission->stagedSource->staged_source_id }}</span><span class="mt-1 block">{{ $submission->stagedSource->adapter_name }} {{ $submission->stagedSource->adapter_version }}</span>@else<span>{{ $submission->submission_id }}</span>@endif</td><td class="px-5 py-4 text-right">@if ($submission->stagedSource)<x-ui.button size="sm" type="button" wire:click="transform({{ $submission->stagedSource->id }})">Transform</x-ui.button>@elseif ($submission->status->value === 'QUARANTINED' && $submission->submitted_by_user_id === auth()->id())<x-ui.button size="sm" variant="secondary" type="button" wire:click="correct({{ $submission->id }})">Correct</x-ui.button>@else<span class="text-xs text-muted">No action</span>@endif</td></tr>
                    @endforeach
                </tbody></table></x-data.table>
            @endif
        </x-ui.panel>
    @else
        <x-layout.page-header eyebrow="Data Ingestion" title="Add source dataset" description="Submit a governed source dataset with its required metadata and provenance."><x-slot name="actions"><x-ui.button type="button" variant="secondary" wire:click="index"><x-ui.icon name="arrow-left" size="4" /> Back to source datasets</x-ui.button></x-slot></x-layout.page-header>
        <x-ui.panel title="Data submission" description="Use the same metadata envelope for file, API-result, labelled external-reference, and controlled manual-fallback payloads.">
            <form wire:submit="submit" class="space-y-6">
                <div class="grid gap-4 md:grid-cols-2"><x-ui.select id="channel" label="Submission channel" wire:model.live="channel" required>@foreach ($this->channels as $submissionChannel)<option value="{{ $submissionChannel->value }}">{{ str($submissionChannel->name)->headline() }}</option>@endforeach</x-ui.select><x-ui.select id="grant-id" label="Active authorization grant" wire:model.live="grantId" required><option value="">Select an authorized source</option>@foreach ($this->grants as $grant)<option value="{{ $grant->id }}">{{ $grant->source_name }} · {{ $grant->dataSource?->code }} ({{ $grant->sourceOwner->name }})</option>@endforeach</x-ui.select></div>
                <div class="grid gap-4 md:grid-cols-2"><x-ui.input id="source-name" label="Source or dataset identity" wire:model="sourceName" readonly required /><x-ui.input id="source-system" label="Source system or dataset" wire:model="sourceSystem" readonly required /><x-ui.select id="concepts" label="Concept coverage" wire:model="concepts" required><option value="">Select a concept</option>@foreach (($this->grants->firstWhere('id', $grantId)?->concepts ?? []) as $concept)<option value="{{ $concept }}">{{ $concept }}</option>@endforeach</x-ui.select><x-ui.select id="period" label="Reporting period" wire:model="period" required><option value="">Select a period</option>@foreach (($this->grants->firstWhere('id', $grantId)?->periods ?? []) as $period)<option value="{{ $period }}">{{ $period }}</option>@endforeach</x-ui.select><x-ui.select id="geography" label="Geography" wire:model="geography" required><option value="">Select a geography</option>@foreach (($this->grants->firstWhere('id', $grantId)?->geographies ?? []) as $geography)<option value="{{ $geography }}">{{ $geography }}</option>@endforeach</x-ui.select><x-ui.select id="period-type" label="Period type" wire:model="periodType" required>@foreach (SourcePeriodType::cases() as $periodTypeOption)<option value="{{ $periodTypeOption->value }}">{{ str($periodTypeOption->value)->headline() }}</option>@endforeach</x-ui.select><x-ui.select id="format" label="Format" wire:model="format" required>@foreach (SourceFormat::cases() as $formatOption)<option value="{{ $formatOption->value }}">{{ $formatOption->value }}</option>@endforeach</x-ui.select><x-ui.select id="units" label="Units" wire:model="units" required>@foreach (config('health_financing.source_submission.units') as $unit)<option value="{{ $unit }}">{{ $unit }}</option>@endforeach</x-ui.select><x-ui.select id="currency-basis" label="Currency basis" wire:model="currencyBasis" required>@foreach (CurrencyBasis::cases() as $basis)<option value="{{ $basis->value }}">{{ str($basis->value)->replace('_', ' ')->headline() }}</option>@endforeach</x-ui.select><x-ui.input id="vintage" label="Vintage" wire:model="vintage" required /><x-ui.input id="extracted-at" label="Extracted at" type="datetime-local" wire:model="extractedAt" required /><x-ui.input id="contact" label="Contact" type="email" wire:model="contact" required /><x-ui.input id="provenance-uri" label="Provenance URI" type="url" wire:model="provenanceUri" required /><x-ui.input id="external-reference" label="External reference" type="url" wire:model="externalReference" /></div>
                <x-ui.input id="source-file" label="Source file" type="file" wire:model="file" accept=".csv,.json,.xlsx,.pdf" /><p wire:loading wire:target="file" class="text-xs text-muted">Uploading source payload...</p><x-ui.textarea id="source-payload" label="Payload" wire:model="payload" rows="8" hint="Use this for API, labelled reference, or controlled manual fallback submissions." />
                <div class="flex justify-end"><x-ui.button type="submit">Submit source dataset</x-ui.button></div>
            </form>
        </x-ui.panel>
    @endif
</div>
