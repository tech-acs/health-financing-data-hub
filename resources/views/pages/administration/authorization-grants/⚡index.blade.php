<?php

use App\Models\SourceAuthorizationGrant;
use App\Models\SourceAuthorizationWithdrawal;
use App\Models\DataSource;
use App\Models\User;
use App\Models\DomainConcept;
use App\Models\ReportingPeriod;
use App\Models\Geography;
use App\Models\ShaAccount;
use App\Enums\SourceAuthorizationOperation;
use App\Enums\SourceAuthorizationGrantStatus;
use App\Services\SourceAuthorizationGrantService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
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

    #[Url(as: 'status', except: 'all')]
    public string $statusFilter = 'all';

    public ?int $dataSourceId = null;

    public string $grantName = '';

    /** @var array<int, string> */
    public array $retentionNotes = [];

    /** @deprecated Kept for existing Livewire callers while the UI uses grantName. */
    public string $sourceName = '';

    public array $concepts = [];

    public array $periods = [];

    public array $geographies = [];


    public array $operations = [];

    public array $authorizedUserIds = [];

    public string $dataUsageTerms = '';

    public string $evidenceReference = '';

    public string $effectiveFrom = '';

    public ?string $effectiveUntil = null;

    public array $supersedeReplacementIds = [];

    public array $supersedeReasons = [];

    public array $revocationReasons = [];

    public ?string $message = null;

    public string $view = 'index';

    public ?string $action = null;

    public ?int $actionGrantId = null;

    public string $actionReason = '';

    public ?int $replacementId = null;

    public string $withdrawConcept = '';

    public string $withdrawPeriod = '';

    public string $withdrawGeography = '';

    public array $withdrawOperations = [];

    public function boot(SourceAuthorizationGrantService $grantService): void
    {
        $this->grantService = $grantService;
    }

    public function mount(): void
    {
        $this->effectiveFrom = now()->toDateString();
        $this->operations = ['access', 'staging'];
        $this->view = request()->routeIs('administration.authorization-grants.create') ? 'create' : 'index';
        $this->action = request()->query('action');
        $this->actionGrantId = request()->integer('grant') ?: null;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function createGrant(): void
    {
        $this->authorize('create', SourceAuthorizationGrant::class);

        $validated = Validator::make([
            'dataSourceId' => $this->dataSourceId,
            'name' => $this->grantName ?: $this->sourceName,
            'concepts' => $this->concepts,
            'periods' => $this->periods,
            'geographies' => $this->geographies,
            'operations' => $this->operations,
            'authorizedUserIds' => $this->authorizedUserIds,
            'dataUsageTerms' => $this->dataUsageTerms,
            'evidenceReference' => $this->evidenceReference,
            'effectiveFrom' => $this->effectiveFrom,
            'effectiveUntil' => $this->effectiveUntil,
        ], [
            'dataSourceId' => [
                'required',
                Rule::exists('data_sources', 'id')->where('country_code', config('health_financing.instance.country_code'))->where('status', 'ACTIVE'),
            ],
            'name' => ['required', 'string', 'max:255'],
            'concepts' => ['required', 'array', 'min:1'],
            'concepts.*' => [Rule::exists('domain_concepts', 'code')->where('country_code', config('health_financing.instance.country_code'))->where('is_active', true)],
            'periods' => ['required', 'array', 'min:1'],
            'periods.*' => [Rule::exists('reporting_periods', 'label')->where('country_code', config('health_financing.instance.country_code'))],
            'geographies' => ['required', 'array', 'min:1'],
            'geographies.*' => ['string', 'max:100'],
            'operations' => ['required', 'array', 'min:1'],
            'operations.*' => ['string', Rule::in(config('health_financing.source_authorization.operations'))],
            'authorizedUserIds' => ['required', 'array', 'min:1'],
            'authorizedUserIds.*' => [Rule::exists('users', 'id')->where('country_code', config('health_financing.instance.country_code'))],
            'dataUsageTerms' => ['required', 'string', 'max:6000'],
            'evidenceReference' => ['required', 'string', 'max:2048'],
            'effectiveFrom' => ['required', 'date'],
            'effectiveUntil' => ['nullable', 'date', 'after:effectiveFrom'],
        ])->validate();

        $dataSource = DataSource::query()->whereKey($validated['dataSourceId'])->firstOrFail();

        $this->grantService->create(auth()->user(), [
            'source_owner_id' => $dataSource->source_owner_id,
            'data_source_id' => $validated['dataSourceId'],
            'name' => $validated['name'],
            'concepts' => $validated['concepts'],
            'periods' => $validated['periods'],
            'geographies' => $validated['geographies'],
            'operations' => $validated['operations'],
            'authorized_user_ids' => $validated['authorizedUserIds'],
            'data_usage_terms' => $validated['dataUsageTerms'],
            'evidence_reference' => $validated['evidenceReference'],
            'effective_from' => $validated['effectiveFrom'],
            'effective_until' => $validated['effectiveUntil'],
        ]);

        $this->reset('dataSourceId', 'grantName', 'sourceName', 'concepts', 'periods', 'geographies', 'authorizedUserIds', 'dataUsageTerms', 'evidenceReference', 'effectiveUntil');
        $this->message = 'Source-data authorization grant draft created.';
        $this->dispatch('grant-created');
    }

    public function submitGrantForm(): void
    {
        $this->createGrant();

        $this->redirectRoute('administration.authorization-grants');
    }

    public function closeAction(): void
    {
        $this->redirectRoute('administration.authorization-grants');
    }

    public function executeAction(): void
    {
        $grant = $this->grant($this->actionGrantId ?? 0);
        $this->authorize('update', $grant);

        if ($this->action === 'revoke') {
            $validated = Validator::make(['reason' => $this->actionReason], ['reason' => ['required', 'string', 'max:2000']])->validate();
            $this->grantService->revoke($grant, auth()->user(), $validated['reason']);
        } elseif ($this->action === 'withdraw') {
            $this->grantService->withdraw(auth()->user(), $grant, [
                'concept' => $this->withdrawConcept, 'period' => $this->withdrawPeriod,
                'geography' => $this->withdrawGeography, 'operations' => $this->withdrawOperations,
            ], $this->actionReason);
        } elseif ($this->action === 'supersede') {
            $validated = Validator::make(['replacement' => $this->replacementId, 'reason' => $this->actionReason], [
                'replacement' => ['required', 'integer', Rule::exists('source_authorization_grants', 'id')->where('country_code', config('health_financing.instance.country_code'))],
                'reason' => ['required', 'string', 'max:2000'],
            ])->validate();
            $replacement = $this->grant((int) $validated['replacement']);
            $this->grantService->supersede($grant, $replacement, auth()->user(), $validated['reason']);
        } else {
            throw ValidationException::withMessages(['action' => 'The requested grant action is invalid.']);
        }

        $this->redirectRoute('administration.authorization-grants');
    }

    public function submitForReview(int $grantId): void
    {
        $grant = $this->grant($grantId);
        $this->authorize('update', $grant);
        $this->grantService->submitForReview($grant, auth()->user());
        $this->message = 'Grant submitted for review.';
    }

    public function activateGrant(int $grantId): void
    {
        $grant = $this->grant($grantId);
        $this->authorize('update', $grant);
        $this->grantService->activate($grant, auth()->user());
        $this->message = 'Grant activated and available for authorized use.';
    }

    public function expireGrant(int $grantId): void
    {
        $grant = $this->grant($grantId);
        $this->authorize('update', $grant);
        $this->grantService->expire($grant, auth()->user());
        $this->message = 'Grant expired.';
    }

    public function reviewRetention(int $withdrawalId, string $decision): void
    {
        $withdrawal = SourceAuthorizationWithdrawal::query()->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($withdrawalId);
        $this->grantService->reviewRetention(auth()->user(), $withdrawal, $decision, $this->retentionNotes[$withdrawalId] ?? '');
        $this->message = $decision === 'purge' ? 'Isolated material purged; audit metadata retained.' : 'Material remains quarantined pending isolation and disposal.';
        unset($this->retentionNotes[$withdrawalId]);
    }

    public function revokeGrant(int $grantId, ?string $reason = null): void
    {
        $grant = $this->grant($grantId);
        $this->authorize('update', $grant);
        $reason ??= $this->revocationReasons[$grantId] ?? null;
        $reason = Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:2000']])->validate()['reason'];
        $this->grantService->revoke($grant, auth()->user(), $reason);
        $this->message = 'Grant revoked and preserved in the audit history.';
    }

    public function supersedeGrant(int $grantId, ?int $replacementId = null, ?string $reason = null): void
    {
        $grant = $this->grant($grantId);
        $this->authorize('update', $grant);
        $replacementId ??= $this->supersedeReplacementIds[$grantId] ?? null;
        $reason ??= $this->supersedeReasons[$grantId] ?? null;
        $validated = Validator::make([
            'grantId' => $grantId,
            'replacementId' => $replacementId,
            'reason' => $reason,
        ], [
            'grantId' => ['required', 'integer'],
            'replacementId' => ['required', 'integer', Rule::exists('source_authorization_grants', 'id')->where('country_code', config('health_financing.instance.country_code'))],
            'reason' => ['required', 'string', 'max:2000'],
        ])->validate();

        $replacement = $this->grant($validated['replacementId']);
        $this->authorize('update', $replacement);
        $this->grantService->supersede($grant, $replacement, auth()->user(), $validated['reason']);
        $this->message = 'Grant superseded by the selected replacement.';
    }


    #[Computed]
    public function dependencyImpact(): array
    {
        $scope = $this->action === 'withdraw' && filled($this->withdrawConcept) && filled($this->withdrawPeriod) && filled($this->withdrawGeography)
            ? ['concept' => $this->withdrawConcept, 'period' => $this->withdrawPeriod, 'geography' => $this->withdrawGeography] : [];

        return $this->grantService->impact(auth()->user(), $this->grant($this->actionGrantId ?? 0), $scope);
    }

    #[Computed]
    public function impactedAccounts()
    {
        return ShaAccount::query()->where('country_code', config('health_financing.instance.country_code'))
            ->whereIn('id', $this->dependencyImpact['sha_account'])->get()->keyBy('id');
    }

    #[Computed]
    public function grants()
    {
        return SourceAuthorizationGrant::query()
            ->with(['dataSource.provider.type', 'sourceOwner.type'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'like', $search)
                        ->orWhereHas('dataSource', fn ($query) => $query->where('name', 'like', $search)->orWhere('code', 'like', $search))
                        ->orWhereHas('sourceOwner', fn ($query) => $query->where('name', 'like', $search));
                });
            })
            ->when($this->statusFilter !== 'all', fn ($query) => $query->where('status', $this->statusFilter))
            ->latest()
            ->paginate(15);
    }

    #[Computed]
    public function statusCounts(): array
    {
        $query = SourceAuthorizationGrant::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'like', $search)
                        ->orWhereHas('dataSource', fn ($query) => $query->where('name', 'like', $search)->orWhere('code', 'like', $search))
                        ->orWhereHas('sourceOwner', fn ($query) => $query->where('name', 'like', $search));
                });
            });

        return ['all' => (clone $query)->count(), ...collect(\App\Enums\SourceAuthorizationGrantStatus::cases())->mapWithKeys(fn ($status): array => [$status->value => (clone $query)->where('status', $status)->count()])->all()];
    }

    #[Computed]
    public function users()
    {
        return User::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function dataSources()
    {
        return DataSource::query()
            ->with('provider')
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'ACTIVE')
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function domainConcepts()
    {
        return DomainConcept::query()->where('is_active', true)->orderBy('domain')->orderBy('name')->get()->groupBy('domain');
    }

    #[Computed]
    public function domainConceptOptions(): array
    {
        return $this->domainConcepts->mapWithKeys(fn ($concepts, $domain): array => [
            str($domain)->replace('_', ' ')->headline()->toString() => $concepts->map(fn (DomainConcept $concept): array => ['value' => $concept->code, 'label' => $concept->name])->all(),
        ])->all();
    }

    #[Computed]
    public function reportingPeriods()
    {
        return ReportingPeriod::query()->where('is_active', true)->orderByDesc('starts_on')->get();
    }

    #[Computed]
    public function geographyOptions(): array
    {
        return Geography::query()->where('is_active', true)->orderBy('level')->orderBy('name')->get()->groupBy(fn (Geography $geography): string => str($geography->level->value)->lower()->headline()->toString())->map(fn ($geographies): array => $geographies->map(fn (Geography $geography): array => ['value' => $geography->code, 'label' => $geography->name])->all())->all();
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', SourceAuthorizationGrant::class);

        return $this->view();
    }

    private SourceAuthorizationGrantService $grantService;

    private function grant(int $grantId): SourceAuthorizationGrant
    {
        return SourceAuthorizationGrant::query()->with('withdrawals')->where('country_code', config('health_financing.instance.country_code'))->findOrFail($grantId);
    }
}

?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Sources & ingestion'], ['label' => 'Source authorization grants', 'url' => route('administration.authorization-grants')], ...($view === 'create' ? [['label' => 'Create grant']] : [])]" />
    @if ($view === 'create')
        <x-layout.page-header eyebrow="System" title="Create source authorization grant" description="Record provider terms and permitted data use before review and activation.">
            <x-slot name="actions"><x-ui.button :href="route('administration.authorization-grants')" variant="secondary"><x-ui.icon name="arrow-left" size="4" /> Back to grants</x-ui.button></x-slot>
        </x-layout.page-header>
    @else
        <x-layout.page-header eyebrow="System" title="Source authorization grants" description="Define which source datasets may be accessed, staged, reviewed, transformed, retained, reused, or published.">
            <x-slot name="actions"><x-ui.button :href="route('administration.authorization-grants.create')"><x-ui.icon name="plus" size="4" /> Add grant</x-ui.button></x-slot>
        </x-layout.page-header>
    @endif

    @if ($message)<x-ui.alert variant="success" title="Authorization updated">{{ $message }}</x-ui.alert>@endif
    <x-ui.validation-summary title="Grant requires attention" />

    @if ($view === 'create')
        <x-ui.panel title="Grant terms" description="Select the source system, scope, authorized users, permitted operations, usage terms, and supporting evidence.">
        <form wire:submit="submitGrantForm" class="grid gap-4 md:grid-cols-2">
                <x-ui.select id="data-source" label="Source system" wire:model.live="dataSourceId" required>
                    <option value="">Select a source system</option>
                @foreach ($this->dataSources as $dataSource)
                    <option value="{{ $dataSource->id }}">{{ $dataSource->name }} ({{ $dataSource->code }})</option>
                @endforeach
            </x-ui.select>
            <x-ui.input id="grant-provider" label="Provider" :value="$this->dataSources->firstWhere('id', $dataSourceId)?->provider?->name ?? ''" placeholder="Select a source system first" readonly />
            <x-ui.input id="grant-name" label="Authorization grant name" hint="Use a human-readable title for selecting this authorization later." wire:model="grantName" required />
            <x-ui.tag-select id="grant-periods" label="Reporting periods" property="periods" :groups="['' => $this->reportingPeriods->map(fn ($period): array => ['value' => $period->label, 'label' => $period->label])->all()]" hint="Select canonical reporting periods covered by this grant." required />
            <x-ui.tag-select id="grant-concepts" label="Authorized domain concepts" property="concepts" :groups="$this->domainConceptOptions" hint="Select the health-financing concepts covered by this grant." required />
            <x-ui.tag-select id="grant-geographies" label="Geographies" property="geographies" :groups="$this->geographyOptions" hint="Select active places from the geography catalogue." required />
            <fieldset class="grid gap-3 rounded-lg border border-border p-4 md:col-span-2" @error('authorizedUserIds') aria-describedby="authorized-users-error" @enderror>
                <legend class="px-1 text-sm font-medium text-foreground">Authorized users <span aria-hidden="true" class="text-danger">*</span><span class="sr-only">(required)</span></legend>
                <div class="flex flex-wrap gap-x-4 gap-y-2">
                    @forelse ($this->users as $user)
                        <x-ui.checkbox wire:model="authorizedUserIds" value="{{ $user->id }}" :label="$user->name" />
                    @empty
                        <p class="text-sm text-muted">No users are available in this country scope.</p>
                    @endforelse
                </div>
                @error('authorizedUserIds')
                    <p id="authorized-users-error" class="text-xs leading-5 text-danger" role="alert">{{ $message }}</p>
                @enderror
            </fieldset>
            <div class="md:col-span-2">
            <fieldset class="grid gap-3 rounded-lg border border-border p-4" @error('operations') aria-describedby="permitted-operations-error" @else aria-describedby="permitted-operations-hint" @enderror>
                <legend class="px-1 text-sm font-medium text-foreground">Permitted operations <span aria-hidden="true" class="text-danger">*</span><span class="sr-only">(required)</span></legend>
                <div class="flex flex-wrap gap-x-4 gap-y-2">
                    @foreach (SourceAuthorizationOperation::cases() as $operation)
                        <x-ui.checkbox wire:model="operations" value="{{ $operation->value }}" :label="str($operation->value)->title()" />
                    @endforeach
                </div>
            </fieldset>
            @error('operations')
                <p id="permitted-operations-error" class="mt-1 text-xs leading-5 text-danger" role="alert">{{ $message }}</p>
            @else
                <p id="permitted-operations-hint" class="mt-1 text-xs leading-5 text-muted">Choose the actions this grant allows. At least one operation is required.</p>
            @enderror
            </div>
            <x-ui.textarea id="data-usage-terms" label="Data usage terms" hint="Describe retention requirements, permitted reuse, and conditions for publishing or sharing the data or derived outputs." wire:model="dataUsageTerms" class="md:col-span-2" required />
            <x-ui.input id="evidence-reference" label="Supporting evidence reference" hint="Identify the agreement, authorization record, or other evidence supporting this grant. Required before review." wire:model="evidenceReference" class="md:col-span-2" />
            <x-ui.input id="grant-effective-from" label="Effective from" hint="The date this grant becomes valid." type="date" wire:model="effectiveFrom" required />
            <x-ui.input id="grant-effective-until" label="Effective until" hint="Leave empty for an open-ended grant with no expiry date." type="date" wire:model="effectiveUntil" />
            <div class="flex items-end justify-end md:col-span-2"><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="submitGrantForm"><span wire:loading.remove wire:target="submitGrantForm">Create draft grant</span><span wire:loading wire:target="submitGrantForm">Creating grant...</span></x-ui.button></div>
        </form>
    </x-ui.panel>
    @else

    <div class="max-w-md"><x-data.search-input id="grant-search" wire:model.live.debounce.300ms="search" placeholder="Source system, dataset, or provider" /></div>

    <x-ui.panel title="Grant register" description="Every grant version, its scope, and its review state.">
        <div class="px-5 pt-5 sm:px-6"><x-ui.tabs aria-label="Authorization grant status tabs">
            <x-ui.tab :href="route('administration.authorization-grants', ['status' => 'all'])" wire:navigate :active="$this->statusFilter === 'all'">All <span class="text-xs font-normal text-muted">({{ $this->statusCounts['all'] }})</span></x-ui.tab>
            @foreach (\App\Enums\SourceAuthorizationGrantStatus::cases() as $status)
                <x-ui.tab :href="route('administration.authorization-grants', ['status' => $status->value])" wire:navigate :active="$this->statusFilter === $status->value">{{ str($status->value)->lower()->headline() }} <span class="text-xs font-normal text-muted">({{ $this->statusCounts[$status->value] }})</span></x-ui.tab>
            @endforeach
        </x-ui.tabs></div>
        @if ($this->grants->isEmpty())
            <x-ui.empty-state title="No source authorization grants match these filters" description="Broaden the search or status filter to see other grant versions." icon="governance" />
        @else
        <x-data.table class="hidden md:block">
            <table class="min-w-full divide-y divide-border text-left">
                <thead class="bg-surface-muted"><tr><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Source system</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Dataset scope</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Validity</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Actions</th></tr></thead>
                <tbody class="divide-y divide-border">
                    @foreach ($this->grants as $grant)
                        <tr wire:key="source-grant-{{ $grant->id }}">
                            <td class="px-5 py-4"><p class="text-sm font-semibold text-foreground">{{ $grant->dataSource?->name ?? 'Unlinked source system' }}</p><p class="mt-1 text-xs text-muted">{{ $grant->dataSource?->code ?? 'Requires reassignment' }} · {{ $grant->dataSource?->provider?->name ?? $grant->sourceOwner?->name }}</p></td>
                            <td class="px-5 py-4 text-sm text-muted">{{ $grant->name }}</td>
                            <td class="px-5 py-4 text-sm text-muted">{{ $grant->effective_from?->toDateString() }}{{ $grant->effective_until ? ' - '.$grant->effective_until->toDateString() : '' }}</td>
                            <td class="px-5 py-4 text-sm text-muted">{{ $grant->status->value }}</td>
                            <td class="whitespace-nowrap px-5 py-4 text-right text-sm">
                                <div class="inline-flex items-center justify-end gap-2">
                                    @if ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Draft)
                                        <x-ui.button type="button" size="compact" variant="secondary" wire:click="submitForReview({{ $grant->id }})" wire:loading.attr="disabled" wire:target="submitForReview({{ $grant->id }})"><span wire:loading.remove wire:target="submitForReview({{ $grant->id }})">Submit for review</span><span wire:loading wire:target="submitForReview({{ $grant->id }})">Submitting...</span></x-ui.button>
                                    @elseif ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Review)
                                        <x-ui.button type="button" size="compact" variant="primary" wire:click="activateGrant({{ $grant->id }})" wire:loading.attr="disabled" wire:target="activateGrant({{ $grant->id }})"><span wire:loading.remove wire:target="activateGrant({{ $grant->id }})">Activate</span><span wire:loading wire:target="activateGrant({{ $grant->id }})">Activating...</span></x-ui.button>
                                        <x-ui.action-menu label="More actions for {{ $grant->source_name }}"><a role="menuitem" href="{{ route('administration.authorization-grants', ['action' => 'revoke', 'grant' => $grant->id]) }}" wire:navigate class="block rounded px-3 py-2 text-left text-sm text-danger hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Revoke</a>@if (in_array($grant->status, [\App\Enums\SourceAuthorizationGrantStatus::Active, \App\Enums\SourceAuthorizationGrantStatus::Expired], true))<a role="menuitem" href="{{ route('administration.authorization-grants', ['action' => 'supersede', 'grant' => $grant->id]) }}" wire:navigate class="block rounded px-3 py-2 text-left text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Supersede</a>@endif</x-ui.action-menu>
                                    @elseif ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Active)
                                        <x-ui.button type="button" size="compact" variant="secondary" wire:click="expireGrant({{ $grant->id }})" wire:loading.attr="disabled" wire:target="expireGrant({{ $grant->id }})"><span wire:loading.remove wire:target="expireGrant({{ $grant->id }})">Expire</span><span wire:loading wire:target="expireGrant({{ $grant->id }})">Expiring...</span></x-ui.button>
                                        <x-ui.action-menu label="More actions for {{ $grant->source_name }}"><a role="menuitem" href="{{ route('administration.authorization-grants', ['action' => 'withdraw', 'grant' => $grant->id]) }}" wire:navigate class="block rounded px-3 py-2 text-left text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Withdraw use</a><a role="menuitem" href="{{ route('administration.authorization-grants', ['action' => 'revoke', 'grant' => $grant->id]) }}" wire:navigate class="block rounded px-3 py-2 text-left text-sm text-danger hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Revoke</a><a role="menuitem" href="{{ route('administration.authorization-grants', ['action' => 'supersede', 'grant' => $grant->id]) }}" wire:navigate class="block rounded px-3 py-2 text-left text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Supersede</a></x-ui.action-menu>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-data.table>
        <div class="divide-y divide-border md:hidden">
            @foreach ($this->grants as $grant)
                <article wire:key="mobile-source-grant-{{ $grant->id }}" class="space-y-3 p-5">
                    <div class="flex items-start justify-between gap-3">
                        <div><p class="text-sm font-semibold text-foreground">{{ $grant->dataSource?->name ?? 'Unlinked source system' }}</p><p class="mt-1 text-xs text-muted">{{ $grant->name }} · {{ $grant->dataSource?->provider?->name ?? $grant->sourceOwner?->name }}</p></div>
                        <x-ui.badge variant="info">{{ $grant->status->value }}</x-ui.badge>
                    </div>
                    <dl class="grid grid-cols-2 gap-3 text-xs"><div><dt class="text-muted">Effective from</dt><dd class="mt-1 font-medium text-foreground">{{ $grant->effective_from?->toDateString() }}</dd></div><div><dt class="text-muted">Effective until</dt><dd class="mt-1 font-medium text-foreground">{{ $grant->effective_until?->toDateString() ?? 'Open-ended' }}</dd></div></dl>
                    @if ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Draft)<x-ui.button type="button" size="sm" variant="secondary" wire:click="submitForReview({{ $grant->id }})" wire:loading.attr="disabled" wire:target="submitForReview({{ $grant->id }})">Submit for review</x-ui.button>@elseif ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Review)<div class="flex flex-wrap gap-2"><x-ui.button type="button" size="sm" variant="primary" wire:click="activateGrant({{ $grant->id }})">Activate</x-ui.button><x-ui.button type="button" size="sm" variant="danger" :href="route('administration.authorization-grants', ['action' => 'revoke', 'grant' => $grant->id])">Revoke</x-ui.button></div>@elseif ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Active)<div class="flex flex-wrap gap-2"><x-ui.button size="sm" variant="secondary" :href="route('administration.authorization-grants', ['action' => 'withdraw', 'grant' => $grant->id])">Withdraw use</x-ui.button><x-ui.button type="button" size="sm" variant="secondary" wire:click="expireGrant({{ $grant->id }})">Expire</x-ui.button><x-ui.button type="button" size="sm" variant="danger" :href="route('administration.authorization-grants', ['action' => 'revoke', 'grant' => $grant->id])">Revoke</x-ui.button><x-ui.button size="sm" variant="secondary" :href="route('administration.authorization-grants', ['action' => 'supersede', 'grant' => $grant->id])">Supersede</x-ui.button></div>@elseif ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Expired)<x-ui.button size="sm" variant="secondary" :href="route('administration.authorization-grants', ['action' => 'supersede', 'grant' => $grant->id])">Supersede</x-ui.button>@endif
                </article>
            @endforeach
        </div>
        @endif
        @if ($this->grants->hasPages())
            <nav aria-label="Grant register pagination" class="flex items-center justify-between gap-4 border-t border-border px-5 py-4 text-sm">
                <p class="text-muted">Showing {{ $this->grants->firstItem() }}–{{ $this->grants->lastItem() }} of {{ $this->grants->total() }} grants</p>
                <div class="flex items-center gap-2">
                    <x-ui.button type="button" size="sm" variant="secondary" wire:click="previousPage" wire:loading.attr="disabled" :disabled="$this->grants->onFirstPage()">Previous</x-ui.button>
                    <span class="text-xs text-muted" aria-current="page">Page {{ $this->grants->currentPage() }} of {{ $this->grants->lastPage() }}</span>
                    <x-ui.button type="button" size="sm" variant="secondary" wire:click="nextPage" wire:loading.attr="disabled" :disabled="! $this->grants->hasMorePages()">Next</x-ui.button>
                </div>
            </nav>
        @endif
    </x-ui.panel>
    @endif

    @if ($view === 'index' && in_array($action, ['revoke', 'supersede', 'withdraw'], true) && $actionGrantId)
        @php($selectedGrant = $this->grant($actionGrantId))
        <x-ui.modal :title="match ($action) {'revoke' => 'Revoke authorization grant', 'withdraw' => 'Withdraw a scoped use', default => 'Supersede authorization grant'}" :description="$selectedGrant->name" :close-url="route('administration.authorization-grants')">
            <form wire:submit="executeAction" class="space-y-4">
                @if ($action === 'withdraw' && $errors->any())
                    <x-ui.alert variant="danger" title="Review the withdrawal details">
                        <ul class="list-disc space-y-1 ps-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                    </x-ui.alert>
                @endif
                <section aria-labelledby="grant-impact-title" class="space-y-2 rounded-md border border-border bg-surface-muted p-4 text-sm">
                    <h3 id="grant-impact-title" class="font-semibold text-foreground">Dependency impact</h3>
                    <p class="text-muted">These outputs depend on source versions under this grant. Choose a concept, period, and geography to narrow the review; a withdrawn use blocks only that exact scope.</p>
                    @if (collect($this->dependencyImpact)->every(fn ($ids) => $ids === []))
                        <p class="text-muted">No recorded dependencies for this scope.</p>
                    @else
                        <ul class="space-y-1 text-muted">
                            @foreach (['warehouse' => 'Warehouse version', 'processing_run' => 'Processing run', 'exchange' => 'Exchange dataset', 'sha_account' => 'Health Accounts output', 'derived_indicator' => 'Derived indicator', 'release' => 'Release package', 'ghed_submission' => 'GHED submission', 'national_report' => 'National report', 'simulator_run' => 'Simulator run'] as $kind => $label)
                                @foreach ($this->dependencyImpact[$kind] as $id)
                                    <li>
                                        {{ $label }} #{{ $id }}
                                        @if ($kind === 'sha_account' && ($account = $this->impactedAccounts->get($id)))
                                            · {{ $account->version }}
                                            @if (data_get($account->source_lineage, '0.exchange_version_id'))
                                                · Exchange dataset #{{ data_get($account->source_lineage, '0.exchange_version_id') }}
                                            @endif
                                            · {{ data_get($account->source_lineage, '0.selection_reason') ?? (data_get($account->source_lineage, '0.source_decision_id') ? 'Source decision '.data_get($account->source_lineage, '0.source_decision_id') : 'Source input lineage recorded') }}
                                        @elseif (in_array($kind, ['ghed_submission', 'national_report', 'simulator_run'], true))
                                            · Depends on an affected release package
                                        @endif
                                    </li>
                                @endforeach
                            @endforeach
                        </ul>
                    @endif
                </section>
                @if ($selectedGrant->withdrawals->isNotEmpty())
                    <section aria-label="Previous scoped withdrawals" class="space-y-2 text-sm">
                        <h3 class="font-semibold text-foreground">Previous scoped withdrawals</h3>
                        <ul class="space-y-2 text-muted">
                            @foreach ($selectedGrant->withdrawals as $withdrawal)
                                <li>
                                    {{ $withdrawal->concept }} · {{ $withdrawal->period }} · {{ $withdrawal->geography }} · {{ implode(', ', $withdrawal->operations) }} — {{ $withdrawal->reason }}
                                    @if ($withdrawal->retention_status)
                                        <p class="mt-1 font-medium text-foreground">Retention: {{ str($withdrawal->retention_status)->lower()->headline() }}@if ($withdrawal->retention_review_note) · {{ $withdrawal->retention_review_note }}@endif</p>
                                        @if ($withdrawal->retention_status !== 'PURGED')
                                            <div class="mt-2 space-y-2">
                                                <x-ui.textarea :label="'Retention review note for withdrawal #'.$withdrawal->id" wire:model="retentionNotes.{{ $withdrawal->id }}" />
                                                <div class="flex flex-wrap gap-2">
                                                    <x-ui.button type="button" size="sm" variant="secondary" wire:click="reviewRetention({{ $withdrawal->id }}, 'isolation_required')" wire:loading.attr="disabled" wire:target="reviewRetention">Record isolation required</x-ui.button>
                                                    <x-ui.button type="button" size="sm" variant="danger" wire:click="reviewRetention({{ $withdrawal->id }}, 'purge')" wire:loading.attr="disabled" wire:target="reviewRetention">Purge isolated material</x-ui.button>
                                                </div>
                                            </div>
                                        @endif
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif
                @if ($action === 'withdraw')
                    <x-ui.select label="Concept" wire:model.live="withdrawConcept" required><option value="">Select concept</option>@foreach ($selectedGrant->concepts ?? [] as $concept)<option value="{{ $concept }}">{{ $concept }}</option>@endforeach</x-ui.select>
                    <x-ui.select label="Period" wire:model.live="withdrawPeriod" required><option value="">Select period</option>@foreach ($selectedGrant->periods ?? [] as $period)<option value="{{ $period }}">{{ $period }}</option>@endforeach</x-ui.select>
                    <x-ui.select label="Geography" wire:model.live="withdrawGeography" required><option value="">Select geography</option>@foreach ($selectedGrant->geographies ?? [] as $geography)<option value="{{ $geography }}">{{ $geography }}</option>@endforeach</x-ui.select>
                    <fieldset class="space-y-2 rounded-md border border-border p-3"><legend class="px-1 text-sm font-medium text-foreground">Uses to withdraw</legend><div class="flex flex-wrap gap-3">@foreach ($selectedGrant->operations ?? [] as $operation)<x-ui.checkbox wire:model="withdrawOperations" value="{{ $operation }}" :label="str($operation)->headline()" />@endforeach</div></fieldset>
                @endif
                @if ($action === 'supersede')
                    <x-ui.select label="Replacement grant" wire:model="replacementId" required>
                        <option value="">Select a replacement grant</option>
                        @foreach ($this->grants as $replacement)
                            @if ($replacement->id !== $selectedGrant->id && $replacement->data_source_id === $selectedGrant->data_source_id)
                                <option value="{{ $replacement->id }}">{{ $replacement->name }} ({{ $replacement->status->value }})</option>
                            @endif
                        @endforeach
                    </x-ui.select>
                @endif
                <x-ui.textarea label="Reason" wire:model="actionReason" required />
                <div class="flex justify-end gap-2"><x-ui.button :href="route('administration.authorization-grants')" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit" :variant="$action === 'supersede' ? 'primary' : 'danger'" wire:loading.attr="disabled" wire:target="executeAction">Confirm {{ match ($action) {'revoke' => 'revocation', 'withdraw' => 'withdrawal', default => 'supersession'} }}</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>
