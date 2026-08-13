<?php

namespace App\Livewire;

use App\Enums\SourceSubmissionChannel;
use App\Enums\SourceSubmissionStatus;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceSubmission;
use App\Models\StagedSource;
use App\Services\SourceReplayService;
use App\Services\SourceSubmissionService;
use Illuminate\View\View;
use Livewire\Component;
use Livewire\WithFileUploads;

class SourceSubmissionIntake extends Component
{
    use WithFileUploads;

    public string $view = 'index';

    public ?string $successMessage = null;

    public ?string $warningMessage = null;

    public ?string $replayMessage = null;

    public string $channel = 'file';

    public $file = null;

    public ?int $grantId = null;

    public string $publisher = '';

    public string $sourceName = '';

    public string $sourceSystem = '';

    public string $concepts = '';

    public string $period = '';

    public string $periodType = 'calendar_year';

    public string $geography = '';

    public string $grain = '';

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

    private SourceReplayService $replayService;

    public function boot(SourceSubmissionService $submissionService, SourceReplayService $replayService): void
    {
        $this->submissionService = $submissionService;
        $this->replayService = $replayService;
    }

    public function mount(): void
    {
        $this->extractedAt = now()->format('Y-m-d\TH:i');
    }

    public function create(): void
    {
        $this->authorize('create', SourceSubmission::class);
        $this->resetValidation();
        $this->successMessage = null;
        $this->warningMessage = null;
        $this->replayMessage = null;
        $this->extractedAt = now()->format('Y-m-d\TH:i');
        $this->view = 'create';
    }

    public function index(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->successMessage = null;
        $this->warningMessage = null;
        $this->replayMessage = null;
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
        $this->grain = (string) ($metadata['grain'] ?? '');
        $this->format = (string) ($metadata['format'] ?? '');
        $this->units = (string) ($metadata['units'] ?? '');
        $this->currencyBasis = (string) ($metadata['currency_basis'] ?? '');
        $this->vintage = (string) ($metadata['vintage'] ?? '');
        $this->extractedAt = (string) ($metadata['extracted_at'] ?? now()->format('Y-m-d\TH:i'));
        $this->contact = (string) ($metadata['contact'] ?? '');
        $this->provenanceUri = (string) ($metadata['provenance_uri'] ?? '');
        $this->externalReference = (string) ($metadata['external_reference'] ?? '');
        $this->file = null;
        $this->view = 'create';
    }

    public function requestReplay(int $stagedSourceId): void
    {
        $stagedSource = StagedSource::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($stagedSourceId);
        $replay = $this->replayService->request(auth()->user(), $stagedSource);
        $this->replayMessage = $replay->getRawOriginal('status') === 'BLOCKED'
            ? 'Replay blocked: '.$replay->blocked_reason
            : 'Replay verified against the pinned payload checksum and version bundle.';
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
            'grain' => $this->grain,
            'format' => $this->format,
            'units' => $this->units,
            'currency_basis' => $this->currencyBasis,
            'vintage' => $this->vintage,
            'extracted_at' => $this->extractedAt,
            'contact' => $this->contact,
            'provenance_uri' => $this->provenanceUri,
            'external_reference' => $this->externalReference ?: null,
            'corrects_submission_id' => $this->correctsSubmissionId,
        ], $this->file);

        $this->reset('file', 'grantId', 'publisher', 'sourceName', 'sourceSystem', 'concepts', 'period', 'geography', 'grain', 'format', 'units', 'currencyBasis', 'vintage', 'contact', 'provenanceUri', 'externalReference', 'correctsSubmissionId');
        $this->channel = SourceSubmissionChannel::File->value;
        $this->successMessage = $submission->getRawOriginal('status') === SourceSubmissionStatus::Staged->value ? 'Source submitted and staged successfully.' : null;
        $this->warningMessage = $submission->getRawOriginal('status') === SourceSubmissionStatus::Quarantined->value ? 'Source submission quarantined. Review the recorded findings before correcting it.' : null;
        $this->replayMessage = null;
        $this->view = 'index';
    }

    public function render(): View
    {
        $this->authorize('viewAny', SourceSubmission::class);
        $user = auth()->user();
        $canViewAll = $user->hasRole('instance-administrator') && $user->hasPermissionTo('manage source grants');

        return view('livewire.source-submission-intake', [
            'grants' => SourceAuthorizationGrant::query()
                ->where('country_code', config('health_financing.instance.country_code'))
                ->where('status', 'ACTIVE')
                ->whereHas('authorizedUsers', fn ($query) => $query->whereKey($user->id))
                ->with('sourceOwner')
                ->latest()
                ->limit(100)
                ->get(),
            'submissions' => SourceSubmission::query()
                ->with(['sourceOwner', 'submitter', 'duplicateOf', 'correctedSubmission', 'stagedSource.replays'])
                ->where('country_code', config('health_financing.instance.country_code'))
                ->when(! $canViewAll, fn ($query) => $query->whereBelongsTo($user, 'submitter'))
                ->latest()
                ->limit(100)
                ->get(),
            'channels' => array_values(array_filter(SourceSubmissionChannel::cases(), fn (SourceSubmissionChannel $channel): bool => $channel !== SourceSubmissionChannel::Unknown)),
            'corrections' => SourceSubmission::query()
                ->whereBelongsTo($user, 'submitter')
                ->where('status', SourceSubmissionStatus::Quarantined)
                ->latest()
                ->limit(100)
                ->get(),
        ]);
    }

    private function resetForm(): void
    {
        $this->reset('file', 'grantId', 'publisher', 'sourceName', 'sourceSystem', 'concepts', 'period', 'geography', 'grain', 'format', 'units', 'currencyBasis', 'vintage', 'contact', 'provenanceUri', 'externalReference', 'correctsSubmissionId');
        $this->channel = SourceSubmissionChannel::File->value;
        $this->extractedAt = now()->format('Y-m-d\TH:i');
        $this->replayMessage = null;
    }

    /**
     * @return array<int, string>
     */
    private function normalizeList(string $value): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,\r\n]+/', $value) ?: [])));
    }
}
