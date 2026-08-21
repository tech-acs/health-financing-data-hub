<?php

use App\Models\SourceAuthorizationGrant;
use App\Models\DataSource;
use App\Models\User;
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

    public string $sourceName = '';

    public array $concepts = [];

    public array $periods = [];

    public array $geographies = [];

    public array $grains = [];

    public array $operations = [];

    public array $authorizedUserIds = [];

    public string $retentionTerms = '';

    public string $reuseTerms = '';

    public string $publicationTerms = '';

    public string $revocationContact = '';

    public string $effectiveFrom = '';

    public ?string $effectiveUntil = null;

    public ?string $evidenceUri = null;

    public ?string $evidenceReference = null;

    public string $reason = '';

    public array $supersedeReplacementIds = [];

    public array $supersedeReasons = [];

    public array $revocationReasons = [];

    public ?string $message = null;

    public string $view = 'index';

    public ?string $action = null;

    public ?int $actionGrantId = null;

    public string $actionReason = '';

    public ?int $replacementId = null;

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
            'sourceName' => $this->sourceName,
            'concepts' => $this->concepts,
            'periods' => $this->periods,
            'geographies' => $this->geographies,
            'grains' => $this->grains,
            'operations' => $this->operations,
            'authorizedUserIds' => $this->authorizedUserIds,
            'retentionTerms' => $this->retentionTerms,
            'reuseTerms' => $this->reuseTerms,
            'publicationTerms' => $this->publicationTerms,
            'revocationContact' => $this->revocationContact,
            'effectiveFrom' => $this->effectiveFrom,
            'effectiveUntil' => $this->effectiveUntil,
            'evidenceUri' => $this->evidenceUri,
            'evidenceReference' => $this->evidenceReference,
            'reason' => $this->reason,
        ], [
            'dataSourceId' => [
                'required',
                Rule::exists('data_sources', 'id')->where('country_code', config('health_financing.instance.country_code'))->where('status', 'ACTIVE'),
            ],
            'sourceName' => ['required', 'string', 'max:255'],
            'concepts' => ['required', 'array', 'min:1'],
            'concepts.*' => ['string', 'max:255'],
            'periods' => ['required', 'array', 'min:1'],
            'periods.*' => ['string', 'max:50'],
            'geographies' => ['required', 'array', 'min:1'],
            'geographies.*' => ['string', 'max:100'],
            'grains' => ['required', 'array', 'min:1'],
            'grains.*' => ['string', 'max:100'],
            'operations' => ['required', 'array', 'min:1'],
            'operations.*' => ['string', Rule::in(config('health_financing.source_authorization.operations'))],
            'authorizedUserIds' => ['required', 'array', 'min:1'],
            'authorizedUserIds.*' => [Rule::exists('users', 'id')->where('country_code', config('health_financing.instance.country_code'))],
            'retentionTerms' => ['required', 'string', 'max:2000'],
            'reuseTerms' => ['required', 'string', 'max:2000'],
            'publicationTerms' => ['required', 'string', 'max:2000'],
            'revocationContact' => ['required', 'string', 'max:255'],
            'effectiveFrom' => ['required', 'date'],
            'effectiveUntil' => ['nullable', 'date', 'after:effectiveFrom'],
            'evidenceUri' => ['nullable', 'url', 'max:2048'],
            'evidenceReference' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:2000'],
        ])->validate();

        $dataSource = DataSource::query()->whereKey($validated['dataSourceId'])->firstOrFail();

        $this->grantService->create(auth()->user(), [
            'source_owner_id' => $dataSource->source_owner_id,
            'data_source_id' => $validated['dataSourceId'],
            'source_name' => $validated['sourceName'],
            'concepts' => $validated['concepts'],
            'periods' => $validated['periods'],
            'geographies' => $validated['geographies'],
            'grains' => $validated['grains'],
            'operations' => $validated['operations'],
            'authorized_user_ids' => $validated['authorizedUserIds'],
            'retention_terms' => $validated['retentionTerms'],
            'reuse_terms' => $validated['reuseTerms'],
            'publication_terms' => $validated['publicationTerms'],
            'revocation_contact' => $validated['revocationContact'],
            'effective_from' => $validated['effectiveFrom'],
            'effective_until' => $validated['effectiveUntil'],
            'evidence_uri' => $validated['evidenceUri'],
            'evidence_reference' => $validated['evidenceReference'],
            'reason' => $validated['reason'],
        ]);

        $this->reset('dataSourceId', 'sourceName', 'concepts', 'periods', 'geographies', 'grains', 'authorizedUserIds', 'retentionTerms', 'reuseTerms', 'publicationTerms', 'revocationContact', 'effectiveUntil', 'evidenceUri', 'evidenceReference', 'reason');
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
    public function grants()
    {
        return SourceAuthorizationGrant::query()
            ->with(['dataSource.provider.type', 'sourceOwner.type'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('source_name', 'like', $search)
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
                    $query->where('source_name', 'like', $search)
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

    public function render(): mixed
    {
        $this->authorize('viewAny', SourceAuthorizationGrant::class);

        return $this->view();
    }

    private SourceAuthorizationGrantService $grantService;

    private function grant(int $grantId): SourceAuthorizationGrant
    {
        return SourceAuthorizationGrant::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($grantId);
    }
}

?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Source authorization grants', 'url' => route('administration.authorization-grants')], ...($view === 'create' ? [['label' => 'Create grant']] : [])]" />
    @if ($view === 'create')
        <x-layout.page-header eyebrow="System" title="Create source authorization grant" description="Record provider terms and permitted data use before review and activation.">
            <x-slot name="actions"><x-ui.button href="{{ route('administration.authorization-grants') }}" variant="secondary"><x-ui.icon name="arrow-left" size="4" /> Back to grants</x-ui.button></x-slot>
        </x-layout.page-header>
    @else
        <x-layout.page-header eyebrow="System" title="Source authorization grants" description="Define which source datasets may be accessed, staged, reviewed, transformed, retained, reused, or published.">
            <x-slot name="actions"><x-ui.button href="{{ route('administration.authorization-grants.create') }}"><x-ui.icon name="plus" size="4" /> Add grant</x-ui.button></x-slot>
        </x-layout.page-header>
    @endif

    @if ($message)<x-ui.alert variant="success" title="Authorization updated">{{ $message }}</x-ui.alert>@endif
    <x-ui.validation-summary title="Grant requires attention" />

    @if ($view === 'create')
        <x-ui.panel title="Grant terms" description="Select the data source, scope, permitted operations, users, retention, reuse, publication, and evidence terms.">
        <form wire:submit="submitGrantForm" class="grid gap-4 md:grid-cols-2">
            <x-ui.select id="data-source" label="Data source" wire:model.live="dataSourceId" required>
                <option value="">Select a data source</option>
                @foreach ($this->dataSources as $dataSource)
                    <option value="{{ $dataSource->id }}">{{ $dataSource->name }} ({{ $dataSource->code }})</option>
                @endforeach
            </x-ui.select>
            <div class="flex items-center rounded-md border border-border bg-surface-muted px-3 py-2 text-sm text-muted">
                <span>Data provider: <span class="font-medium text-foreground">{{ $this->dataSources->firstWhere('id', $dataSourceId)?->provider?->name ?? 'Derived from data source' }}</span></span>
            </div>
            <x-ui.input id="source-name" label="Dataset scope name" hint="The name used to identify datasets covered by this grant." wire:model="sourceName" required />
            <x-ui.tag-input id="grant-periods" label="Periods" property="periods" placeholder="e.g. 2024 or 2024-2025" hint="Type a period and press Enter." required />
            <x-ui.tag-input id="grant-concepts" label="Concepts" property="concepts" placeholder="e.g. total_health_expenditure" hint="Type a concept and press Enter." required />
            <x-ui.tag-input id="grant-geographies" label="Geographies" property="geographies" placeholder="e.g. national" hint="Type a geography and press Enter." required />
            <x-ui.tag-input id="grant-grains" label="Data grains" property="grains" placeholder="e.g. national_hc_function" hint="Type a grain and press Enter." required />
            <fieldset class="md:col-span-2">
                <legend class="text-sm font-medium text-foreground">Permitted operations</legend>
                <div class="mt-2 flex flex-wrap gap-3">
                    @foreach (SourceAuthorizationOperation::cases() as $operation)
                        <label class="inline-flex items-center gap-2 text-sm text-muted"><input type="checkbox" wire:model="operations" value="{{ $operation->value }}" class="rounded border-border text-primary focus:ring-primary" />{{ str($operation->value)->title() }}</label>
                    @endforeach
                </div>
            </fieldset>
            <fieldset class="md:col-span-2">
                <legend class="text-sm font-medium text-foreground">Authorized users</legend>
                <div class="mt-2 flex flex-wrap gap-3">
                    @foreach ($this->users as $user)
                        <label class="inline-flex items-center gap-2 text-sm text-muted"><input type="checkbox" wire:model="authorizedUserIds" value="{{ $user->id }}" class="rounded border-border text-primary focus:ring-primary" />{{ $user->name }}</label>
                    @endforeach
                </div>
            </fieldset>
            <x-ui.textarea id="retention-terms" label="Retention terms" wire:model="retentionTerms" required />
            <x-ui.textarea id="reuse-terms" label="Reuse terms" wire:model="reuseTerms" required />
            <x-ui.textarea id="publication-terms" label="Publication terms" wire:model="publicationTerms" required />
            <x-ui.input id="revocation-contact" label="Revocation contact" wire:model="revocationContact" required />
            <x-ui.input id="grant-effective-from" label="Effective from" type="date" wire:model="effectiveFrom" required />
            <x-ui.input id="grant-effective-until" label="Effective until" type="date" wire:model="effectiveUntil" />
            <x-ui.input id="evidence-uri" label="Source-owner evidence URI" type="url" wire:model="evidenceUri" />
            <x-ui.input id="evidence-reference" label="Evidence reference" wire:model="evidenceReference" />
            <x-ui.textarea id="grant-reason" label="Reason" wire:model="reason" required />
            <div class="flex items-end justify-end"><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="submitGrantForm"><span wire:loading.remove wire:target="submitGrantForm">Create draft grant</span><span wire:loading wire:target="submitGrantForm">Creating grant...</span></x-ui.button></div>
        </form>
    </x-ui.panel>
    @else

    <div class="max-w-md"><x-data.search-input id="grant-search" wire:model.live.debounce.300ms="search" placeholder="Data source, dataset, or provider" /></div>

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
                <thead class="bg-surface-muted"><tr><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Data source</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Dataset scope</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Validity</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Actions</th></tr></thead>
                <tbody class="divide-y divide-border">
                    @foreach ($this->grants as $grant)
                        <tr wire:key="source-grant-{{ $grant->id }}">
                            <td class="px-5 py-4"><p class="text-sm font-semibold text-foreground">{{ $grant->dataSource?->name ?? 'Unlinked data source' }}</p><p class="mt-1 text-xs text-muted">{{ $grant->dataSource?->code ?? 'Requires reassignment' }} · {{ $grant->dataSource?->provider?->name ?? $grant->sourceOwner?->name }}</p></td>
                            <td class="px-5 py-4 text-sm text-muted">{{ $grant->source_name }}</td>
                            <td class="px-5 py-4 text-sm text-muted">{{ $grant->effective_from?->toDateString() }}{{ $grant->effective_until ? ' - '.$grant->effective_until->toDateString() : '' }}</td>
                            <td class="px-5 py-4 text-sm text-muted">{{ $grant->status->value }}</td>
                            <td class="whitespace-nowrap px-5 py-4 text-right text-sm">
                                <div class="inline-flex items-center justify-end gap-2">
                                    @if ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Draft)
                                        <x-ui.button type="button" size="compact" variant="secondary" wire:click="submitForReview({{ $grant->id }})" wire:loading.attr="disabled" wire:target="submitForReview({{ $grant->id }})"><span wire:loading.remove wire:target="submitForReview({{ $grant->id }})">Submit for review</span><span wire:loading wire:target="submitForReview({{ $grant->id }})">Submitting...</span></x-ui.button>
                                    @elseif ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Review)
                                        <x-ui.button type="button" size="compact" variant="primary" wire:click="activateGrant({{ $grant->id }})" wire:loading.attr="disabled" wire:target="activateGrant({{ $grant->id }})"><span wire:loading.remove wire:target="activateGrant({{ $grant->id }})">Activate</span><span wire:loading wire:target="activateGrant({{ $grant->id }})">Activating...</span></x-ui.button>
                                        <x-ui.action-menu label="More actions for {{ $grant->source_name }}"><a role="menuitem" href="{{ route('administration.authorization-grants', ['action' => 'revoke', 'grant' => $grant->id]) }}" class="block rounded px-3 py-2 text-left text-sm text-danger hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Revoke</a>@if (in_array($grant->status, [\App\Enums\SourceAuthorizationGrantStatus::Active, \App\Enums\SourceAuthorizationGrantStatus::Expired], true))<a role="menuitem" href="{{ route('administration.authorization-grants', ['action' => 'supersede', 'grant' => $grant->id]) }}" class="block rounded px-3 py-2 text-left text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Supersede</a>@endif</x-ui.action-menu>
                                    @elseif ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Active)
                                        <x-ui.button type="button" size="compact" variant="secondary" wire:click="expireGrant({{ $grant->id }})" wire:loading.attr="disabled" wire:target="expireGrant({{ $grant->id }})"><span wire:loading.remove wire:target="expireGrant({{ $grant->id }})">Expire</span><span wire:loading wire:target="expireGrant({{ $grant->id }})">Expiring...</span></x-ui.button>
                                        <x-ui.action-menu label="More actions for {{ $grant->source_name }}"><a role="menuitem" href="{{ route('administration.authorization-grants', ['action' => 'revoke', 'grant' => $grant->id]) }}" class="block rounded px-3 py-2 text-left text-sm text-danger hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Revoke</a><a role="menuitem" href="{{ route('administration.authorization-grants', ['action' => 'supersede', 'grant' => $grant->id]) }}" class="block rounded px-3 py-2 text-left text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Supersede</a></x-ui.action-menu>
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
                        <div><p class="text-sm font-semibold text-foreground">{{ $grant->dataSource?->name ?? 'Unlinked data source' }}</p><p class="mt-1 text-xs text-muted">{{ $grant->source_name }} · {{ $grant->dataSource?->provider?->name ?? $grant->sourceOwner?->name }}</p></div>
                        <x-ui.badge variant="info">{{ $grant->status->value }}</x-ui.badge>
                    </div>
                    <dl class="grid grid-cols-2 gap-3 text-xs"><div><dt class="text-muted">Effective from</dt><dd class="mt-1 font-medium text-foreground">{{ $grant->effective_from?->toDateString() }}</dd></div><div><dt class="text-muted">Effective until</dt><dd class="mt-1 font-medium text-foreground">{{ $grant->effective_until?->toDateString() ?? 'Open-ended' }}</dd></div></dl>
                    @if ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Draft)<x-ui.button type="button" size="sm" variant="secondary" wire:click="submitForReview({{ $grant->id }})" wire:loading.attr="disabled" wire:target="submitForReview({{ $grant->id }})">Submit for review</x-ui.button>@elseif ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Review)<div class="flex flex-wrap gap-2"><x-ui.button type="button" size="sm" variant="primary" wire:click="activateGrant({{ $grant->id }})">Activate</x-ui.button><x-ui.button type="button" size="sm" variant="danger" :href="route('administration.authorization-grants', ['action' => 'revoke', 'grant' => $grant->id])">Revoke</x-ui.button></div>@elseif ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Active)<div class="flex flex-wrap gap-2"><x-ui.button type="button" size="sm" variant="secondary" wire:click="expireGrant({{ $grant->id }})">Expire</x-ui.button><x-ui.button type="button" size="sm" variant="danger" :href="route('administration.authorization-grants', ['action' => 'revoke', 'grant' => $grant->id])">Revoke</x-ui.button><x-ui.button size="sm" variant="secondary" :href="route('administration.authorization-grants', ['action' => 'supersede', 'grant' => $grant->id])">Supersede</x-ui.button></div>@elseif ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Expired)<x-ui.button size="sm" variant="secondary" :href="route('administration.authorization-grants', ['action' => 'supersede', 'grant' => $grant->id])">Supersede</x-ui.button>@endif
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

    @if ($view === 'index' && in_array($action, ['revoke', 'supersede'], true) && $actionGrantId)
        @php($selectedGrant = $this->grant($actionGrantId))
        <x-ui.modal :title="$action === 'revoke' ? 'Revoke authorization grant' : 'Supersede authorization grant'" description="{{ $selectedGrant->source_name }}" :close-url="route('administration.authorization-grants')">
            <form wire:submit="executeAction" class="space-y-4">
                @if ($action === 'supersede')
                    <x-ui.select label="Replacement grant" wire:model="replacementId" required>
                        <option value="">Select a replacement grant</option>
                        @foreach ($this->grants as $replacement)
                            @if ($replacement->id !== $selectedGrant->id && $replacement->data_source_id === $selectedGrant->data_source_id)
                                <option value="{{ $replacement->id }}">{{ $replacement->source_name }} ({{ $replacement->status->value }})</option>
                            @endif
                        @endforeach
                    </x-ui.select>
                @endif
                <x-ui.textarea label="Reason" wire:model="actionReason" required />
                <div class="flex justify-end gap-2"><x-ui.button href="{{ route('administration.authorization-grants') }}" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit" variant="{{ $action === 'revoke' ? 'danger' : 'primary' }}">Confirm {{ $action === 'revoke' ? 'revocation' : 'supersession' }}</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>
