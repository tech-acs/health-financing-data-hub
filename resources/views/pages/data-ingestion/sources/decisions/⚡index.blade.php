<?php

declare(strict_types=1);

use App\Enums\SourceDecisionCandidateClassification;
use App\Enums\SourceDecisionDiscrepancyType;
use App\Enums\SourceDecisionStatus;
use App\Http\Middleware\PersistAccountingRound;
use App\Models\AccountingRound;
use App\Models\SourceDecision;
use App\Models\SourceDecisionCandidate;
use App\Services\SourceDecisionService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'status', except: 'all')]
    public string $statusFilter = 'all';

    public string $view = 'index';

    public ?int $editingDecisionId = null;

    #[Url(as: 'round', except: '')]
    public string $round = '';

    public ?string $message = null;

    public ?int $scopeSourceRowId = null;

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

    public function mount(): void
    {
        if (request()->routeIs('workspace.sources.decisions.create')) {
            $this->view = 'create';
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedRound(): void
    {
        session()->put(PersistAccountingRound::SESSION_KEY, $this->activeRoundId((int) $this->round));
    }

    public function updatedScopeSourceRowId(): void
    {
        $this->reset('candidateIds', 'assessments');
        $this->resetValidation();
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

    public function editDraft(int $decisionId): void
    {
        $decision = SourceDecision::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('accounting_round_id', $this->activeRoundId())
            ->with('candidates')
            ->findOrFail($decisionId);
        $this->authorize('update', $decision);
        abort_unless($decision->getRawOriginal('status') === SourceDecisionStatus::Draft->value, 422, 'Only draft source decisions can be edited.');

        $this->editingDecisionId = $decision->id;
        $this->assessments = $decision->candidates->mapWithKeys(fn ($candidate): array => [$candidate->staged_source_id => $candidate->assessment ?? []])->all();
        $this->decisionNotes = (string) $decision->decision_notes;
        $this->limitations = (string) $decision->limitations;
        $this->dissent = (string) $decision->dissent;
        $this->view = 'edit';
    }

    public function updateDecision(): void
    {
        $decision = SourceDecision::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('accounting_round_id', $this->activeRoundId())
            ->findOrFail($this->editingDecisionId);
        $this->decisionService->updateDraft($decision, auth()->user(), [
            'assessments' => $this->assessments,
            'decision_notes' => $this->decisionNotes,
            'limitations' => $this->limitations,
            'dissent' => $this->dissent,
        ]);
        $this->resetForm();
        $this->message = 'Source-of-record decision draft updated.';
        $this->view = 'index';
    }

    public function createDecision(): void
    {
        $this->authorize('create', SourceDecision::class);
        $this->decisionService->create(auth()->user(), [
            'scope_source_row_id' => $this->scopeSourceRowId,
            'accounting_round_id' => $this->activeRoundId(),
            'staged_source_ids' => $this->candidateIds,
            'assessments' => $this->assessments,
            'discrepancy_type' => $this->discrepancyType,
            'decision_notes' => $this->decisionNotes,
            'limitations' => $this->limitations,
            'dissent' => $this->dissent,
        ]);
        $this->resetForm();
        $this->message = 'Source-of-record decision draft created.';
        $this->view = 'index';
    }

    public function updatedSelectedSourceId(): void
    {
        if ($this->selectedSourceId !== null) {
            $this->corroboratingIds = array_values(array_diff($this->corroboratingIds, [$this->selectedSourceId]));
        }
    }

    public function submitForReview(int $decisionId): void
    {
        $decision = SourceDecision::query()->where('country_code', config('health_financing.instance.country_code'))->where('accounting_round_id', $this->activeRoundId())->findOrFail($decisionId);
        $this->decisionService->submitForReview($decision, auth()->user());
        $this->message = 'Source-of-record decision submitted for approval.';
    }

    public function decide(int $decisionId, string $outcome): void
    {
        $decision = SourceDecision::query()->where('country_code', config('health_financing.instance.country_code'))->where('accounting_round_id', $this->activeRoundId())->findOrFail($decisionId);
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

    #[Computed]
    public function decisions()
    {
        return SourceDecision::query()
            ->with(['candidates.stagedSource.submission', 'selectedStagedSource'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('accounting_round_id', $this->activeRoundId())
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('concept', 'like', $search)
                        ->orWhere('period', 'like', $search)
                        ->orWhere('geography', 'like', $search)
                        ->orWhere('decision_id', 'like', $search);
                });
            })
            ->when($this->statusFilter !== 'all', fn ($query) => $query->where('status', $this->statusFilter))
            ->latest()
            ->paginate(15);
    }

    #[Computed]
    public function scopes()
    {
        return $this->decisionService->availableScopes($this->activeRoundId());
    }

    #[Computed]
    public function selectedScope(): ?array
    {
        return $this->scopes->firstWhere('id', $this->scopeSourceRowId);
    }

    #[Computed]
    public function stagedSources()
    {
        return $this->decisionService->candidateSourcesForScope($this->scopeSourceRowId);
    }

    #[Computed]
    public function discrepancies(): array
    {
        return SourceDecisionDiscrepancyType::cases();
    }

    #[Computed]
    public function criteria(): array
    {
        return ['authority', 'authorization', 'fit', 'method', 'completeness', 'type', 'uncertainty', 'timeliness', 'reproducibility'];
    }

    public function assessmentComplete(SourceDecision $decision): bool
    {
        return $decision->candidates->isNotEmpty() && $decision->candidates->every(
            fn (SourceDecisionCandidate $candidate): bool => collect($this->criteria)->every(
                fn (string $criterion): bool => filled($candidate->assessment[$criterion] ?? null)
            )
        );
    }

    #[Computed]
    public function editingDecision(): ?SourceDecision
    {
        if ($this->editingDecisionId === null) {
            return null;
        }

        return SourceDecision::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('accounting_round_id', $this->activeRoundId())
            ->with('candidates.stagedSource.submission')
            ->find($this->editingDecisionId);
    }

    #[Computed]
    public function classifications(): array
    {
        return SourceDecisionCandidateClassification::cases();
    }

    #[Computed]
    public function statuses(): array
    {
        return SourceDecisionStatus::cases();
    }

    #[Computed]
    public function statusCounts(): array
    {
        $query = SourceDecision::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('accounting_round_id', $this->activeRoundId())
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('concept', 'like', $search)
                        ->orWhere('period', 'like', $search)
                        ->orWhere('geography', 'like', $search)
                        ->orWhere('decision_id', 'like', $search);
                });
            });

        return ['all' => (clone $query)->count(), ...collect(SourceDecisionStatus::cases())->mapWithKeys(fn (SourceDecisionStatus $status): array => [$status->value => (clone $query)->where('status', $status)->count()])->all()];
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', SourceDecision::class);

        return $this->view();
    }

    private function activeRoundId(?int $requestedRoundId = null): int
    {
        $roundId = $requestedRoundId ?? (int) session(PersistAccountingRound::SESSION_KEY);

        return AccountingRound::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'OPEN')
            ->findOrFail($roundId)
            ->id;
    }

    private function resetForm(): void
    {
        $this->reset('scopeSourceRowId', 'candidateIds', 'assessments', 'decisionNotes', 'limitations', 'dissent', 'selectedSourceId', 'corroboratingIds', 'blockedReason', 'editingDecisionId');
        $this->discrepancyType = SourceDecisionDiscrepancyType::None->value;
    }
};
?>
            @php($currencyPlaces = app(\App\Services\DisplaySettings::class)->currencyDecimalPlaces())

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data Ingestion'], ['label' => 'Sources', 'url' => route('workspace.sources.index')], ['label' => $view === 'index' ? 'Source-of-record decisions' : ($view === 'edit' ? 'Complete source assessment' : 'New source-of-record decision')]]" />
    @if ($view === 'index')
        <x-layout.page-header eyebrow="Data Ingestion" title="Source-of-record decisions" description="Compare candidate sources by concept and period, select a source of record, and retain corroborating evidence.">
            <x-slot name="actions"><x-ui.button :href="route('workspace.sources.decisions.create')"><x-ui.icon name="plus" size="4" /> Add decision</x-ui.button></x-slot>
        </x-layout.page-header>
        @if ($message)<x-ui.alert variant="info" title="Decision workspace">{{ $message }}</x-ui.alert>@endif
        <x-ui.validation-summary />
        <div class="max-w-md"><x-data.search-input id="decision-search" wire:model.live.debounce.300ms="search" placeholder="Concept, period, geography, or ID" /></div>
        <x-ui.panel title="Source-of-record decision register" description="Final decisions never blend candidate values and only block the affected concept, period, and geography.">
            <x-ui.tabs aria-label="Source-of-record decision status tabs">
                <x-ui.tab :href="route('workspace.sources.decisions', ['status' => 'all', 'q' => $this->search])" wire:navigate :active="$this->statusFilter === 'all'">All <span class="text-xs font-normal text-muted">({{ $this->statusCounts['all'] }})</span></x-ui.tab>
                @foreach ($this->statuses as $status)
                    <x-ui.tab :href="route('workspace.sources.decisions', ['status' => $status->value, 'q' => $this->search])" wire:navigate :active="$this->statusFilter === $status->value">{{ str($status->value)->lower()->headline() }} <span class="text-xs font-normal text-muted">({{ $this->statusCounts[$status->value] }})</span></x-ui.tab>
                @endforeach
            </x-ui.tabs>
            @if ($this->decisions->isEmpty())
                <x-ui.empty-state title="No source-of-record decisions yet" description="Create a review decision from one or more staged source datasets." icon="review" />
            @else
                <div class="space-y-4">
                    @foreach ($this->decisions as $decision)
                        <article wire:key="decision-{{ $decision->id }}" class="rounded-md border border-border p-5">
                            <div class="flex flex-wrap items-start justify-between gap-4"><div><h2 class="text-sm font-semibold text-foreground">{{ $decision->concept }} · {{ $decision->period }}</h2><p class="mt-1 text-xs text-muted">{{ $decision->geography }} ·  · {{ $decision->decision_id }}</p></div><x-ui.badge :variant="$decision->status->value === 'APPROVED' ? 'success' : ($decision->status->value === 'BLOCKED' ? 'danger' : 'warning')">{{ $decision->status->value }}</x-ui.badge></div>
                        <div class="mt-4 grid gap-4 text-xs sm:grid-cols-3"><div><dt class="text-muted">Candidates</dt><dd class="mt-1 font-semibold text-foreground">{{ $decision->candidates->count() }}</dd></div><div><dt class="text-muted">Discrepancy</dt><dd class="mt-1 font-semibold text-foreground">{{ $decision->discrepancy_type->value }}</dd></div><div><dt class="text-muted">Source of record</dt><dd class="mt-1 font-semibold text-foreground">{{ $decision->selectedStagedSource?->staged_source_id ?? 'Not selected' }}</dd></div></div>
                            <div class="mt-4 space-y-2 border-t border-border pt-4"><p class="text-xs font-semibold uppercase tracking-wider text-muted">Candidate evidence</p>@foreach ($decision->candidates as $candidate)<div class="flex flex-wrap items-start justify-between gap-3 rounded-md border border-border p-3 text-sm"><div><p class="font-semibold text-foreground">{{ $candidate->stagedSource->submission?->source_name ?? 'Staged source dataset' }}</p><p class="mt-1 text-xs text-muted">{{ $candidate->stagedSource->original_filename ?? 'Original payload preserved' }} · {{ $candidate->stagedSource->submission?->source_system ?? $candidate->stagedSource->dataSource?->code ?? 'Source system not recorded' }}</p><p class="mt-1 text-xs text-muted">{{ $decision->period }} · {{ $decision->geography }}</p><div class="mt-2 space-y-1 text-xs text-muted">@forelse ($candidate->value_snapshot['rows'] ?? [] as $row)<p>{{ $row['source_label'] }}{{ filled($row['source_code'] ?? null) ? ' · '.$row['source_code'] : '' }} · <span class="font-semibold text-foreground">{{ Number::format((float) $row['value'], precision: $currencyPlaces) }} {{ $row['unit'] }}</span></p>@empty<p>No upstream values recorded</p>@endforelse</div><details class="mt-2 text-xs text-muted"><summary class="cursor-pointer">Technical lineage</summary><span class="mt-1 block break-all font-mono">{{ $candidate->stagedSource->staged_source_id }}</span></details></div><x-ui.badge variant="info">{{ $candidate->classification->value }}</x-ui.badge></div>@endforeach</div>
                            @if ($decision->status->value === 'DRAFT')
                                <div class="mt-4 flex flex-wrap justify-end gap-2">@if (! $this->assessmentComplete($decision))<x-ui.button size="sm" variant="info" type="button" wire:click="editDraft({{ $decision->id }})">Complete assessment</x-ui.button>@endif<x-ui.button size="sm" variant="secondary" type="button" wire:click="submitForReview({{ $decision->id }})">Submit for review</x-ui.button></div>
                            @elseif ($decision->status->value === 'REVIEW')
                                <div class="mt-4 space-y-4 border-t border-border pt-4"><div><p class="text-xs font-semibold text-foreground">Source of record</p><p class="mt-1 text-xs text-muted">Select exactly one candidate to become the source of record for this scope.</p><div class="mt-2 space-y-2">@foreach ($decision->candidates as $candidate)<label wire:key="sor-{{ $candidate->id }}" class="flex cursor-pointer items-start gap-3 rounded-md border p-3 {{ $selectedSourceId === $candidate->staged_source_id ? 'border-primary bg-primary-soft' : 'border-border' }}"><input type="radio" value="{{ $candidate->staged_source_id }}" wire:model.live="selectedSourceId" class="mt-1 rounded-full border-border text-primary focus:ring-primary" /><span class="min-w-0"><span class="block text-sm font-semibold text-foreground">{{ $candidate->stagedSource->original_filename ?? $candidate->stagedSource->staged_source_id }}</span><span class="mt-1 block text-xs text-muted">#{{ $candidate->staged_source_id }} · {{ $candidate->stagedSource->submission?->source_name ?? 'Staged source dataset' }}{{ $candidate->stagedSource->submission?->source_system ? ' · '.$candidate->stagedSource->submission->source_system : '' }} · {{ isset($candidate->value_snapshot['value']) ? Number::format((float) $candidate->value_snapshot['value'], precision: $currencyPlaces).' '.($candidate->value_snapshot['unit'] ?? '') : 'Value not recorded' }}</span></span></label>@endforeach</div></div><div><p class="text-xs font-semibold text-foreground">Corroborating evidence</p><p class="mt-1 text-xs text-muted">Optionally retain additional candidates as corroborating evidence.</p><div class="mt-2 space-y-2">@foreach ($decision->candidates as $candidate)@if ($candidate->staged_source_id !== $selectedSourceId)<label wire:key="corr-{{ $candidate->id }}" class="flex cursor-pointer items-start gap-3 rounded-md border border-border p-3"><input type="checkbox" value="{{ $candidate->staged_source_id }}" wire:model="corroboratingIds" class="mt-1 rounded border-border text-primary focus:ring-primary" /><span class="min-w-0"><span class="block text-sm font-semibold text-foreground">{{ $candidate->stagedSource->original_filename ?? $candidate->stagedSource->staged_source_id }}</span><span class="mt-1 block text-xs text-muted">#{{ $candidate->staged_source_id }} · {{ isset($candidate->value_snapshot['value']) ? Number::format((float) $candidate->value_snapshot['value'], precision: $currencyPlaces).' '.($candidate->value_snapshot['unit'] ?? '') : 'Value not recorded' }}</span></span></label>@endif@endforeach</div></div><div class="sm:max-w-xs"><x-ui.input label="Block reason" wire:model="blockedReason" hint="Required only when blocking the affected scope." /></div><div class="flex justify-end gap-2"><x-ui.button size="sm" type="button" wire:click="decide({{ $decision->id }}, 'approved')">Approve source of record</x-ui.button><x-ui.button size="sm" variant="danger" type="button" wire:click="decide({{ $decision->id }}, 'blocked')">Block affected scope</x-ui.button></div></div>
                            @endif
                        </article>
                    @endforeach
                </div>
            @endif
            @if ($this->decisions->hasPages())<nav aria-label="Source decision pagination" class="mt-5 flex items-center justify-between gap-4 border-t border-border pt-4 text-sm"><p class="text-muted">Showing {{ $this->decisions->firstItem() }}–{{ $this->decisions->lastItem() }} of {{ $this->decisions->total() }} decisions</p><div class="flex items-center gap-2"><x-ui.button type="button" size="sm" variant="secondary" wire:click="previousPage" wire:loading.attr="disabled" :disabled="$this->decisions->onFirstPage()">Previous</x-ui.button><span class="text-xs text-muted" aria-current="page">Page {{ $this->decisions->currentPage() }} of {{ $this->decisions->lastPage() }}</span><x-ui.button type="button" size="sm" variant="secondary" wire:click="nextPage" wire:loading.attr="disabled" :disabled="! $this->decisions->hasMorePages()">Next</x-ui.button></div></nav>@endif
        </x-ui.panel>
    @elseif ($view === 'edit')
        <x-layout.page-header eyebrow="Data Ingestion" title="Complete source assessment" description="Complete the candidate assessments before submitting this draft for review.">
            <x-slot name="actions"><x-ui.button type="button" variant="secondary" wire:click="index"><x-ui.icon name="arrow-left" size="4" /> Back to decisions</x-ui.button></x-slot>
        </x-layout.page-header>
        <x-ui.panel title="Candidate assessments" description="Candidate values and decision scope are immutable. Complete each assessment to make the draft eligible for review.">
            <form wire:submit="updateDecision" class="space-y-6">
                @if ($this->editingDecision)
                    <dl class="grid gap-4 rounded-md border border-border bg-surface-muted p-4 sm:grid-cols-3" aria-label="Decision scope">
                        <div><dt class="text-xs font-semibold uppercase tracking-wider text-muted">Concept</dt><dd class="mt-1 text-sm font-medium text-foreground">{{ $this->editingDecision->concept }}</dd></div>
                        <div><dt class="text-xs font-semibold uppercase tracking-wider text-muted">Period</dt><dd class="mt-1 text-sm font-medium text-foreground">{{ $this->editingDecision->period }}</dd></div>
                        <div><dt class="text-xs font-semibold uppercase tracking-wider text-muted">Geography</dt><dd class="mt-1 text-sm font-medium text-foreground">{{ $this->editingDecision->geography }}</dd></div>
                    </dl>
                    <div class="space-y-4">
                        @foreach ($this->editingDecision->candidates as $candidate)
                            <section wire:key="edit-candidate-{{ $candidate->id }}" class="rounded-md border border-border p-4">
                                <div class="flex flex-wrap items-start justify-between gap-3"><div><h2 class="text-sm font-semibold text-foreground">{{ $candidate->stagedSource->original_filename ?? $candidate->stagedSource->staged_source_id }}</h2><p class="mt-1 text-xs text-muted">{{ $candidate->stagedSource->submission?->source_name ?? 'Staged source dataset' }}</p></div><x-ui.badge variant="info">Candidate</x-ui.badge></div>
                                <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                    @foreach ($this->criteria as $criterion)
                                        <x-ui.select label="{{ str($criterion)->headline() }}" wire:model="assessments.{{ $candidate->staged_source_id }}.{{ $criterion }}"><option value="">Not assessed</option><option value="high">High</option><option value="medium">Medium</option><option value="low">Low</option></x-ui.select>
                                    @endforeach
                                </div>
                                <x-ui.textarea class="mt-3" label="Assessment notes" wire:model="assessments.{{ $candidate->staged_source_id }}.notes" />
                            </section>
                        @endforeach
                    </div>
                    <div class="grid gap-4 md:grid-cols-2"><x-ui.textarea label="Decision notes" wire:model="decisionNotes" /><x-ui.textarea label="Limitations" wire:model="limitations" /><x-ui.textarea label="Dissent" wire:model="dissent" /></div>
                    <div class="flex flex-wrap justify-end gap-3"><x-ui.button type="button" variant="secondary" wire:click="index">Cancel</x-ui.button><x-ui.button type="submit"><x-ui.icon name="save" size="4" /> Save assessment</x-ui.button></div>
                @endif
            </form>
        </x-ui.panel>
    @else
        <x-layout.page-header eyebrow="Data Ingestion" title="New source-of-record decision" description="Assess authority, authorization, fit, method, completeness, uncertainty, timeliness, and reproducibility without blending values.">
            <x-slot name="actions"><x-ui.button type="button" variant="secondary" wire:click="index"><x-ui.icon name="arrow-left" size="4" /> Back to decisions</x-ui.button></x-slot>
        </x-layout.page-header>
        <x-ui.panel title="Decision scope" description="Choose a scope derived from immutable staged source rows. Concept, period, geography, unit, and values cannot be entered manually.">
            <form wire:submit="createDecision" class="space-y-6">
                @if ($this->scopes->isEmpty())
                    <x-ui.empty-state title="No decision scopes available" description="Stage source datasets with valid source rows for the selected accounting round before creating a source-of-record decision." icon="sources" />
                @else
                    <x-ui.select id="decision-scope" label="Upstream decision scope" wire:model.live="scopeSourceRowId" hint="Each option is generated from staged source evidence and shows the number of compatible datasets." required>
                        <option value="">Select an upstream scope</option>
                        @foreach ($this->scopes as $scope)
                            <option value="{{ $scope['id'] }}">{{ $scope['concept_name'] }} ({{ $scope['concept'] }}) · {{ $scope['period'] }} · {{ $scope['geography'] }} · {{ $scope['unit'] }} · {{ $scope['candidate_count'] }} {{ str('candidate')->plural($scope['candidate_count']) }}</option>
                        @endforeach
                    </x-ui.select>
                    @if ($this->selectedScope)
                        <dl class="grid gap-4 rounded-md border border-border bg-surface-muted p-4 sm:grid-cols-2 lg:grid-cols-4" aria-label="Inherited decision scope">
                            <div><dt class="text-xs font-semibold uppercase tracking-wider text-muted">Concept</dt><dd class="mt-1 text-sm font-medium text-foreground">{{ $this->selectedScope['concept_name'] }} <span class="block text-xs font-normal text-muted">{{ $this->selectedScope['concept'] }}</span></dd></div>
                            <div><dt class="text-xs font-semibold uppercase tracking-wider text-muted">Period</dt><dd class="mt-1 text-sm font-medium text-foreground">{{ $this->selectedScope['period'] }}</dd></div>
                            <div><dt class="text-xs font-semibold uppercase tracking-wider text-muted">Geography</dt><dd class="mt-1 text-sm font-medium text-foreground">{{ $this->selectedScope['geography'] }}</dd></div>
                            <div><dt class="text-xs font-semibold uppercase tracking-wider text-muted">Unit</dt><dd class="mt-1 text-sm font-medium text-foreground">{{ $this->selectedScope['unit'] }}</dd></div>
                        </dl>
                    @endif
                @endif
                <div class="grid gap-4 md:grid-cols-2"><x-ui.select id="decision-discrepancy" label="Default conflict class" wire:model="discrepancyType" required>@foreach ($this->discrepancies as $discrepancy)<option value="{{ $discrepancy->value }}">{{ str($discrepancy->name)->headline() }}</option>@endforeach</x-ui.select><x-ui.textarea id="decision-notes" label="Decision notes" wire:model="decisionNotes" /><x-ui.textarea id="decision-limitations" label="Limitations" wire:model="limitations" /><x-ui.textarea id="decision-dissent" label="Dissent" wire:model="dissent" /></div>
                <div class="space-y-4"><h2 class="text-sm font-semibold text-foreground">Candidate staged source datasets <span aria-hidden="true" class="text-danger">*</span><span class="sr-only">(required)</span></h2>@if ($this->selectedScope)<p class="text-xs text-muted">Select at least one compatible dataset. Values below come directly from its immutable source rows.</p>@forelse ($this->stagedSources as $source)<label wire:key="candidate-{{ $source->id }}" class="block rounded-md border border-border p-4"><div class="flex items-start gap-3"><input type="checkbox" value="{{ $source->id }}" wire:model.live="candidateIds" class="mt-1 rounded border-border text-primary focus:ring-primary" /><div class="min-w-0 flex-1"><p class="text-sm font-semibold text-foreground">{{ $source->submission?->source_name ?? $source->original_filename ?? 'Staged source dataset' }}</p><p class="mt-1 text-xs text-muted">{{ $source->original_filename ?? 'Original payload preserved' }} · {{ $source->submission?->source_system ?? $source->dataSource?->code ?? 'Source system not recorded' }}</p><div class="mt-3 space-y-2 rounded-md bg-surface-muted p-3"><p class="text-xs font-semibold uppercase tracking-wider text-muted">Upstream values</p>@foreach ($source->rows as $row)<div wire:key="candidate-row-{{ $row->id }}" class="flex flex-wrap items-baseline justify-between gap-2 text-xs"><span class="text-muted">{{ $row->source_label }}{{ $row->source_code ? ' · '.$row->source_code : '' }}</span><span class="font-semibold text-foreground">{{ Number::format((float) $row->value, precision: $currencyPlaces) }} {{ $row->unit }}</span></div>@endforeach</div>@if (in_array($source->id, $candidateIds))<div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">@foreach ($this->criteria as $criterion)<x-ui.select label="{{ str($criterion)->headline() }}" wire:model="assessments.{{ $source->id }}.{{ $criterion }}"><option value="">Not assessed</option><option value="high">High</option><option value="medium">Medium</option><option value="low">Low</option></x-ui.select>@endforeach<x-ui.select label="Conflict class" wire:model="assessments.{{ $source->id }}.discrepancy_type">@foreach ($this->discrepancies as $discrepancy)<option value="{{ $discrepancy->value }}">{{ str($discrepancy->name)->headline() }}</option>@endforeach</x-ui.select><x-ui.textarea label="Assessment notes" wire:model="assessments.{{ $source->id }}.notes" /></div>@endif</div></div></label>@empty<x-ui.empty-state title="No compatible staged datasets" description="No staged dataset contains source rows for every field in the selected scope." icon="sources" />@endforelse @else <p class="rounded-md border border-border bg-surface-muted p-4 text-sm text-muted">Select an upstream decision scope to reveal compatible staged datasets.</p>@endif</div>
                <div class="flex flex-col items-start justify-between gap-4 border-t border-border pt-5 sm:flex-row sm:items-center"><p class="text-xs text-muted">Candidates remain separately lineage-traceable; this decision never averages or blends their values.</p><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="createDecision" :disabled="$this->selectedScope === null"><span wire:loading.remove wire:target="createDecision">Create decision draft</span><span wire:loading wire:target="createDecision">Creating decision...</span></x-ui.button></div>
                @if ($errors->any())<x-ui.alert variant="danger" title="Decision could not be created"><ul class="list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>@endif
            </form>
        </x-ui.panel>
    @endif
</div>
