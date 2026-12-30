<?php

use App\Enums\ShaReconciliationStatus;
use App\Http\Middleware\PersistAccountingRound;
use App\Models\AccountingRound;
use App\Models\ShaAccount;
use App\Models\ShaBalancingAdjustment;
use App\Models\ShaReconciliationCheck;
use App\Services\ShaAccountService;
use App\Services\NhaRevenueService;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

new class extends Component
{
    public string $view = 'index';

    public string $period = '';

    #[Url(as: 'round', except: '')]
    public string $round = '';

    public string $geography = '';


    public string $version = '';

    public string $exchangeDatasetId = '';

    public string $sourceSelectionReason = '';

    public array $additionalInputs = [];

    public array $revenueInputs = [];

    public function addRevenueInput(): void
    {
        $this->revenueInputs[] = ['exchange_dataset_id' => '', 'coverage' => '', 'reason' => ''];
    }

    public function removeRevenueInput(int $index): void
    {
        array_splice($this->revenueInputs, $index, 1);
    }

    public array $evidenceDecisions = [];

    public array $evidenceConflicts = [];

    public ?string $evidenceTotal = null;

    public function inspectEvidence(): void
    {
        $this->authorize('create', ShaAccount::class);
        $inputs = $this->selectedEvidenceInputs();
        validator(['inputs' => $inputs, 'period' => $this->period, 'geography' => $this->geography], [
            'period' => ['required', 'string'], 'geography' => ['required', 'string'],
            'inputs.*.exchange_dataset_id' => ['required', 'integer'],
            'inputs.*.coverage' => ['required', 'string'],
        ])->validate();
        $preview = $this->accountService->previewEvidence(auth()->user(), $inputs, $this->period, $this->geography,
            $this->accountingRounds->firstWhere('id', $this->activeRoundId())->reporting_currency);
        $this->evidenceConflicts = $preview['conflicts'];
        $this->evidenceDecisions = array_map(function (array $conflict): array {
            $ids = array_column($conflict, 'id');

            return ['candidates' => $ids, 'weights' => array_fill_keys($ids, ''), 'reason' => ''];
        }, $preview['conflicts']);
        $this->evidenceTotal = $preview['total'];
    }

    public function estimateEvidence(): void
    {
        $this->evidenceTotal = null;
        $this->evidenceTotal = $this->accountService->previewEvidence(auth()->user(), $this->selectedEvidenceInputs(),
            $this->period, $this->geography, $this->accountingRounds->firstWhere('id', $this->activeRoundId())->reporting_currency,
            $this->evidenceDecisions)['total'];
    }

    public function updatedEvidenceDecisions(): void
    {
        $this->evidenceTotal = null;
    }

    private function selectedEvidenceInputs(): array
    {
        return [...($this->exchangeDatasetId === '' ? [] : [['exchange_dataset_id' => $this->exchangeDatasetId, 'role' => 'Primary expenditure evidence',
            'coverage' => $this->period.' / '.$this->geography, 'reason' => $this->sourceSelectionReason]]), ...array_values($this->additionalInputs)];
    }

    public function updatedAdditionalInputs(): void
    {
        $this->reset('evidenceDecisions', 'evidenceConflicts', 'evidenceTotal');
    }

    public function addInput(): void
    {
        $this->reset('evidenceDecisions', 'evidenceConflicts', 'evidenceTotal');
        $this->additionalInputs[] = ['exchange_dataset_id' => '', 'role' => '', 'coverage' => '', 'reason' => ''];
    }

    public function removeInput(int $index): void
    {
        $this->reset('evidenceDecisions', 'evidenceConflicts', 'evidenceTotal');
        array_splice($this->additionalInputs, $index, 1);
    }

    public array $allocations = [];

    public function addAllocation(): void
    {
        $index = $this->allocations === [] ? 0 : max(array_keys($this->allocations)) + 1;
        $this->allocations[$index] = ['row' => '', 'reason' => '', 'splits' => [['code' => '', 'ratio' => ''], ['code' => '', 'ratio' => '']]];
    }

    public function addAllocationSplit(int $index): void
    {
        if (isset($this->allocations[$index])) {
            $splits = $this->allocations[$index]['splits'];
            $next = $splits === [] ? 0 : max(array_keys($splits)) + 1;
            $this->allocations[$index]['splits'][$next] = ['code' => '', 'ratio' => ''];
        }
    }

    public function removeAllocation(int $index): void
    {
        unset($this->allocations[$index]);
    }

    public function removeAllocationSplit(int $index, int $split): void
    {
        if (isset($this->allocations[$index]['splits'][$split])) {
            unset($this->allocations[$index]['splits'][$split]);
        }
    }

    public ?string $expectedTotal = null;

    public ?string $message = null;

    public string $rejectionReason = '';

    public bool $showAdjustmentForm = false;

    public ?int $adjustmentAccountId = null;

    public string $adjustmentValue = '';

    public string $adjustmentMethod = '';

    public string $adjustmentAssumptions = '';

    public string $adjustmentReliability = '';

    private ShaAccountService $accountService;

    public function mount(): void
    {
        if (request()->routeIs('workspace.sha.accounts.create')) {
            $this->view = 'create';
            $this->preselectScope();

            return;
        }
        $requestedView = (string) (request()->route('shaView') ?? request()->query('view', 'sha-accounts'));
        $this->view = in_array($requestedView, ['sha-accounts', 'account-releases', 'reconciliation-checks', 'balancing-adjustments'], true)
            ? $requestedView
            : 'sha-accounts';
    }

    public function updatedPeriod(): void
    {
        $this->reset('evidenceDecisions', 'evidenceConflicts', 'evidenceTotal');
        $this->allocations = [];
        $this->geography = $this->availableGeographies[0] ?? '';
        $this->version = $this->nextVersion();
    }

    public function updatedExchangeDatasetId(): void
    {
        $this->reset('evidenceDecisions', 'evidenceConflicts', 'evidenceTotal');
        $this->allocations = [];
        $this->preselectScope();
    }

    public function updatedGeography(): void
    {
        $this->reset('evidenceDecisions', 'evidenceConflicts', 'evidenceTotal');
        $this->allocations = [];
        $this->version = $this->nextVersion();
    }

    public function updatedRound(): void
    {
        $this->reset('evidenceDecisions', 'evidenceConflicts', 'evidenceTotal');
        $this->allocations = [];
        $this->exchangeDatasetId = '';
        $this->additionalInputs = [];
        $round = $this->accountingRounds->firstWhere('id', (int) $this->round);
        if ($round === null) {
            throw ValidationException::withMessages(['round' => 'Select an open accounting round.']);
        }
        session()->put(PersistAccountingRound::SESSION_KEY, $round->id);
        $this->period = $round?->periods->first()?->label ?? '';
        $this->geography = $this->availableGeographies[0] ?? '';
        $this->version = $this->nextVersion();
    }

    public function boot(ShaAccountService $accountService): void
    {
        $this->accountService = $accountService;
    }

    public function create(): void
    {
        $this->view = 'create';
        $this->message = null;
        $this->preselectScope();
    }

    public function index(): void
    {
        $this->view = 'sha-accounts';
    }

    public function assemble(): void
    {
        $this->authorize('create', ShaAccount::class);
        $attributes = [
            'period' => $this->period,
            'geography' => $this->geography,
            'version' => $this->version,
            'expected_total' => $this->expectedTotal,
            'accounting_round_id' => $this->activeRoundId(),
        ];
        $allocations = array_values(array_map(fn (array $allocation): array => [...$allocation, 'splits' => array_values($allocation['splits'])], $this->allocations));
        $account = $this->accountService->assembleFromExchange(auth()->user(), [...$attributes, ...($this->selectedEvidenceInputs() === [] ? [] : ['inputs' => $this->selectedEvidenceInputs()]), ...($this->revenueInputs === [] ? [] : ['revenue_inputs' => array_values($this->revenueInputs)]), 'allocations' => $allocations, 'evidence_decisions' => $this->evidenceDecisions]);
        $this->message = 'Draft SHA account assembled for review.';
        $this->view = 'index';
        $this->redirectRoute('applications.nha.tables', ['account' => $account->id], navigate: true);
    }

    public function reconcile(int $accountId): void
    {
        $account = $this->account($accountId);
        $this->authorize('update', $account);
        $this->accountService->reconcile($account, $this->expectedTotal !== null ? (float) $this->expectedTotal : null);
        $this->message = 'Read-only reconciliation check refreshed.';
    }

    public function submitForReview(int $accountId): void
    {
        $account = $this->account($accountId);
        $this->authorize('update', $account);
        $this->accountService->submitForReview($account, auth()->user());
        $this->message = 'SHA account submitted for quality review.';
    }

    public function approve(int $accountId): void
    {
        $account = $this->account($accountId);
        $this->accountService->approveAccount($account, auth()->user());
        $this->message = 'SHA account approved.';
    }

    public function reject(int $accountId): void
    {
        $account = $this->account($accountId);
        $this->accountService->rejectAccount($account, auth()->user(), $this->rejectionReason);
        $this->rejectionReason = '';
        $this->message = 'SHA account rejected and preserved for rerun.';
    }

    public function openAdjustmentForm(): void
    {
        $this->showAdjustmentForm = true;
        $this->adjustmentAccountId = $this->adjustmentAccounts->first()?->id;
    }

    public function createAdjustment(): void
    {
        if ($this->adjustmentAccountId === null) {
            throw ValidationException::withMessages(['adjustmentAccountId' => 'Select an account with a failed reconciliation check.']);
        }

        $account = $this->account($this->adjustmentAccountId);
        $this->authorize('update', $account);
        $this->accountService->addAdjustment($account, auth()->user(), [
            'value' => $this->adjustmentValue,
            'method' => $this->adjustmentMethod,
            'assumptions' => $this->adjustmentAssumptions,
            'reliability' => $this->adjustmentReliability,
        ]);
        $this->resetAdjustmentForm();
        $this->message = 'Balancing adjustment submitted for approval.';
    }

    public function approveAdjustment(int $adjustmentId): void
    {
        $adjustment = ShaBalancingAdjustment::query()
            ->whereHas('account', fn ($query) => $query->where('country_code', config('health_financing.instance.country_code')))
            ->whereHas('account', fn ($query) => $query->where('accounting_round_id', $this->activeRoundId()))
            ->findOrFail($adjustmentId);
        $this->accountService->viewAccount(auth()->user(), $adjustment->account);
        $this->authorize('update', $adjustment->account);
        $this->accountService->approveAdjustment($adjustment, auth()->user());
        $this->message = 'Balancing adjustment approved and appended to the account rows.';
    }


    #[Computed]
    public function accounts()
    {
        return ShaAccount::query()
            ->with(['rows.dimensions.classification', 'rows.dimensions.code', 'reconciliationChecks', 'balancingAdjustments', 'qualityFindings'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('accounting_round_id', $this->activeRoundId())
            ->latest()
            ->limit(50)
            ->get()->filter(fn (ShaAccount $account): bool => $this->accountService->canViewAccount(auth()->user(), $account))->values();
    }

    #[Computed]
    public function accountingRounds()
    {
        return AccountingRound::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'OPEN')
            ->with('periods')
            ->latest()
            ->get();
    }

    #[Computed]
    public function exchangeInputs(): Collection
    {
        if (! auth()->user()->can('view:exchange-datasets')) {
            return collect();
        }

        $periods = $this->accountingRounds->firstWhere('id', $this->activeRoundId())?->periods->pluck('label') ?? collect();

        return $this->accountService->compatibleExchangeInputs(auth()->user())
            ->filter(fn ($input): bool => collect($input->records)->contains(fn (array $row): bool => $periods->contains($row['data']['period'] ?? null)))
            ->values();
    }

    #[Computed]
    public function revenueCandidates(): Collection
    {
        return auth()->user()->can('view:exchange-datasets') ? app(NhaRevenueService::class)->candidates(auth()->user()) : collect();
    }

    #[Computed]
    public function exchangeScopes(): Collection
    {
        $inputs = $this->exchangeDatasetId === '' ? $this->exchangeInputs : $this->exchangeInputs->where('id', (int) $this->exchangeDatasetId);

        return $inputs->concat($this->revenueCandidates)->flatMap(fn ($input) => collect($input->records)->pluck('data')
            ->filter(fn ($data) => is_array($data) && filled($data['period'] ?? null) && filled($data['geography'] ?? null))
            ->map(fn ($data) => ['period' => $data['period'], 'geography' => $data['geography']]))
            ->unique(fn (array $scope): string => $scope['period'].':'.$scope['geography'])->values();
    }

    #[Computed]
    public function allocationRows(): Collection
    {
        $dataset = $this->exchangeInputs->firstWhere('id', (int) $this->exchangeDatasetId);

        return collect($dataset?->records ?? [])->map(fn (array $record, int $index): array => ['number' => $index + 1, 'data' => $record['data'] ?? []])
            ->filter(fn (array $row): bool => ($row['data']['period'] ?? null) === $this->period && ($row['data']['geography'] ?? null) === $this->geography);
    }

    #[Computed]
    public function reconciliationChecks()
    {
        return ShaReconciliationCheck::query()
            ->with('account')
            ->whereHas('account', fn ($query) => $query->where('country_code', config('health_financing.instance.country_code'))->where('accounting_round_id', $this->activeRoundId()))
            ->latest()
            ->limit(100)
            ->get()->filter(fn (ShaReconciliationCheck $check): bool => $this->accountService->canViewAccount(auth()->user(), $check->account))->values();
    }

    #[Computed]
    public function balancingAdjustments()
    {
        return ShaBalancingAdjustment::query()
            ->with('account')
            ->whereHas('account', fn ($query) => $query->where('country_code', config('health_financing.instance.country_code'))->where('accounting_round_id', $this->activeRoundId()))
            ->latest()
            ->limit(100)
            ->get()->filter(fn (ShaBalancingAdjustment $adjustment): bool => $this->accountService->canViewAccount(auth()->user(), $adjustment->account))->values();
    }

    #[Computed]
    public function adjustmentAccounts()
    {
        return ShaAccount::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('accounting_round_id', $this->activeRoundId())
            ->whereHas('reconciliationChecks', fn ($query) => $query->where('status', ShaReconciliationStatus::Fail))
            ->latest()
            ->limit(100)
            ->get()->filter(fn (ShaAccount $account): bool => $this->accountService->canViewAccount(auth()->user(), $account))->values();
    }

    #[Computed]
    public function releaseAccounts()
    {
        return ShaAccount::query()
            ->with(['rows.dimensions.classification', 'rows.dimensions.code', 'reconciliationChecks', 'balancingAdjustments', 'qualityFindings'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('accounting_round_id', $this->activeRoundId())
            ->where('status', 'APPROVED')
            ->latest()
            ->limit(100)
            ->get()->filter(fn (ShaAccount $account): bool => $this->accountService->canViewAccount(auth()->user(), $account))->values();
    }

    #[Computed]
    public function availablePeriods(): array
    {
        $periods = $this->accountingRounds->firstWhere('id', $this->activeRoundId())?->periods->pluck('label') ?? collect();

        return $this->exchangeScopes->pluck('period')->intersect($periods)->unique()->values()->all();
    }

    #[Computed]
    public function availableGeographies(): array
    {
        return $this->exchangeScopes->where('period', $this->period)->pluck('geography')->unique()->values()->all();
    }

    private function preselectScope(): void
    {
        $this->period = $this->availablePeriods[0] ?? '';
        $this->geography = $this->availableGeographies[0] ?? '';
        $this->version = $this->nextVersion();
    }

    private function nextVersion(): string
    {
        $existing = ShaAccount::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('accounting_round_id', $this->activeRoundId())
            ->where('period', $this->period)
            ->where('geography', $this->geography)
            ->count();

        return 'sha-account-v'.($existing + 1);
    }

    private function activeRoundId(): int
    {
        return AccountingRound::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'OPEN')
            ->findOrFail((int) session(PersistAccountingRound::SESSION_KEY))
            ->id;
    }

    private function account(int $accountId): ShaAccount
    {
        $account = ShaAccount::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('accounting_round_id', $this->activeRoundId())
            ->findOrFail($accountId);

        return $this->accountService->viewAccount(auth()->user(), $account);
    }

    private function resetAdjustmentForm(): void
    {
        $this->showAdjustmentForm = false;
        $this->adjustmentAccountId = null;
        $this->adjustmentValue = '';
        $this->adjustmentMethod = '';
        $this->adjustmentAssumptions = '';
        $this->adjustmentReliability = '';
        $this->resetValidation();
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', ShaAccount::class);

        return $this->view();
    }
}

?>

<div class="space-y-6">
    @php
        $breadcrumbLabels = ['index' => 'Accounts', 'sha-accounts' => 'Accounts', 'account-releases' => 'Release-ready accounts', 'reconciliation-checks' => 'Reconciliation checks', 'balancing-adjustments' => 'Balancing adjustments', 'create' => 'Assemble SHA account'];
    @endphp
    <x-layout.breadcrumbs :items="[['label' => 'Applications'], ['label' => 'Health Accounts'], ['label' => $breadcrumbLabels[$view] ?? 'Accounts']]" />
    @if ($view === 'create')
        <x-layout.page-header eyebrow="Applications / Health Accounts" title="Assemble SHA account" description="Select pinned expenditure and/or financing-revenue versions for an accounting round. Revenue remains separate from CHE.">
            <x-slot name="actions"><x-ui.button :href="route('workspace.sha.accounts.view', ['shaView' => 'sha-accounts'])" wire:navigate variant="secondary"><x-ui.icon name="arrow-left" size="4" /> Back to accounts</x-ui.button></x-slot>
        </x-layout.page-header>

        @if (empty($this->availablePeriods))
            @if (! auth()->user()->can('view:exchange-datasets'))
                <x-ui.alert variant="warning" title="Exchange access required">Ask an administrator for Exchange dataset access before binding an input.</x-ui.alert>
            @else
                <x-ui.empty-state title="No eligible Exchange input scope" description="Open an accounting round and admit compatible Exchange evidence for one of its reporting periods before assembling an account." icon="accounts" />
            @endif
        @else
            <x-ui.panel title="Account scope" description="Exchange admission is independent of Health Accounts compatibility. Managers can prepare incompatible data through Data Processing mappings.">
                    <form wire:submit="assemble" class="grid gap-4 md:grid-cols-2">
                        <div class="md:col-span-2">
                            @if (! auth()->user()->can('view:exchange-datasets'))
                                <x-ui.alert variant="warning" title="Exchange access required">Ask an administrator for Exchange dataset access before binding an input.</x-ui.alert>
                            @elseif ($this->exchangeInputs->isEmpty() && $this->revenueCandidates->isEmpty())
                                <x-ui.empty-state title="No compatible warehouse versions" description="Ask a manager to prepare and admit data matching the Health Accounts field meanings and SHA classifications. Non-NHA datasets remain available in the data warehouse." icon="accounts" />
                            @else
                                <x-ui.select id="account-exchange-version" label="Pinned expenditure version (optional when reporting revenue only)" wire:model.live="exchangeDatasetId">
                                    <option value="">No expenditure evidence — CHE unavailable</option>
                                    @foreach ($this->exchangeInputs as $input)
                                        <option value="{{ $input->id }}">{{ $input->metadata['name'] ?? $input->metadata['dataset_key'] ?? 'Dataset' }} · version {{ $input->version_number ?? $input->id }} · {{ $input->metadata['coverage'] ?? 'Coverage unspecified' }}</option>
                                    @endforeach
                                </x-ui.select>
                                @if ($exchangeDatasetId !== '')
                                    <div class="mt-4"><x-ui.textarea id="account-source-selection" label="Why this evidence is authoritative for this account" wire:model="sourceSelectionReason" required hint="Record your Health Accounts selection decision; other Exchange evidence remains available for other uses." /></div>
                                @endif
                                @foreach ($additionalInputs as $index => $input)
                                    <fieldset class="mt-4 grid gap-4 border border-border p-4 sm:grid-cols-2" wire:key="nha-input-{{ $index }}">
                                        <legend class="font-semibold text-foreground">Complementary input {{ $index + 2 }}</legend>
                                        <x-ui.select :id="'nha-input-'.$index" label="Pinned Exchange version" wire:model="additionalInputs.{{ $index }}.exchange_dataset_id" required>
                                            <option value="">Select exact version</option>
                                            @foreach ($this->exchangeInputs as $candidate)
                                                <option value="{{ $candidate->id }}">{{ $candidate->metadata['name'] ?? $candidate->metadata['dataset_key'] ?? 'Dataset' }} · version {{ $candidate->version_number ?? $candidate->id }}</option>
                                            @endforeach
                                        </x-ui.select>
                                        <x-ui.input :id="'nha-role-'.$index" label="Evidence role" wire:model="additionalInputs.{{ $index }}.role" required />
                                        <x-ui.input :id="'nha-coverage-'.$index" label="Coverage (scope and population)" wire:model="additionalInputs.{{ $index }}.coverage" required />
                                        <x-ui.textarea :id="'nha-reason-'.$index" label="Selection rationale" wire:model="additionalInputs.{{ $index }}.reason" required />
                                        <x-ui.button type="button" variant="secondary" wire:click="removeInput({{ $index }})">Remove input</x-ui.button>
                                    </fieldset>
                                @endforeach
                                 <x-ui.button class="mt-4" type="button" variant="secondary" wire:click="addInput">Add complementary input</x-ui.button>
                                  @error('inputs') <x-ui.alert variant="danger" title="Inputs cannot be combined">{{ $message }}</x-ui.alert> @enderror
                                  <section class="mt-4 space-y-4 border-t border-border pt-4" aria-label="Financing revenue evidence">
                                      <h3 class="font-semibold text-foreground">Financing revenue (FS × HF) — separate from CHE</h3>
                                      <p class="text-sm text-muted">Optionally select exact revenue versions for the same round. Revenue is never added to current expenditure; overlapping revenue cells must be resolved upstream.</p>
                                      @foreach ($revenueInputs as $index => $input)
                                          <fieldset class="grid gap-4 border border-border p-4 sm:grid-cols-2" wire:key="revenue-input-{{ $index }}">
                                              <legend class="font-semibold text-foreground">Revenue version {{ $index + 1 }}</legend>
                                              <x-ui.select :id="'revenue-version-'.$index" label="Pinned revenue version" wire:model="revenueInputs.{{ $index }}.exchange_dataset_id" required>
                                                  <option value="">Select exact version</option>
                                                  @foreach ($this->revenueCandidates as $candidate)
                                                      <option value="{{ $candidate->id }}">{{ $candidate->metadata['name'] ?? $candidate->metadata['dataset_key'] ?? 'Revenue dataset' }} · version {{ $candidate->version_number ?? $candidate->id }}</option>
                                                  @endforeach
                                              </x-ui.select>
                                              <x-ui.input :id="'revenue-coverage-'.$index" label="Revenue coverage" wire:model="revenueInputs.{{ $index }}.coverage" required />
                                              <x-ui.textarea :id="'revenue-reason-'.$index" label="Selection rationale" wire:model="revenueInputs.{{ $index }}.reason" required />
                                              <x-ui.button type="button" variant="secondary" wire:click="removeRevenueInput({{ $index }})">Remove revenue version</x-ui.button>
                                          </fieldset>
                                      @endforeach
                                      <x-ui.button type="button" variant="secondary" wire:click="addRevenueInput">Add revenue version</x-ui.button>
                                      @error('revenue_inputs') <x-ui.alert variant="danger" title="Revenue evidence unavailable">{{ $message }}</x-ui.alert> @enderror
                                  </section>
                                 <section class="mt-4 space-y-4 border-t border-border pt-4" aria-label="Competing evidence">
                                     <x-ui.button type="button" variant="secondary" wire:click="inspectEvidence" wire:loading.attr="disabled" wire:target="inspectEvidence">Inspect overlapping evidence</x-ui.button>
                                     @if ($evidenceTotal !== null)
                                         <p class="text-sm text-muted">Provisional account total: <strong class="text-foreground">{{ $evidenceTotal }} {{ $this->accountingRounds->firstWhere('id', $this->activeRoundId())?->reporting_currency }}</strong>. Capital is included separately from CHE in the final result.</p>
                                     @endif
                                     @if ($evidenceConflicts === [] && $evidenceTotal !== null)
                                         <x-ui.alert variant="info" title="No overlaps detected">The selected evidence has no competing rows in this scope.</x-ui.alert>
                                     @endif
                                     @error('evidence_decisions') <x-ui.alert variant="danger" title="Evidence decision required">{{ $message }}</x-ui.alert> @enderror
                                     @foreach ($evidenceConflicts as $conflictIndex => $conflict)
                                         <fieldset wire:key="evidence-conflict-{{ $conflictIndex }}" class="space-y-3 border border-border bg-surface-muted p-4">
                                             <legend class="font-semibold text-foreground">Overlap {{ $conflictIndex + 1 }} — decision required</legend>
                                             <p class="text-xs text-muted">Enter 1 for the source of record and 0 for each alternative, or justify proportional weights totalling 1. Distinct, non-overlapping child scopes may each receive 1 when replacing an aggregate. All alternatives remain in account lineage.</p>
                                             @foreach ($conflict as $candidate)
                                                 <div wire:key="evidence-{{ $candidate['id'] }}" class="grid gap-3 border-t border-border pt-3 sm:grid-cols-[1fr_8rem]">
                                                     <p class="text-sm text-foreground">Exchange #{{ $candidate['exchange_version_id'] }} · row {{ $candidate['row'] }} · {{ $candidate['period'] }} / {{ $candidate['geography'] }} · {{ $candidate['coverage'] }} · {{ $candidate['expenditure_type'] }} · {{ $candidate['HC'] }} · {{ $candidate['amount'] }}</p>
                                                     <x-ui.input :id="'evidence-weight-'.$conflictIndex.'-'.$candidate['id']" :label="'Weight for version '.$candidate['exchange_version_id'].' row '.$candidate['row']" type="number" min="0" max="1" step="any" wire:model="evidenceDecisions.{{ $conflictIndex }}.weights.{{ $candidate['id'] }}" required />
                                                 </div>
                                             @endforeach
                                             <x-ui.textarea :id="'evidence-reason-'.$conflictIndex" label="Source-of-record or allocation rationale" wire:model="evidenceDecisions.{{ $conflictIndex }}.reason" required />
                                             @error('evidence_decisions.'.$conflictIndex.'.reason') <p class="text-sm text-danger" role="alert">{{ $message }}</p> @enderror
                                         </fieldset>
                                     @endforeach
                                     @if ($evidenceConflicts !== [])
                                         <x-ui.button type="button" variant="secondary" wire:click="estimateEvidence" wire:loading.attr="disabled" wire:target="estimateEvidence">Update provisional total</x-ui.button>
                                     @endif
                                 </section>
                                 <details class="mt-4 border-t border-border pt-4">
                                    <summary class="cursor-pointer text-sm font-semibold text-foreground">Optional proportional allocation</summary>
                                    <p class="mt-2 text-sm text-muted">Choose source rows and split each across HC codes. Proportions for each row must add up to 1.</p>
                                    @foreach ($allocations as $index => $allocation)
                                        <fieldset class="mt-4 space-y-4 border border-border p-4" wire:key="allocation-{{ $index }}">
                                            <legend class="text-sm font-semibold">Allocation {{ $index + 1 }}</legend>
                                            <x-ui.select :id="'allocation-row-'.$index" label="Exchange source row" wire:model="allocations.{{ $index }}.row" required>
                                                <option value="">Select a row</option>
                                                @foreach ($this->allocationRows as $row)
                                                    <option value="{{ $row['number'] }}">Row {{ $row['number'] }} · {{ $row['data']['HC'] ?? '' }} · {{ $row['data']['value'] ?? '' }} · {{ $row['data']['expenditure_type'] ?? '' }}</option>
                                                @endforeach
                                            </x-ui.select>
                                            <x-ui.textarea :id="'allocation-reason-'.$index" label="Allocation rationale" wire:model="allocations.{{ $index }}.reason" required />
                                            @foreach ($allocation['splits'] as $splitIndex => $split)
                                                <div class="grid gap-4 md:grid-cols-2" wire:key="allocation-{{ $index }}-split-{{ $splitIndex }}">
                                                    <x-ui.input :id="'allocation-code-'.$index.'-'.$splitIndex" :label="'HC code '.($splitIndex + 1)" wire:model="allocations.{{ $index }}.splits.{{ $splitIndex }}.code" required />
                                                    <x-ui.input :id="'allocation-ratio-'.$index.'-'.$splitIndex" :label="'Proportion '.($splitIndex + 1)" type="number" step="any" min="0" max="1" wire:model="allocations.{{ $index }}.splits.{{ $splitIndex }}.ratio" required />
                                                    @if (count($allocation['splits']) > 2)<x-ui.button type="button" variant="secondary" wire:click="removeAllocationSplit({{ $index }}, {{ $splitIndex }})">Remove split {{ $splitIndex + 1 }}</x-ui.button>@endif
                                                </div>
                                            @endforeach
                                            <div class="flex flex-wrap gap-2"><x-ui.button type="button" variant="secondary" wire:click="addAllocationSplit({{ $index }})">Add HC code</x-ui.button><x-ui.button type="button" variant="secondary" wire:click="removeAllocation({{ $index }})">Remove allocation</x-ui.button></div>
                                        </fieldset>
                                    @endforeach
                                    <div class="mt-4"><x-ui.button type="button" variant="secondary" wire:click="addAllocation">Add allocation</x-ui.button></div>
                                </details>
                                <p class="mt-2 text-xs text-muted">Required fields: period, geography, expenditure type, value (round currency), SHA 2011 HC and its classification version. Only observed records may be used.</p>
                            @endif
                        </div>
                    <x-ui.select label="Accounting round" wire:model.live="round" required>
                        <option value="">Select accounting round</option>
                        @foreach ($this->accountingRounds as $accountingRound)
                            <option value="{{ $accountingRound->id }}">{{ $accountingRound->name }} · {{ $accountingRound->periods->pluck('label')->join(', ') }}</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.select label="Period" wire:model.live="period" required>
                        <option value="">Select period</option>
                        @foreach ($this->availablePeriods as $availablePeriod)<option value="{{ $availablePeriod }}">{{ $availablePeriod }}</option>@endforeach
                    </x-ui.select>
                    <x-ui.select label="Geography" wire:model.live="geography" required>
                        <option value="">Select geography</option>
                        @foreach ($this->availableGeographies as $availableGeography)<option value="{{ $availableGeography }}">{{ $availableGeography }}</option>@endforeach
                    </x-ui.select>
                    <x-ui.input label="Account version" wire:model="version" required />
                    <x-ui.input label="Expected total (optional)" type="number" step="0.01" wire:model="expectedTotal" />
                    <div class="md:col-span-2 flex justify-end border-t border-border pt-5"><x-ui.button type="submit" :disabled="! auth()->user()->can('view:exchange-datasets') || $this->exchangeInputs->isEmpty()" wire:loading.attr="disabled"><span wire:loading.remove wire:target="assemble">Assemble draft account</span><span wire:loading wire:target="assemble">Assembling...</span></x-ui.button></div>
                    @if ($errors->any())
                        <x-ui.alert variant="danger" title="Account could not be assembled">
                            <ul class="list-disc space-y-1 pl-5" role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                        </x-ui.alert>
                    @endif
                </form>
            </x-ui.panel>
        @endif
    @else
        @php
            $titles = ['sha-accounts' => ['System of Health Accounts', 'Review versioned SHA 2011 account outputs and immutable source-data lineage.'], 'account-releases' => ['Account releases', 'Review approved SHA accounts that are ready to enter a statistical release package.'], 'reconciliation-checks' => ['Reconciliation checks', 'Inspect read-only reconciliation results and quantified discrepancies.'], 'balancing-adjustments' => ['Balancing adjustments', 'Review approved and pending estimated adjustment rows.']];
            $page = $titles[$view] ?? $titles['sha-accounts'];
            $currencyPlaces = app(\App\Services\DisplaySettings::class)->currencyDecimalPlaces();
        @endphp
        <x-layout.page-header eyebrow="Health Accounts Engine" :title="$page[0]" :description="$page[1]">
            @if ($view === 'sha-accounts')
                <x-slot name="actions"><x-ui.button :href="route('workspace.sha.accounts.create')"><x-ui.icon name="plus" size="4" /> Add account</x-ui.button></x-slot>
            @endif
        </x-layout.page-header>

        @if ($message)<x-ui.alert variant="info" title="Account workspace">{{ $message }}</x-ui.alert>@endif
        <x-ui.validation-summary />

        @if ($view === 'reconciliation-checks')
            <x-ui.panel title="Reconciliation check register" description="Read-only checks quantify account differences without changing source or mapped facts.">
                 <x-data.table><table class="min-w-full divide-y divide-border text-left"><caption class="sr-only">SHA reconciliation checks</caption><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Account</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Check</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Expected</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Actual</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Difference</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th></tr></thead><tbody class="divide-y divide-border">@forelse ($this->reconciliationChecks as $check)<tr><td class="px-5 py-4 text-sm text-foreground">{{ $check->account->period }} · {{ $check->account->geography }} · {{ $check->account->version }}</td><td class="px-5 py-4 text-sm text-muted">{{ $check->check_type }}@foreach ($check->details['evidence_decisions'] ?? [] as $decision)<p class="mt-1 text-xs text-foreground">Resolved competing evidence: {{ $decision['reason'] }} ({{ str($decision['method'])->replace('_', ' ')->headline() }})</p>@endforeach</td><td class="px-5 py-4 text-sm text-muted">{{ $check->expected_value !== null ? Number::format((float) $check->expected_value, precision: $currencyPlaces) : '—' }}</td><td class="px-5 py-4 text-sm text-muted">{{ $check->actual_value !== null ? Number::format((float) $check->actual_value, precision: $currencyPlaces) : '—' }}</td><td class="px-5 py-4 text-sm text-muted">{{ $check->difference !== null ? Number::format((float) $check->difference, precision: $currencyPlaces) : '—' }}</td><td class="px-5 py-4"><x-ui.badge :variant="$check->status->value === 'PASS' ? 'success' : 'danger'">{{ $check->status->value }}</x-ui.badge></td></tr>@empty<x-data.empty-row :colspan="6" title="No reconciliation checks yet" description="Checks appear after a SHA account has been assembled and reconciliation has been run." icon="accounts" />@endforelse</tbody></table></x-data.table>
            </x-ui.panel>
        @elseif ($view === 'balancing-adjustments')
            <x-ui.panel title="Balancing adjustment register" description="Adjustments remain append-only, provenance-stamped, and separately reviewable from original account facts.">
                <x-slot name="actions">@if ($this->adjustmentAccounts->isNotEmpty())<x-ui.button type="button" wire:click="openAdjustmentForm">New adjustment</x-ui.button>@endif</x-slot>
                @if ($showAdjustmentForm)
                    <form wire:submit="createAdjustment" class="mb-5 grid gap-4 rounded-md border border-border bg-surface-muted p-4 md:grid-cols-2">
                        <x-ui.select label="Account" wire:model="adjustmentAccountId" required><option value="">Select account</option>@foreach ($this->adjustmentAccounts as $account)<option value="{{ $account->id }}">{{ $account->period }} · {{ $account->geography }} · {{ $account->version }}</option>@endforeach</x-ui.select>
                        <x-ui.input label="Value" type="number" step="0.01" wire:model="adjustmentValue" required />
                        <x-ui.input label="Method" wire:model="adjustmentMethod" required />
                        <x-ui.input label="Reliability" wire:model="adjustmentReliability" required />
                        <x-ui.textarea label="Assumptions" wire:model="adjustmentAssumptions" required />
                        <div class="flex items-end justify-end gap-2"><x-ui.button type="button" variant="secondary" wire:click="$set('showAdjustmentForm', false)">Cancel</x-ui.button><x-ui.button type="submit" wire:loading.attr="disabled"><span wire:loading.remove wire:target="createAdjustment">Submit adjustment</span><span wire:loading wire:target="createAdjustment">Submitting...</span></x-ui.button></div>
                    </form>
                @endif
                <x-data.table><table class="min-w-full divide-y divide-border text-left"><caption class="sr-only">SHA balancing adjustments</caption><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Account</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Value</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Method</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Reliability</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Assumptions</th><th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Action</th></tr></thead><tbody class="divide-y divide-border">@forelse ($this->balancingAdjustments as $adjustment)<tr><td class="px-5 py-4 text-sm text-foreground">{{ $adjustment->account->period }} · {{ $adjustment->account->geography }} · {{ $adjustment->account->version }}</td><td class="px-5 py-4 text-sm text-muted">{{ Number::format((float) $adjustment->value, precision: $currencyPlaces) }}</td><td class="px-5 py-4 text-sm text-muted">{{ $adjustment->method }}</td><td class="px-5 py-4 text-sm text-muted">{{ $adjustment->reliability }}</td><td class="px-5 py-4"><x-ui.badge :variant="$adjustment->status->value === 'APPROVED' ? 'success' : ($adjustment->status->value === 'REJECTED' ? 'danger' : 'warning')">{{ $adjustment->status->value }}</x-ui.badge></td><td class="px-5 py-4 text-xs text-muted">{{ $adjustment->assumptions }}</td><td class="whitespace-nowrap px-5 py-4 text-right">@if ($adjustment->status->value === 'PENDING')<x-ui.button type="button" size="compact" wire:click="approveAdjustment({{ $adjustment->id }})" wire:loading.attr="disabled" wire:target="approveAdjustment({{ $adjustment->id }})"><span wire:loading.remove wire:target="approveAdjustment({{ $adjustment->id }})">Approve</span><span wire:loading wire:target="approveAdjustment({{ $adjustment->id }})">Approving...</span></x-ui.button>@else<span class="text-xs text-muted">No action</span>@endif</td></tr>@empty<x-data.empty-row :colspan="7" title="No balancing adjustments yet" description="Approved or pending adjustments appear here after a reconciliation gap is explicitly addressed." icon="accounts" />@endforelse</tbody></table></x-data.table>
            </x-ui.panel>
        @elseif ($view === 'account-releases')
            <x-ui.panel title="Release-ready SHA accounts" description="Approved accounts are eligible for selection in a statistical release package; package governance remains in Analytics & Publication.">
                <div class="space-y-3">@forelse ($this->releaseAccounts as $account)<article wire:key="release-account-{{ $account->id }}" class="rounded-md border border-border p-4"><div class="flex flex-wrap items-start justify-between gap-4"><div><h2 class="text-sm font-semibold text-foreground">{{ $account->period }} · {{ $account->geography }} · {{ $account->version }}</h2><p class="mt-1 text-xs text-muted">{{ $account->account_id }} · Method {{ $account->method_version }}</p></div><x-ui.badge variant="success">APPROVED</x-ui.badge></div><div class="mt-3 grid gap-3 text-xs sm:grid-cols-3"><div><dt class="text-muted">Rows</dt><dd class="mt-1 font-semibold text-foreground">{{ $account->rows->count() }}</dd></div><div><dt class="text-muted">Reconciliation</dt><dd class="mt-1 font-semibold text-foreground">{{ $account->reconciliationChecks->last()?->status->value ?? 'Not run' }}</dd></div><div><dt class="text-muted">Adjustments</dt><dd class="mt-1 font-semibold text-foreground">{{ $account->balancingAdjustments->count() }}</dd></div></div></article>@empty<x-ui.empty-state title="No approved accounts ready for release" description="Approve a SHA account before selecting it in a statistical release package." icon="accounts" />@endforelse</div>
            </x-ui.panel>
        @else
            <x-ui.panel title="Account register" description="Current and capital expenditure remain distinct, as do partial coverage and zero values.">
                @forelse ($this->accounts as $account)
                    <article wire:key="sha-account-{{ $account->id }}" class="rounded-md border border-border p-5">
                        <div class="flex flex-wrap items-start justify-between gap-4"><div><h2 class="text-sm font-semibold text-foreground">{{ $account->period }} · {{ $account->geography }} · {{ $account->version }}</h2><p class="mt-1 text-xs text-muted">{{ $account->account_id }} · Method {{ $account->method_version }}</p></div><x-ui.badge :variant="$account->status->value === 'APPROVED' ? 'success' : ($account->status->value === 'REJECTED' ? 'danger' : 'warning')">{{ str($account->status->value)->lower()->headline() }}</x-ui.badge></div>
                         @foreach ($account->source_lineage ?? [] as $source)
                            @if (isset($source['exchange_version_id']))
                                <p class="mt-2 text-xs text-muted">Pinned Exchange version #{{ $source['exchange_version_id'] }} · {{ $source['dataset_key'] ?? 'Prepared dataset' }} · {{ $source['selection_reason'] ?? 'Source selection not recorded' }}</p>
                             @endif
                             @foreach ($source['evidence_decisions'] ?? [] as $decision)
                                 <div class="mt-2 border-l-2 border-border pl-3 text-xs text-foreground">
                                     <p class="font-semibold">Competing evidence: {{ str($decision['method'])->replace('_', ' ')->headline() }} · {{ $decision['reason'] }}</p>
                                     @foreach ($decision['candidates'] as $candidate)
                                         <p class="text-muted">Exchange #{{ $candidate['exchange_version_id'] }} · row {{ $candidate['row'] }} · {{ $candidate['HC'] }} · {{ $candidate['amount'] }} · weight {{ $decision['weights'][$candidate['id']] }}</p>
                                     @endforeach
                                 </div>
                             @endforeach
                         @endforeach
                        <div class="mt-4 grid gap-3 text-xs sm:grid-cols-4"><div><dt class="text-muted">Rows</dt><dd class="mt-1 font-semibold text-foreground">{{ $account->rows->count() }}</dd></div><div><dt class="text-muted">Current</dt><dd class="mt-1 font-semibold text-foreground">{{ Number::format((float) $account->rows->where('expenditure_type', 'CURRENT')->sum('value'), precision: $currencyPlaces) }}</dd></div><div><dt class="text-muted">Capital</dt><dd class="mt-1 font-semibold text-foreground">{{ Number::format((float) $account->rows->where('expenditure_type', 'CAPITAL')->sum('value'), precision: $currencyPlaces) }}</dd></div><div><dt class="text-muted">Reconciliation</dt><dd class="mt-1 font-semibold text-foreground">{{ $account->reconciliationChecks->last()?->status->value ?? 'Not run' }}</dd></div></div>
                        @if ($account->qualityFindings->isNotEmpty())<details class="mt-4 border-t border-border pt-4"><summary class="cursor-pointer text-xs font-semibold text-warning">{{ $account->qualityFindings->count() }} quality finding(s)</summary><ul class="mt-2 list-disc space-y-1 pl-5 text-xs text-warning">@foreach ($account->qualityFindings as $finding)<li>{{ $finding->message }}</li>@endforeach</ul></details>@endif
                        <div class="mt-4 flex flex-wrap justify-end gap-2">@if ($account->status->value === 'DRAFT')<x-ui.button size="sm" variant="secondary" type="button" wire:click="submitForReview({{ $account->id }})" wire:loading.attr="disabled" wire:target="submitForReview({{ $account->id }})"><span wire:loading.remove wire:target="submitForReview({{ $account->id }})">Submit for review</span><span wire:loading wire:target="submitForReview({{ $account->id }})">Submitting...</span></x-ui.button>@elseif ($account->status->value === 'REVIEW')<x-ui.button size="sm" type="button" wire:click="approve({{ $account->id }})" wire:loading.attr="disabled" wire:target="approve({{ $account->id }})"><span wire:loading.remove wire:target="approve({{ $account->id }})">Approve</span><span wire:loading wire:target="approve({{ $account->id }})">Approving...</span></x-ui.button><x-ui.input aria-label="Rejection reason for {{ $account->version }}" placeholder="Rejection reason" wire:model="rejectionReason" /><x-ui.button size="sm" variant="danger" type="button" wire:click="reject({{ $account->id }})" wire:loading.attr="disabled" wire:target="reject({{ $account->id }})"><span wire:loading.remove wire:target="reject({{ $account->id }})">Reject</span><span wire:loading wire:target="reject({{ $account->id }})">Rejecting...</span></x-ui.button>@endif<x-ui.button size="sm" variant="secondary" type="button" wire:click="reconcile({{ $account->id }})" wire:loading.attr="disabled" wire:target="reconcile({{ $account->id }})"><span wire:loading.remove wire:target="reconcile({{ $account->id }})">Refresh reconciliation</span><span wire:loading wire:target="reconcile({{ $account->id }})">Refreshing...</span></x-ui.button></div>
                        <details class="mt-4 border-t border-border pt-4"><summary class="cursor-pointer text-xs font-semibold text-primary">View account rows and lineage</summary><div class="mt-3 overflow-x-auto"><table class="min-w-full text-left text-xs"><thead class="bg-surface-muted"><tr><th class="px-2 py-2 text-xs font-semibold uppercase tracking-wider text-muted">HC</th><th class="px-2 py-2 text-xs font-semibold uppercase tracking-wider text-muted">HP</th><th class="px-2 py-2 text-xs font-semibold uppercase tracking-wider text-muted">HF</th><th class="px-2 py-2 text-xs font-semibold uppercase tracking-wider text-muted">FS</th><th class="px-2 py-2 text-xs font-semibold uppercase tracking-wider text-muted">Type</th><th class="px-2 py-2 text-xs font-semibold uppercase tracking-wider text-muted">Value</th><th class="px-2 py-2 text-xs font-semibold uppercase tracking-wider text-muted">Coverage</th></tr></thead><tbody>@foreach ($account->rows as $row)<tr class="border-b border-border"><td class="px-2 py-2">{{ $row->coordinate('HC') ?? '—' }}</td><td class="px-2 py-2">{{ $row->coordinate('HP') ?? '—' }}</td><td class="px-2 py-2">{{ $row->coordinate('HF') ?? '—' }}</td><td class="px-2 py-2">{{ $row->coordinate('FS') ?? '—' }}</td><td class="px-2 py-2">{{ $row->expenditure_type }} · {{ $row->value_type->value }}</td><td class="px-2 py-2">{{ $row->value !== null ? Number::format((float) $row->value, precision: $currencyPlaces) : '—' }} {{ $row->unit }}</td><td class="px-2 py-2">{{ $row->coverage_status->value }}</td></tr>@endforeach</tbody></table></div></details>
                    </article>
                @empty
                    <x-ui.empty-state title="No SHA accounts yet" description="Assemble an account after canonical SHA facts have been produced." icon="accounts" />
                @endforelse
            </x-ui.panel>
        @endif
    @endif
</div>
