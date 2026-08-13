<?php

namespace App\Livewire;

use App\Enums\SourceDecisionCandidateClassification;
use App\Enums\SourceDecisionDiscrepancyType;
use App\Enums\SourceDecisionStatus;
use App\Models\SourceDecision;
use App\Models\StagedSource;
use App\Services\SourceDecisionService;
use Illuminate\View\View;
use Livewire\Component;

class SourceDecisionReview extends Component
{
    public string $view = 'index';

    public ?string $message = null;

    public string $concept = '';

    public string $period = '';

    public string $geography = '';

    public string $grain = '';

    public array $candidateIds = [];

    public array $assessments = [];

    public string $discrepancyType = 'NONE';

    public string $decisionNotes = '';

    public string $limitations = '';

    public string $dissent = '';

    public ?int $selectedSourceId = null;

    public array $corroboratingIds = [];

    public string $blockedReason = '';

    private SourceDecisionService $decisionService;

    public function boot(SourceDecisionService $decisionService): void
    {
        $this->decisionService = $decisionService;
    }

    public function create(): void
    {
        $this->authorize('create', SourceDecision::class);
        $this->resetValidation();
        $this->message = null;
        $this->view = 'create';
    }

    public function index(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->view = 'index';
    }

    public function createDecision(): void
    {
        $this->authorize('create', SourceDecision::class);
        $this->decisionService->create(auth()->user(), [
            'concept' => $this->concept,
            'period' => $this->period,
            'geography' => $this->geography,
            'grain' => $this->grain,
            'staged_source_ids' => $this->candidateIds,
            'assessments' => $this->assessments,
            'discrepancy_type' => $this->discrepancyType,
            'decision_notes' => $this->decisionNotes,
            'limitations' => $this->limitations,
            'dissent' => $this->dissent,
        ]);
        $this->resetForm();
        $this->message = 'Source decision draft created.';
        $this->view = 'index';
    }

    public function submitForReview(int $decisionId): void
    {
        $decision = SourceDecision::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($decisionId);
        $this->decisionService->submitForReview($decision, auth()->user());
        $this->message = 'Source decision submitted for approval.';
    }

    public function decide(int $decisionId, string $outcome): void
    {
        $decision = SourceDecision::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($decisionId);
        $this->decisionService->decide($decision, auth()->user(), [
            'outcome' => $outcome,
            'selected_staged_source_id' => $this->selectedSourceId,
            'corroborating_staged_source_ids' => $this->corroboratingIds,
            'blocked_reason' => $this->blockedReason,
        ]);
        $this->selectedSourceId = null;
        $this->corroboratingIds = [];
        $this->blockedReason = '';
        $this->message = $outcome === 'approved' ? 'Source of record approved.' : 'Affected scope blocked.';
    }

    public function render(): View
    {
        $this->authorize('viewAny', SourceDecision::class);

        return view('livewire.source-decision-review', [
            'decisions' => SourceDecision::query()
                ->with(['candidates.stagedSource', 'selectedStagedSource'])
                ->where('country_code', config('health_financing.instance.country_code'))
                ->latest()
                ->limit(100)
                ->get(),
            'stagedSources' => StagedSource::query()
                ->where('country_code', config('health_financing.instance.country_code'))
                ->latest('staged_at')
                ->limit(100)
                ->get(),
            'discrepancies' => SourceDecisionDiscrepancyType::cases(),
            'criteria' => ['authority', 'authorization', 'fit', 'method', 'completeness', 'type', 'uncertainty', 'timeliness', 'reproducibility'],
            'classifications' => SourceDecisionCandidateClassification::cases(),
            'statuses' => SourceDecisionStatus::cases(),
        ]);
    }

    private function resetForm(): void
    {
        $this->reset('concept', 'period', 'geography', 'grain', 'candidateIds', 'assessments', 'decisionNotes', 'limitations', 'dissent', 'selectedSourceId', 'corroboratingIds', 'blockedReason');
        $this->discrepancyType = SourceDecisionDiscrepancyType::None->value;
    }
}
