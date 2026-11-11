<?php

use App\Enums\ShaReconciliationStatus;
use App\Http\Middleware\PersistAccountingRound;
use App\Models\AccountingRound;
use App\Models\CanonicalShaFact;
use App\Models\ShaAccount;
use App\Models\ShaBalancingAdjustment;
use App\Models\ShaReconciliationCheck;
use App\Services\ShaAccountService;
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

    public string $inputMode = 'exchange';

    public string $exchangeDatasetId = '';

    public string $sourceSelectionReason = '';

    public string $allocationRow = '';

    public string $allocationReason = '';

    public string $allocationFirstCode = '';

    public string $allocationFirstRatio = '';

    public string $allocationSecondCode = '';

    public string $allocationSecondRatio = '';

    /** @var array<int, int> */
    public array $selectedFactIds = [];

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
        $this->geography = $this->availableGeographies[0] ?? '';
        $this->version = $this->nextVersion();
        $this->preselectFacts();
    }

    public function updatedInputMode(): void
    {
        $this->exchangeDatasetId = '';
        $this->preselectScope();
    }

    public function updatedExchangeDatasetId(): void
    {
        $this->preselectScope();
    }

    public function updatedGeography(): void
    {
        $this->version = $this->nextVersion();
        $this->preselectFacts();
    }

    public function updatedRound(): void
    {
        $this->exchangeDatasetId = '';
        $round = $this->accountingRounds->firstWhere('id', (int) $this->round);
        if ($round === null) {
            throw ValidationException::withMessages(['round' => 'Select an open accounting round.']);
        }
        session()->put(PersistAccountingRound::SESSION_KEY, $round->id);
        $this->period = $round?->periods->first()?->label ?? '';
        $this->geography = $this->availableGeographies[0] ?? '';
        $this->version = $this->nextVersion();
        $this->preselectFacts();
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
        if ($this->inputMode === 'exchange') {
            $allocations = $this->allocationRow === '' ? [] : [['row' => $this->allocationRow, 'reason' => $this->allocationReason, 'splits' => [
                ['code' => $this->allocationFirstCode, 'ratio' => $this->allocationFirstRatio],
                ['code' => $this->allocationSecondCode, 'ratio' => $this->allocationSecondRatio],
            ]]];
            $this->accountService->assembleFromExchange(auth()->user(), [...$attributes, 'exchange_dataset_id' => $this->exchangeDatasetId, 'source_selection_reason' => $this->sourceSelectionReason, 'allocations' => $allocations]);
        } else {
            $this->accountService->assemble(auth()->user(), [...$attributes, 'canonical_sha_fact_ids' => $this->selectedFactIds === [] ? null : $this->selectedFactIds]);
        }
        $this->message = 'Draft SHA account assembled for review.';
        $this->view = 'index';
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
            ->get();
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
    public function eligibleFacts()
    {
        return CanonicalShaFact::query()
            ->with(['sourceRow.stagedSource.submission', 'mappingRule'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('period', $this->period)
            ->where('geography', $this->geography)
            ->whereHas('mappingRule', fn ($query) => $query->where('status', 'APPROVED'))
            ->latest()
            ->limit(200)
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
    public function exchangeScopes(): Collection
    {
        $inputs = $this->exchangeDatasetId === '' ? $this->exchangeInputs : $this->exchangeInputs->where('id', (int) $this->exchangeDatasetId);

        return $inputs->flatMap(fn ($input) => collect($input->records)->pluck('data')
            ->filter(fn ($data) => is_array($data) && filled($data['period'] ?? null) && filled($data['geography'] ?? null))
            ->map(fn ($data) => ['period' => $data['period'], 'geography' => $data['geography']]))
            ->unique(fn (array $scope): string => $scope['period'].':'.$scope['geography'])->values();
    }

    #[Computed]
    public function reconciliationChecks()
    {
        return ShaReconciliationCheck::query()
            ->with('account')
            ->whereHas('account', fn ($query) => $query->where('country_code', config('health_financing.instance.country_code'))->where('accounting_round_id', $this->activeRoundId()))
            ->latest()
            ->limit(100)
            ->get();
    }

    #[Computed]
    public function balancingAdjustments()
    {
        return ShaBalancingAdjustment::query()
            ->with('account')
            ->whereHas('account', fn ($query) => $query->where('country_code', config('health_financing.instance.country_code'))->where('accounting_round_id', $this->activeRoundId()))
            ->latest()
            ->limit(100)
            ->get();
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
            ->get();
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
            ->get();
    }

    #[Computed]
    public function availablePeriods(): array
    {
        if ($this->inputMode === 'exchange') {
            $periods = $this->accountingRounds->firstWhere('id', $this->activeRoundId())?->periods->pluck('label') ?? collect();

            return $this->exchangeScopes->pluck('period')->intersect($periods)->unique()->values()->all();
        }
        if ($this->round !== '') {
            return $this->accountingRounds->firstWhere('id', (int) $this->round)?->periods->pluck('label')->values()->all() ?? [];
        }

        return $this->factScopes()->pluck('period')->unique()->values()->all();
    }

    #[Computed]
    public function availableGeographies(): array
    {
        if ($this->inputMode === 'exchange') {
            return $this->exchangeScopes->where('period', $this->period)->pluck('geography')->unique()->values()->all();
        }
        return $this->factScopes()
            ->where('period', $this->period)
            ->pluck('geography')
            ->unique()
            ->values()
            ->all();
    }

    #[Computed]
    public function factScopes(): Collection
    {
        return CanonicalShaFact::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->whereHas('mappingRule', fn ($query) => $query->where('status', 'APPROVED'))
            ->distinct()
            ->orderByDesc('period')
            ->orderBy('geography')
            ->get(['period', 'geography']);
    }

    private function preselectScope(): void
    {
        if ($this->inputMode === 'exchange') {
            $this->period = $this->availablePeriods[0] ?? '';
            $this->geography = $this->availableGeographies[0] ?? '';
            $this->version = $this->nextVersion();

            return;
        }
        if ($this->round !== '') {
            $round = AccountingRound::query()->where('country_code', config('health_financing.instance.country_code'))->with('periods')->find((int) $this->round);
            $this->period = $round?->periods->first()?->label ?? '';
        }
        $first = $this->period !== '' ? $this->factScopes()->firstWhere('period', $this->period) : $this->factScopes()->first();

        if ($first === null) {
            return;
        }
        $this->period = $this->period !== '' ? $this->period : $first->period;
        $this->geography = $first->geography;
        $this->version = $this->nextVersion();
        $this->preselectFacts();
    }

    private function preselectFacts(): void
    {
        $this->selectedFactIds = $this->eligibleFacts->modelKeys();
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
        return ShaAccount::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('accounting_round_id', $this->activeRoundId())
            ->findOrFail($accountId);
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
        <x-layout.page-header eyebrow="Applications / Health Accounts" title="Assemble SHA account" description="Bind a compatible, pinned Exchange version to an accounting round and assemble an account for review.">
            <x-slot name="actions"><x-ui.button :href="route('workspace.sha.accounts.view', ['shaView' => 'sha-accounts'])" wire:navigate variant="secondary"><x-ui.icon name="arrow-left" size="4" /> Back to accounts</x-ui.button></x-slot>
        </x-layout.page-header>

        <div class="max-w-md"><x-ui.select id="account-input-source" label="Input source" wire:model.live="inputMode" required>
            <option value="exchange">Compatible Data Exchange version</option>
            <option value="canonical">Approved canonical facts (legacy)</option>
        </x-ui.select></div>

        @if (empty($this->availablePeriods))
            @if ($inputMode === 'exchange' && ! auth()->user()->can('view:exchange-datasets'))
                <x-ui.alert variant="warning" title="Exchange access required">Ask an administrator for Exchange dataset access before binding an input.</x-ui.alert>
            @elseif ($inputMode === 'canonical')
                <x-ui.empty-state title="No approved canonical facts yet" description="Complete cross-walks and map source rows to approved rules before assembling an account." icon="accounts" />
            @else
                <x-ui.empty-state title="No eligible Exchange input scope" description="Open an accounting round and admit compatible Exchange evidence for one of its reporting periods before assembling an account." icon="accounts" />
            @endif
        @else
            <x-ui.panel title="Account scope" description="Exchange admission is independent of Health Accounts compatibility. Managers can prepare incompatible data through Data Processing mappings.">
                    <form wire:submit="assemble" class="grid gap-4 md:grid-cols-2">
                    @if ($inputMode === 'exchange')
                        <div class="md:col-span-2">
                            @if (! auth()->user()->can('view:exchange-datasets'))
                                <x-ui.alert variant="warning" title="Exchange access required">Ask an administrator for Exchange dataset access before binding an input.</x-ui.alert>
                            @elseif ($this->exchangeInputs->isEmpty())
                                <x-ui.empty-state title="No compatible Exchange versions" description="Ask a manager to prepare and admit data matching the Health Accounts field meanings and SHA classifications. Non-NHA datasets remain available in Data Exchange." icon="accounts" />
                            @else
                                <x-ui.select id="account-exchange-version" label="Pinned Exchange input version" wire:model.live="exchangeDatasetId" required>
                                    <option value="">Select exact version</option>
                                    @foreach ($this->exchangeInputs as $input)
                                        <option value="{{ $input->id }}">{{ $input->metadata['name'] ?? $input->metadata['dataset_key'] ?? 'Dataset' }} · version {{ $input->version_number ?? $input->id }} · {{ $input->metadata['coverage'] ?? 'Coverage unspecified' }}</option>
                                    @endforeach
                                </x-ui.select>
                                <div class="mt-4"><x-ui.textarea id="account-source-selection" label="Why this evidence is authoritative for this account" wire:model="sourceSelectionReason" required hint="Record your Health Accounts selection decision; other Exchange evidence remains available for other uses." /></div>
                                <details class="mt-4 border-t border-border pt-4">
                                    <summary class="cursor-pointer text-sm font-semibold text-foreground">Optional proportional allocation</summary>
                                    <p class="mt-2 text-sm text-muted">Split one numbered Exchange row between two HC codes. Proportions must add up to 1.</p>
                                    <div class="mt-4 grid gap-4 md:grid-cols-2">
                                        <x-ui.input id="allocation-row" label="Exchange row number" type="number" min="1" wire:model="allocationRow" />
                                        <x-ui.input id="allocation-first-code" label="First HC code" wire:model="allocationFirstCode" />
                                        <x-ui.input id="allocation-first-ratio" label="First proportion" type="number" step="any" min="0" max="1" wire:model="allocationFirstRatio" />
                                        <x-ui.input id="allocation-second-code" label="Second HC code" wire:model="allocationSecondCode" />
                                        <x-ui.input id="allocation-second-ratio" label="Second proportion" type="number" step="any" min="0" max="1" wire:model="allocationSecondRatio" />
                                        <x-ui.textarea id="allocation-reason" label="Allocation rationale" wire:model="allocationReason" />
                                    </div>
                                </details>
                                <p class="mt-2 text-xs text-muted">Required fields: period, geography, expenditure type, value (round currency), SHA 2011 HC and its classification version. Only observed records may be used.</p>
                            @endif
                        </div>
                    @endif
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
                    @if ($inputMode === 'canonical')<div class="md:col-span-2">
                        <div class="flex items-baseline justify-between gap-3">
                            <div>
                                <p class="text-sm font-semibold text-foreground">Canonical facts</p>
                                <p class="mt-1 text-xs text-muted">Select the approved facts to include in this account snapshot.</p>
                            </div>
                            <span class="text-xs font-semibold text-muted">{{ count($selectedFactIds) }} selected</span>
                        </div>
                        <div class="mt-3 overflow-x-auto rounded-md border border-border">
                            <table class="min-w-full text-left text-sm">
                                <thead class="bg-surface-muted"><tr><th class="w-12 px-4 py-3"><span class="sr-only">Select</span></th><th class="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Fact</th><th class="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Source</th><th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Value</th></tr></thead>
                                <tbody class="divide-y divide-border">
                                    @forelse ($this->eligibleFacts as $fact)
                                        <tr wire:key="account-fact-{{ $fact->id }}">
                                            <td class="px-4 py-3"><input type="checkbox" value="{{ $fact->id }}" wire:model="selectedFactIds" aria-label="Include {{ $fact->sourceRow?->source_label ?? 'canonical fact' }}" class="rounded border-border text-primary focus:ring-primary" /></td>
                                            <td class="px-4 py-3"><p class="font-medium text-foreground">{{ $fact->sourceRow?->source_label ?? 'Canonical SHA fact' }}</p><p class="text-xs text-muted">{{ $fact->expenditure_type?->value ?? 'SHA fact' }} · {{ $fact->icha_dimensions['health_care_function'] ?? 'Function not recorded' }}</p></td>
                                            <td class="px-4 py-3 text-xs text-muted">{{ $fact->sourceRow?->stagedSource?->submission?->source_name ?? 'Source not recorded' }} · {{ $fact->sourceRow?->stagedSource?->original_filename ?? 'Preserved payload' }}</td>
                                            <td class="px-4 py-3 text-right text-sm text-foreground">{{ Number::format((float) $fact->value, precision: config('health_financing.display.currency_decimal_places', 2)) }} {{ $fact->unit }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="4" class="px-4 py-6 text-center text-sm text-muted">No approved facts match this round, period, and geography.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>@endif
                    <div class="md:col-span-2 flex justify-end border-t border-border pt-5"><x-ui.button type="submit" :disabled="$inputMode === 'exchange' && (! auth()->user()->can('view:exchange-datasets') || $this->exchangeInputs->isEmpty())" wire:loading.attr="disabled"><span wire:loading.remove wire:target="assemble">Assemble draft account</span><span wire:loading wire:target="assemble">Assembling...</span></x-ui.button></div>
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
            $currencyPlaces = config('health_financing.display.currency_decimal_places', 2);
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
                <x-data.table><table class="min-w-full divide-y divide-border text-left"><caption class="sr-only">SHA reconciliation checks</caption><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Account</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Check</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Expected</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Actual</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Difference</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th></tr></thead><tbody class="divide-y divide-border">@forelse ($this->reconciliationChecks as $check)<tr><td class="px-5 py-4 text-sm text-foreground">{{ $check->account->period }} · {{ $check->account->geography }} · {{ $check->account->version }}</td><td class="px-5 py-4 text-sm text-muted">{{ $check->check_type }}</td><td class="px-5 py-4 text-sm text-muted">{{ $check->expected_value !== null ? Number::format((float) $check->expected_value, precision: $currencyPlaces) : '—' }}</td><td class="px-5 py-4 text-sm text-muted">{{ $check->actual_value !== null ? Number::format((float) $check->actual_value, precision: $currencyPlaces) : '—' }}</td><td class="px-5 py-4 text-sm text-muted">{{ $check->difference !== null ? Number::format((float) $check->difference, precision: $currencyPlaces) : '—' }}</td><td class="px-5 py-4"><x-ui.badge :variant="$check->status->value === 'PASS' ? 'success' : 'danger'">{{ $check->status->value }}</x-ui.badge></td></tr>@empty<x-data.empty-row :colspan="6" title="No reconciliation checks yet" description="Checks appear after a SHA account has been assembled and reconciliation has been run." icon="accounts" />@endforelse</tbody></table></x-data.table>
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
