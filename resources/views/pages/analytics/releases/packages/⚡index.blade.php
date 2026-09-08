<?php

use App\Enums\StatisticalReleasePackageStatus;
use App\Enums\GeographyLevel;
use App\Models\DerivedIndicator;
use App\Models\ShaAccount;
use App\Models\StatisticalReleasePackage;
use App\Services\StatisticalReleasePackageService;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'round', except: '')]
    public string $round = '';

    #[Url(as: 'status', except: 'all')]
    public string $statusFilter = 'all';

    public string $view = 'catalogue';

    public ?string $message = null;

    public string $referencePeriod = '';

    public string $version = 'release-v1';

    public string $geography = 'national';

    public bool $isPartial = false;

    public string $excludedOutputs = '';

    public string $domainGaps = '';

    public string $limitations = '';

    public array $selectedAccounts = [];

    public array $selectedIndicators = [];

    public string $rejectionReason = '';

    public ?int $rejectionPackageId = null;

    public string $governanceReason = '';

    public ?int $replacementPackageId = null;

    public ?string $governanceAction = null;

    public ?int $governancePackageId = null;

    private StatisticalReleasePackageService $packageService;

    public function mount(): void
    {
        if (request()->routeIs('workspace.releases.create')) {
            $this->view = 'create';
            $this->syncPeriodToApprovedOutputs();
            $this->syncGeographyToApprovedAccounts();
            $this->syncReleaseVersionToAvailable();

            return;
        }
        $requestedView = (string) (request()->route('releaseView') ?? request()->query('view', 'catalogue'));
        $this->view = 'catalogue';
        $requestedStatus = (string) request()->query('status', '');
        $this->statusFilter = in_array($requestedStatus, ['all', 'CURRENT', ...array_map(fn ($status): string => $status->value, StatisticalReleasePackageStatus::cases())], true)
            ? $requestedStatus
            : match ($requestedView) {
                'draft-packages' => 'DRAFT',
                'review-queue' => 'REVIEW',
                'current-package' => 'CURRENT',
                default => 'all',
            };
    }

    public function boot(StatisticalReleasePackageService $packageService): void
    {
        $this->packageService = $packageService;
    }

    public function updatedSearch(): void
    {
        unset($this->packages);
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        unset($this->packages);
        $this->resetPage();
    }

    public function updatedReferencePeriod(): void
    {
        $this->reset('selectedAccounts', 'selectedIndicators');
        $this->syncGeographyToApprovedAccounts();
        $this->syncReleaseVersionToAvailable();
    }

    public function updatedGeography(): void
    {
        $this->reset('selectedAccounts', 'selectedIndicators');
    }

    public function create(): void
    {
        $this->authorize('create', StatisticalReleasePackage::class);
        $this->view = 'create';
        $this->syncPeriodToApprovedOutputs();
        $this->syncGeographyToApprovedAccounts();
        $this->syncReleaseVersionToAvailable();
    }

    public function index(): void
    {
        $this->view = 'catalogue';
        $this->message = null;
    }

    public function assemble(): void
    {
        $items = collect($this->selectedAccounts)->map(fn ($id): array => ['type' => 'sha_account', 'id' => (int) $id])->merge(collect($this->selectedIndicators)->map(fn ($id): array => ['type' => 'derived_indicator', 'id' => (int) $id]))->values()->all();
        $this->packageService->assemble(auth()->user(), [
            'reference_period' => $this->referencePeriod, 'version' => $this->version,
            'scope' => ['geography' => $this->geography], 'is_partial' => $this->isPartial,
            'excluded_outputs' => $this->parseLines($this->excludedOutputs), 'domain_gaps' => $this->parseLines($this->domainGaps),
            'limitations' => $this->parseLines($this->limitations), 'quality_assessment' => ['status' => 'PENDING'],
            'accounting_round_id' => $this->round !== '' ? (int) $this->round : null,
        ], $items);
        $this->message = 'Draft statistical release package assembled.';
        $this->view = 'catalogue';
    }

    public function submit(int $packageId): void
    {
        $package = $this->package($packageId);
        $this->packageService->submitForReview($package, auth()->user());
        $this->message = 'Release package submitted for review.';
    }

    public function approve(int $packageId): void
    {
        $package = $this->package($packageId);
        $this->packageService->approve($package, auth()->user());
        $this->message = 'Release package approved and marked current for its period.';
    }

    public function reject(int $packageId): void
    {
        if (trim($this->rejectionReason) === '') {
            throw ValidationException::withMessages(['rejectionReason' => 'A rejection reason is required.']);
        }

        $package = $this->package($packageId);
        $this->packageService->reject($package, auth()->user(), $this->rejectionReason);
        $this->rejectionReason = '';
        $this->rejectionPackageId = null;
        $this->message = 'Release package rejected and preserved for audit.';
    }

    public function withdraw(int $packageId): void
    {
        $package = $this->package($packageId);
        $scope = $package->getAttribute('scope');
        $scope = is_array($scope) ? $scope : [];
        $this->packageService->withdraw(auth()->user(), auth()->user(), $package, $this->governanceReason, ['geography' => $scope['geography'] ?? 'national']);
        $this->closeGovernanceModal();
        $this->message = 'Release package withdrawn and removed from current eligibility.';
    }

    public function supersede(int $packageId): void
    {
        if ($this->replacementPackageId === null) {
            throw ValidationException::withMessages(['replacementPackageId' => 'Select an approved replacement package.']);
        }
        $package = $this->package($packageId);
        $replacement = StatisticalReleasePackage::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($this->replacementPackageId);
        $scope = $package->getAttribute('scope');
        $scope = is_array($scope) ? $scope : [];
        $this->packageService->supersede(auth()->user(), auth()->user(), $package, $replacement, ['reason' => $this->governanceReason, 'affected_scope' => ['geography' => $scope['geography'] ?? 'national'], 'impact' => ['replacement_required' => true], 'affected_dependencies' => $package->getAttribute('dependency_manifest')]);
        $this->closeGovernanceModal();
        $this->message = 'Release package superseded and replacement marked current.';
    }

    public function openWithdrawModal(int $packageId): void
    {
        $this->governanceAction = 'withdraw';
        $this->governancePackageId = $packageId;
        $this->governanceReason = '';
    }

    public function openSupersedeModal(int $packageId): void
    {
        $this->governanceAction = 'supersede';
        $this->governancePackageId = $packageId;
        $this->governanceReason = '';
        $this->replacementPackageId = null;
    }

    public function closeGovernanceModal(): void
    {
        $this->governanceAction = null;
        $this->governancePackageId = null;
        $this->governanceReason = '';
        $this->replacementPackageId = null;
        $this->resetValidation();
    }


    #[Computed]
    public function packages()
    {
        $packageQuery = StatisticalReleasePackage::query()
            ->with('items')
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when($this->round !== '', fn ($query) => $query->where('accounting_round_id', (int) $this->round))
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('version', 'like', $search)
                        ->orWhere('package_id', 'like', $search)
                        ->orWhere('reference_period', 'like', $search);
                });
            })
            ->when($this->statusFilter !== 'all' && $this->statusFilter !== 'CURRENT', fn ($query) => $query->where('status', $this->statusFilter));

        if ($this->statusFilter === 'CURRENT') {
            $packageQuery->where('status', 'APPROVED')->where('is_current', true);
        }

        return $packageQuery->latest()->paginate(15);
    }

    #[Computed]
    public function statusCounts(): array
    {
        $query = StatisticalReleasePackage::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('version', 'like', $search)
                        ->orWhere('package_id', 'like', $search)
                        ->orWhere('reference_period', 'like', $search);
                });
            });

        return [
            'all' => (clone $query)->count(),
            'CURRENT' => (clone $query)->where('status', 'APPROVED')->where('is_current', true)->count(),
            ...collect(StatisticalReleasePackageStatus::cases())->mapWithKeys(fn (StatisticalReleasePackageStatus $status): array => [$status->value => (clone $query)->where('status', $status)->count()])->all(),
        ];
    }

    #[Computed]
    public function replacementPackages()
    {
        return StatisticalReleasePackage::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'APPROVED')
            ->latest()
            ->limit(100)
            ->get();
    }

    #[Computed]
    public function accounts()
    {
        return ShaAccount::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'APPROVED')
            ->where('period', $this->referencePeriod)
            ->where('geography', $this->geography)
            ->when($this->round !== '', fn ($query) => $query->where('accounting_round_id', (int) $this->round))
            ->latest()
            ->limit(100)
            ->get();
    }

    #[Computed]
    public function indicators()
    {
        return $this->eligibleIndicators
            ->where('period', $this->referencePeriod)
            ->where('geography', $this->geography)
            ->values();
    }

    #[Computed]
    public function availablePeriods(): array
    {
        $accountPeriods = ShaAccount::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'APPROVED')
            ->when($this->round !== '', fn ($query) => $query->where('accounting_round_id', (int) $this->round))
            ->pluck('period');

        return $accountPeriods
            ->merge($this->eligibleIndicators->pluck('period'))
            ->unique()
            ->sortDesc()
            ->values()
            ->all();
    }

    #[Computed]
    public function availableGeographies(): array
    {
        $shaGeographies = ShaAccount::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'APPROVED')
            ->where('period', $this->referencePeriod)
            ->when($this->round !== '', fn ($query) => $query->where('accounting_round_id', (int) $this->round))
            ->distinct()
            ->orderBy('geography')
            ->pluck('geography')
            ->all();
        $indicatorGeographies = $this->eligibleIndicators
            ->where('period', $this->referencePeriod)
            ->pluck('geography')
            ->all();

        return collect([...$shaGeographies, ...$indicatorGeographies])->unique()->sort()->values()->all();
    }

    #[Computed]
    public function eligibleIndicators()
    {
        return DerivedIndicator::query()
            ->with(['contract', 'geographyRecord'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->whereHas('contract', fn ($query) => $query->where('status', 'APPROVED'))
            ->whereHas('geographyRecord', fn ($query) => $query->where('is_active', true))
            ->when($this->round !== '', fn ($query) => $query->where('accounting_round_id', (int) $this->round))
            ->latest()
            ->limit(100)
            ->get()
            ->filter(function (DerivedIndicator $indicator): bool {
                $geography = $indicator->geographyRecord;
                $contract = $indicator->contract;
                if ($geography === null || $contract === null || $indicator->geography !== $geography->code) {
                    return false;
                }
                $level = $geography->level instanceof GeographyLevel ? $geography->level->value : (string) $geography->level;
                $applicability = $contract->geography_applicability ?? 'national_only';

                return ($level === GeographyLevel::National->value && $applicability !== 'regional')
                    || ($level !== GeographyLevel::National->value && in_array($applicability, ['regional', 'national_and_regional'], true) && in_array($level, $contract->geography_levels ?? [], true) && $contract->geography_aggregation !== null);
            });
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', StatisticalReleasePackage::class);

        return $this->view();
    }

    private function package(int $packageId): StatisticalReleasePackage
    {
        $package = StatisticalReleasePackage::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($packageId);
        $this->authorize('update', $package);

        return $package;
    }

    private function parseLines(string $value): array
    {
        return collect(preg_split('/\r\n|\r|\n/', $value) ?: [])->map(fn (string $line): string => trim($line))->filter()->values()->all();
    }

    private function syncGeographyToApprovedAccounts(): void
    {
        $this->geography = $this->availableGeographies[0] ?? '';
    }

    private function syncPeriodToApprovedOutputs(): void
    {
        $this->referencePeriod = $this->availablePeriods[0] ?? '';
    }

    private function syncReleaseVersionToAvailable(): void
    {
        $version = 1;

        while (StatisticalReleasePackage::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('reference_period', $this->referencePeriod)
            ->where('version', 'release-v'.$version)
            ->exists()) {
            $version++;
        }

        $this->version = 'release-v'.$version;
    }
}

?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Analytics & Publication'], ['label' => 'Publication'], ['label' => $view === 'create' ? 'Create release package' : 'Release packages']]" />
    <x-layout.page-header eyebrow="Analytics & Publication" title="Statistical release packages" description="Assemble immutable country-period packages from approved accounts, derived indicators, quality findings, and release governance.">
        <x-slot name="actions">@if ($view === 'create')<x-ui.button :href="route('workspace.releases.view', ['releaseView' => 'catalogue'])" wire:navigate variant="secondary"><x-ui.icon name="arrow-left" size="4" /> Back to packages</x-ui.button>@else<x-ui.button :href="route('workspace.releases.create')"><x-ui.icon name="plus" size="4" /> Add package</x-ui.button>@endif</x-slot>
    </x-layout.page-header>

    @if ($message)
        <x-ui.alert variant="success">{{ $message }}</x-ui.alert>
    @endif
    <x-ui.validation-summary />

    @if ($view === 'create')
        <x-ui.panel title="Assemble statistical release package" description="Select only approved outputs. Partial packages must document exclusions, domain gaps, and accepted limitations.">
            <form wire:submit="assemble" class="space-y-6">
                <div class="grid gap-4 md:grid-cols-3"><x-ui.select wire:model.live="referencePeriod" label="Reference period" hint="Periods come from approved outputs in the selected accounting round." required><option value="">{{ $this->availablePeriods === [] ? 'No eligible periods available' : 'Select period' }}</option>@foreach ($this->availablePeriods as $availablePeriod)<option value="{{ $availablePeriod }}">{{ $availablePeriod }}</option>@endforeach</x-ui.select><x-ui.input wire:model="version" label="Release version" required /><x-ui.select wire:model.live="geography" label="Geography" hint="Geographies come from approved outputs for the selected period." required><option value="">{{ $this->availableGeographies === [] ? 'No eligible geographies available' : 'Select geography' }}</option>@foreach ($this->availableGeographies as $availableGeography)<option value="{{ $availableGeography }}">{{ $availableGeography }}</option>@endforeach</x-ui.select></div>
                <div class="grid gap-4 md:grid-cols-2">
                    <x-ui.panel title="Approved SHA accounts" description="Select the approved accounts this package will publish.">
                        <div class="space-y-3">
                            @if ($this->accounts->isEmpty())
                                <x-ui.empty-state title="No approved SHA accounts match this scope" description="Approve a SHA account for this period and geography before including it in a package." icon="accounts" />
                            @else
                                @foreach ($this->accounts as $account)
                                    <div class="flex items-start gap-3 rounded-md border border-border bg-surface-muted p-3 text-sm"><x-ui.checkbox wire:model="selectedAccounts" value="{{ $account->id }}" /><span><span class="block font-medium text-foreground">{{ $account->version }}</span><span class="block text-xs text-muted">{{ $account->period }} / {{ str($account->geography)->headline() }} · Approved SHA account</span></span></div>
                                @endforeach
                            @endif
                        </div>
                    </x-ui.panel>
                    <x-ui.panel title="Indicators" description="Select the calculated indicators this package will publish.">
                        <div class="space-y-3">
                            @if ($this->indicators->isEmpty())
                                <x-ui.empty-state title="No indicators match this scope" description="Calculate indicators for this period and geography before including them in a package." icon="indicators" />
                            @else
                                @foreach ($this->indicators as $indicator)
                                    <div class="flex items-start gap-3 rounded-md border border-border bg-surface-muted p-3 text-sm"><x-ui.checkbox wire:model="selectedIndicators" value="{{ $indicator->id }}" /><span><span class="block font-medium text-foreground">{{ $indicator->contract?->title ?? 'Indicator title not recorded' }}</span><span class="block text-xs font-semibold text-primary">{{ $indicator->code }}</span><span class="block text-xs text-muted">{{ $indicator->result_version }} / {{ $indicator->quality_status->value }} / {{ $indicator->data_type }}</span></span></div>
                                @endforeach
                            @endif
                        </div>
                    </x-ui.panel>
                </div>
                <label class="flex items-center gap-3 text-sm font-medium text-foreground"><input type="checkbox" wire:model="isPartial" class="rounded border-border text-primary focus:ring-primary">This is an explicitly scoped partial package</label>
                <div class="grid gap-4 md:grid-cols-3"><x-ui.textarea wire:model="excludedOutputs" label="Excluded outputs" hint="One output per line" /><x-ui.textarea wire:model="domainGaps" label="Domain gaps" hint="One gap per line" /><x-ui.textarea wire:model="limitations" label="Accepted limitations" hint="One limitation per line" /></div>
                <div class="flex justify-end gap-2"><x-ui.button type="button" wire:click="index" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit" wire:loading.attr="disabled" variant="primary" :disabled="$referencePeriod === '' || $geography === ''">Assemble draft</x-ui.button></div>
            </form>
        </x-ui.panel>
    @else
        @if ($rejectionPackageId)
            <x-ui.modal id="reject-release-package" title="Reject release package" description="The rejection reason will be retained in the package audit record.">
                <x-ui.textarea wire:model="rejectionReason" label="Reason for rejection" required />
                <div class="mt-4 flex justify-end gap-2"><x-ui.button type="button" variant="secondary" wire:click="$set('rejectionPackageId', null)">Cancel</x-ui.button><x-ui.button type="button" variant="danger" wire:click="reject({{ $rejectionPackageId }})" wire:loading.attr="disabled" wire:target="reject({{ $rejectionPackageId }})"><span wire:loading.remove wire:target="reject({{ $rejectionPackageId }})">Confirm rejection</span><span wire:loading wire:target="reject({{ $rejectionPackageId }})">Rejecting...</span></x-ui.button></div>
            </x-ui.modal>
        @endif
        @if ($governanceAction === 'withdraw')
            <x-ui.modal id="withdraw-release-package" title="Withdraw release package" description="This removes the approved package from current eligibility and records an immutable governance event.">
                <x-ui.textarea wire:model="governanceReason" label="Reason for withdrawal" required />
                <div class="mt-4 flex justify-end gap-2"><x-ui.button type="button" variant="secondary" wire:click="closeGovernanceModal">Cancel</x-ui.button><x-ui.button type="button" variant="danger" wire:click="withdraw({{ $governancePackageId }})" wire:loading.attr="disabled" wire:target="withdraw({{ $governancePackageId }})"><span wire:loading.remove wire:target="withdraw({{ $governancePackageId }})">Confirm withdrawal</span><span wire:loading wire:target="withdraw({{ $governancePackageId }})">Withdrawing...</span></x-ui.button></div>
            </x-ui.modal>
        @elseif ($governanceAction === 'supersede')
            <x-ui.modal id="supersede-release-package" title="Supersede release package" description="The selected approved replacement becomes current and the existing package remains in the audit history.">
                <div class="space-y-4"><x-ui.select wire:model="replacementPackageId" label="Replacement package" required><option value="">Select approved replacement</option>@foreach ($this->replacementPackages as $candidate)<option value="{{ $candidate->id }}">{{ $candidate->version }} / {{ $candidate->reference_period }} / {{ $candidate->status->value }}</option>@endforeach</x-ui.select><x-ui.textarea wire:model="governanceReason" label="Reason for supersession" required /></div>
                <div class="mt-4 flex justify-end gap-2"><x-ui.button type="button" variant="secondary" wire:click="closeGovernanceModal">Cancel</x-ui.button><x-ui.button type="button" wire:click="supersede({{ $governancePackageId }})" wire:loading.attr="disabled" wire:target="supersede({{ $governancePackageId }})"><span wire:loading.remove wire:target="supersede({{ $governancePackageId }})">Confirm supersession</span><span wire:loading wire:target="supersede({{ $governancePackageId }})">Superseding...</span></x-ui.button></div>
            </x-ui.modal>
        @endif
        <div class="max-w-md"><x-data.search-input id="release-search" wire:model.live.debounce.300ms="search" placeholder="Version, package ID, or period" /></div>
        <x-ui.panel title="Package register" description="Current status is explicit; the catalogue never resolves a mutable latest package.">
            <div class="-mx-5 mb-5 border-b border-border px-5 sm:-mx-6 sm:px-6"><x-ui.tabs aria-label="Statistical release package status tabs"><x-ui.tab :href="route('workspace.releases.index', ['status' => 'all'])" wire:navigate :active="$this->statusFilter === 'all'">All <span class="text-xs font-normal text-muted">({{ $this->statusCounts['all'] }})</span></x-ui.tab><x-ui.tab :href="route('workspace.releases.index', ['status' => 'CURRENT'])" wire:navigate :active="$this->statusFilter === 'CURRENT'">Current <span class="text-xs font-normal text-muted">({{ $this->statusCounts['CURRENT'] }})</span></x-ui.tab>@foreach (\App\Enums\StatisticalReleasePackageStatus::cases() as $status)<x-ui.tab :href="route('workspace.releases.index', ['status' => $status->value])" wire:navigate :active="$this->statusFilter === $status->value">{{ str($status->value)->lower()->headline() }} <span class="text-xs font-normal text-muted">({{ $this->statusCounts[$status->value] }})</span></x-ui.tab>@endforeach</x-ui.tabs></div>
            @if ($this->packages->isEmpty())
                <x-ui.empty-state title="No release packages match these filters" description="Broaden the search or status filter to see other statistical release packages." icon="releases" />
            @else
            <x-data.table class="hidden md:block">
                <table class="min-w-full text-left text-sm">
                    <thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Package</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Scope</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Outputs</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Action</th></tr></thead>
                    <tbody class="divide-y divide-border">
                        @foreach ($this->packages as $package)
                                <tr>
                                    <td class="px-5 py-4"><a href="{{ route('workspace.release-outputs.package', ['package' => $package->id]) }}" wire:navigate class="font-medium text-foreground underline-offset-4 hover:text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">{{ $package->version }}</a><p class="text-xs text-muted">{{ $package->reference_period }} / {{ $package->package_id }}</p></td>
                                    <td class="px-5 py-4 text-muted">{{ $package->scope['geography'] ?? '—' }} @if ($package->is_partial)<span class="text-warning">/ partial</span>@endif</td>
                                    <td class="px-5 py-4 text-muted"><p>{{ $package->items->count() }} included</p>@if ($package->dependency_manifest)<details class="mt-2"><summary class="cursor-pointer text-xs font-semibold text-primary">View manifest</summary><ul class="mt-2 space-y-1 text-xs">@foreach ($package->dependency_manifest as $manifest)<li>{{ str($manifest['type'] ?? 'output')->replace('_', ' ')->headline() }} · {{ $manifest['version'] ?? '—' }} · {{ $manifest['period'] ?? '—' }} / {{ $manifest['geography'] ?? '—' }}</li>@endforeach</ul></details>@endif</td>
                                    <td class="px-5 py-4"><x-ui.badge :variant="$package->status->value === 'APPROVED' ? 'success' : ($package->status->value === 'REVIEW' ? 'warning' : 'neutral')">{{ $package->status->value }}{{ $package->is_current ? ' / current' : '' }}</x-ui.badge></td>
                                    <td class="whitespace-nowrap px-5 py-4 text-right"><div class="inline-flex items-center gap-2"><x-ui.button :href="route('workspace.release-outputs.package', ['package' => $package->id])" wire:navigate variant="secondary" size="compact">View outputs</x-ui.button>@if ($package->status->value === 'DRAFT')<x-ui.button wire:click="submit({{ $package->id }})" wire:loading.attr="disabled" variant="secondary" size="compact">Submit</x-ui.button>@elseif ($package->status->value === 'REVIEW')<x-ui.button wire:click="approve({{ $package->id }})" wire:loading.attr="disabled" variant="primary" size="compact">Approve</x-ui.button><x-ui.action-menu label="More actions for {{ $package->version }}"><button type="button" role="menuitem" wire:click="$set('rejectionPackageId', {{ $package->id }})" class="block w-full rounded px-3 py-2 text-left text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Reject</button></x-ui.action-menu>@elseif ($package->status->value === 'APPROVED')<x-ui.button wire:click="openWithdrawModal({{ $package->id }})" variant="danger" size="compact">Withdraw</x-ui.button><x-ui.action-menu label="More actions for {{ $package->version }}"><button type="button" role="menuitem" wire:click="openSupersedeModal({{ $package->id }})" class="block w-full rounded px-3 py-2 text-left text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Supersede</button></x-ui.action-menu>@endif</div></td>
                                </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-data.table>
             <div class="divide-y divide-border md:hidden">@foreach ($this->packages as $package)<article wire:key="mobile-release-package-{{ $package->id }}" class="space-y-3 p-4"><div class="flex items-start justify-between gap-3"><div><a href="{{ route('workspace.release-outputs.package', ['package' => $package->id]) }}" wire:navigate class="font-medium text-foreground underline-offset-4 hover:text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">{{ $package->version }}</a><p class="mt-1 text-xs text-muted">{{ $package->reference_period }} / {{ $package->package_id }}</p></div><x-ui.badge :variant="$package->status->value === 'APPROVED' ? 'success' : ($package->status->value === 'REVIEW' ? 'warning' : 'neutral')">{{ $package->status->value }}{{ $package->is_current ? ' / current' : '' }}</x-ui.badge></div><dl class="grid grid-cols-2 gap-3 text-xs"><div><dt class="text-muted">Scope</dt><dd class="mt-1 font-medium text-foreground">{{ $package->scope['geography'] ?? '—' }}</dd></div><div><dt class="text-muted">Outputs</dt><dd class="mt-1 font-medium text-foreground">{{ $package->items->count() }} included</dd></div></dl>@if ($package->dependency_manifest)<details><summary class="cursor-pointer text-xs font-semibold text-primary">View manifest</summary><ul class="mt-2 space-y-1 text-xs">@foreach ($package->dependency_manifest as $manifest)<li>{{ str($manifest['type'] ?? 'output')->replace('_', ' ')->headline() }} · {{ $manifest['version'] ?? '—' }} · {{ $manifest['period'] ?? '—' }} / {{ $manifest['geography'] ?? '—' }}</li>@endforeach</ul></details>@endif<div class="flex flex-wrap gap-2"><x-ui.button :href="route('workspace.release-outputs.package', ['package' => $package->id])" wire:navigate size="sm" variant="secondary">View outputs</x-ui.button>@if ($package->status->value === 'DRAFT')<x-ui.button size="sm" variant="secondary" wire:click="submit({{ $package->id }})" wire:loading.attr="disabled" wire:target="submit({{ $package->id }})">Submit</x-ui.button>@elseif ($package->status->value === 'REVIEW')<x-ui.button size="sm" variant="primary" wire:click="approve({{ $package->id }})" wire:loading.attr="disabled" wire:target="approve({{ $package->id }})">Approve</x-ui.button><x-ui.button size="sm" variant="secondary" wire:click="$set('rejectionPackageId', {{ $package->id }})">Reject</x-ui.button>@elseif ($package->status->value === 'APPROVED')<x-ui.button size="sm" variant="danger" wire:click="openWithdrawModal({{ $package->id }})">Withdraw</x-ui.button><x-ui.button size="sm" variant="secondary" wire:click="openSupersedeModal({{ $package->id }})">Supersede</x-ui.button>@endif</div></article>@endforeach</div>
            @endif
            @if ($this->packages->hasPages())<nav aria-label="Release package pagination" class="flex items-center justify-between gap-4 border-t border-border px-3 py-4 text-sm"><p class="text-muted">Showing {{ $this->packages->firstItem() }}–{{ $this->packages->lastItem() }} of {{ $this->packages->total() }} packages</p><div class="flex items-center gap-2"><x-ui.button type="button" size="sm" variant="secondary" wire:click="previousPage" wire:loading.attr="disabled" :disabled="$this->packages->onFirstPage()">Previous</x-ui.button><span class="text-xs text-muted" aria-current="page">Page {{ $this->packages->currentPage() }} of {{ $this->packages->lastPage() }}</span><x-ui.button type="button" size="sm" variant="secondary" wire:click="nextPage" wire:loading.attr="disabled" :disabled="! $this->packages->hasMorePages()">Next</x-ui.button></div></nav>@endif
        </x-ui.panel>
    @endif
</div>
