<?php

namespace App\Livewire;

use App\Enums\SourceSubmissionChannel;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceSubmission;
use App\Services\SourceSubmissionService;
use Illuminate\View\View;
use Livewire\Component;
use Livewire\WithFileUploads;

class SourceSubmissionIntake extends Component
{
    use WithFileUploads;

    public string $view = 'index';

    public ?string $successMessage = null;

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

    private SourceSubmissionService $submissionService;

    public function boot(SourceSubmissionService $submissionService): void
    {
        $this->submissionService = $submissionService;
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
        $this->extractedAt = now()->format('Y-m-d\TH:i');
        $this->view = 'create';
    }

    public function index(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->successMessage = null;
        $this->view = 'index';
    }

    public function submit(): void
    {
        $this->authorize('create', SourceSubmission::class);

        $this->submissionService->create(auth()->user(), [
            'channel' => $this->channel,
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
        ], $this->file);

        $this->reset('file', 'grantId', 'publisher', 'sourceName', 'sourceSystem', 'concepts', 'period', 'geography', 'grain', 'format', 'units', 'currencyBasis', 'vintage', 'contact', 'provenanceUri', 'externalReference');
        $this->channel = SourceSubmissionChannel::File->value;
        $this->successMessage = 'Source submitted and staged successfully.';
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
                ->with(['sourceOwner', 'submitter'])
                ->where('country_code', config('health_financing.instance.country_code'))
                ->when(! $canViewAll, fn ($query) => $query->whereBelongsTo($user, 'submitter'))
                ->latest()
                ->limit(100)
                ->get(),
            'channels' => SourceSubmissionChannel::cases(),
        ]);
    }

    private function resetForm(): void
    {
        $this->reset('file', 'grantId', 'publisher', 'sourceName', 'sourceSystem', 'concepts', 'period', 'geography', 'grain', 'format', 'units', 'currencyBasis', 'vintage', 'contact', 'provenanceUri', 'externalReference');
        $this->channel = SourceSubmissionChannel::File->value;
        $this->extractedAt = now()->format('Y-m-d\TH:i');
    }

    /**
     * @return array<int, string>
     */
    private function normalizeList(string $value): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,\r\n]+/', $value) ?: [])));
    }
}
