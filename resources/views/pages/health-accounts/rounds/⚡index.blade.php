<?php

use App\Enums\CurrencyBasis;
use App\Models\AccountingRound;
use App\Models\IchaClassification;
use App\Models\ReportingPeriod;
use App\Services\AccountingRoundService;
use App\Services\CountryCatalog;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public string $name = '';
    public string $description = '';
    public array $reportingPeriodIds = [];
    public array $classificationIds = [];
    public array $coreClassificationIds = [];
    public array $maximumLevels = [];
    public string $purpose = '';
    public string $analyticalScope = '';
    public string $methodologyVersion = 'SHA 2011';
    public string $reportingCurrency = '';
    public string $currencyBasis = CurrencyBasis::CurrentLocalCurrency->value;
    public string $exchangeRateBasis = '';
    public string $assumptions = '';
    public string $limitations = '';
    public string $preparationNotes = '';
    public string $roundView = 'index';
    public ?int $editingRoundId = null;
    public ?string $message = null;

    private AccountingRoundService $roundService;

    public function boot(AccountingRoundService $roundService): void
    {
        $this->roundService = $roundService;
    }

    public function mount(): void
    {
        $this->reportingCurrency = CountryCatalog::currency(config('health_financing.instance.country_code')) ?? '';
        $this->initializeCoreClassificationIds();
    }

    public function create(): void
    {
        $this->roundView = 'create';
    }

    public function index(): void
    {
        $this->roundView = 'index';
        $this->resetRoundForm();
    }

    public function createRound(): void
    {
        $attributes = [
            'name' => $this->name,
            'description' => $this->description,
            'purpose' => $this->purpose,
            'analytical_scope' => $this->analyticalScope,
            'methodology_version' => $this->methodologyVersion,
            'reporting_currency' => $this->reportingCurrency,
            'currency_basis' => $this->currencyBasis,
            'exchange_rate_basis' => $this->exchangeRateBasis,
            'assumptions' => $this->assumptions,
            'limitations' => $this->limitations,
            'preparation_notes' => $this->preparationNotes,
        ];

        if ($this->editingRoundId !== null) {
            $this->roundService->updateMetadata(
                auth()->user(),
                AccountingRound::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($this->editingRoundId),
                $attributes,
                $this->reportingPeriodIds,
                [...array_values($this->coreClassificationIds), ...$this->classificationIds],
                $this->maximumLevels,
            );
            $this->message = 'Accounting round metadata updated.';
            $this->resetRoundForm();

            return;
        }

        $this->roundService->create(auth()->user(), $attributes, $this->reportingPeriodIds, [...array_values($this->coreClassificationIds), ...$this->classificationIds], $this->maximumLevels);
        $this->resetRoundForm();
        $this->message = 'Draft accounting round created. Review its scope before activation.';
    }

    public function editRound(int $roundId): void
    {
        $round = AccountingRound::query()->where('country_code', config('health_financing.instance.country_code'))->with(['periods', 'classifications'])->findOrFail($roundId);
        abort_unless($round->metadataIsEditable(), 422, 'This accounting round metadata is locked.');

        $this->editingRoundId = $round->id;
        $this->name = $round->name;
        $this->description = (string) $round->description;
        $this->purpose = (string) $round->purpose;
        $this->analyticalScope = (string) $round->analytical_scope;
        $this->methodologyVersion = (string) $round->methodology_version;
        $this->reportingCurrency = (string) $round->reporting_currency;
        $this->currencyBasis = $round->currency_basis?->value ?? CurrencyBasis::CurrentLocalCurrency->value;
        $this->exchangeRateBasis = (string) $round->exchange_rate_basis;
        $this->assumptions = (string) $round->assumptions;
        $this->limitations = (string) $round->limitations;
        $this->preparationNotes = (string) $round->preparation_notes;
        $this->reportingPeriodIds = $round->periods->modelKeys();
        $this->coreClassificationIds = $round->classifications->where('framework_role', 'CORE')->mapWithKeys(fn (IchaClassification $classification): array => [$classification->dimension => $classification->id])->all();
        $this->classificationIds = $round->classifications->where('framework_role', 'EXTENDED')->modelKeys();
        $this->maximumLevels = $round->classifications->mapWithKeys(fn (IchaClassification $classification): array => [$classification->id => $classification->pivot->maximum_level])->filter(fn (mixed $level): bool => $level !== null)->all();
        $this->roundView = 'create';
    }

    public function cancelEdit(): void
    {
        $this->resetRoundForm();
        $this->roundView = 'index';
    }

    public function closeRound(int $roundId): void
    {
        $this->roundService->close(auth()->user(), AccountingRound::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($roundId));
        $this->message = 'Accounting round closed.';
    }

    public function activateRound(int $roundId): void
    {
        $this->roundService->activate(auth()->user(), AccountingRound::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($roundId));
        $this->message = 'Accounting round activated. Its period, methodology, currency, and classification scope are now frozen.';
    }

    #[Computed]
    public function rounds()
    {
        return AccountingRound::query()->with(['periods', 'classifications'])->withCount('shaAccounts')->where('country_code', config('health_financing.instance.country_code'))->latest()->get();
    }

    #[Computed]
    public function reportingPeriods()
    {
        return ReportingPeriod::query()->where('is_active', true)->orderByDesc('starts_on')->get();
    }

    #[Computed]
    public function classifications()
    {
        return IchaClassification::query()
            ->with('codes')
            ->where('verification_status', 'VERIFIED')
            ->orderBy('sort_order')
            ->orderBy('dimension')
            ->get();
    }

    public function render(): mixed
    {
        return $this->view();
    }

    private function resetRoundForm(): void
    {
        $this->reset(['name', 'description', 'reportingPeriodIds', 'classificationIds', 'coreClassificationIds', 'maximumLevels', 'purpose', 'analyticalScope', 'exchangeRateBasis', 'assumptions', 'limitations', 'preparationNotes', 'editingRoundId']);
        $this->initializeCoreClassificationIds();
        $this->methodologyVersion = 'SHA 2011';
        $this->reportingCurrency = CountryCatalog::currency(config('health_financing.instance.country_code')) ?? '';
        $this->currencyBasis = CurrencyBasis::CurrentLocalCurrency->value;
    }

    private function initializeCoreClassificationIds(): void
    {
        $this->coreClassificationIds = IchaClassification::query()
            ->where('framework_role', 'CORE')
            ->where('verification_status', 'VERIFIED')
            ->orderBy('sort_order')
            ->get()
            ->unique('dimension')
            ->mapWithKeys(fn (IchaClassification $classification): array => [$classification->dimension => $classification->id])
            ->all();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Health Accounts Engine'], ['label' => 'Accounting rounds']]" />
    <x-layout.page-header title="Accounting rounds" description="Open and manage independent health-accounts workspaces for one or more reporting periods.">
        <x-slot name="actions">
            @if ($roundView === 'create')
                <x-ui.button type="button" wire:click="index" variant="secondary"><x-ui.icon name="arrow-left" size="4" /> Back to rounds</x-ui.button>
            @else
                <x-ui.button type="button" wire:click="create"><x-ui.icon name="plus" size="4" /> Create draft round</x-ui.button>
            @endif
        </x-slot>
    </x-layout.page-header>

    @if (session('warning'))<x-ui.alert class="mb-6" variant="warning" title="Accounting round required">{{ session('warning') }}</x-ui.alert>@endif
    @if ($message)<x-ui.alert class="mb-6" variant="success">{{ $message }}</x-ui.alert>@endif

    @if ($roundView === 'create')
        <x-ui.panel :title="$editingRoundId ? 'Edit draft round' : 'Create a draft round'" :description="$editingRoundId ? 'Draft metadata and scope remain editable until activation.' : 'Configure the accounting exercise before making it available as a working round.'">
            <form wire:submit="createRound" class="space-y-4">
                <x-ui.input wire:model="name" label="Round name" required placeholder="Official FY 2024/25 estimate" />
                <div class="grid gap-4 lg:grid-cols-2">
                    <x-ui.textarea wire:model="description" label="Description" />
                    <x-ui.textarea wire:model="purpose" label="Purpose" required hint="Why is this accounting exercise being conducted?" />
                </div>
                <x-ui.textarea wire:model="analyticalScope" label="Analytical scope" required hint="Describe included geography, populations, expenditure boundaries, and exclusions." />
                <div class="border-t border-border pt-4">
                    <p class="text-sm font-semibold text-foreground">Methodology and currency</p>
                    <div class="mt-3 grid gap-4 lg:grid-cols-3">
                        <x-ui.select wire:model="methodologyVersion" label="Methodology version" required>
                            <option value="">Select methodology</option>
                            @foreach (config('health_financing.accounting_round.methodology_versions', []) as $methodology)
                                <option value="{{ $methodology }}">{{ $methodology }}</option>
                            @endforeach
                        </x-ui.select>
                        <x-ui.select wire:model="reportingCurrency" label="Reporting currency" required>
                            <option value="">Select currency</option>
                            @foreach (config('health_financing.accounting_round.currencies', []) as $currency)
                                <option value="{{ $currency }}">{{ $currency }}</option>
                            @endforeach
                        </x-ui.select>
                        <x-ui.select wire:model="currencyBasis" label="Currency basis" required>
                            @foreach (CurrencyBasis::cases() as $basis)
                                <option value="{{ $basis->value }}">{{ str($basis->value)->lower()->headline() }}</option>
                            @endforeach
                        </x-ui.select>
                        <x-ui.textarea class="lg:col-span-2" wire:model="exchangeRateBasis" label="Exchange-rate basis" hint="Optional source or method used for currency conversion." />
                    </div>
                </div>
                <div class="border-t border-border pt-4">
                    <p class="text-sm font-semibold text-foreground">Preparation context</p>
                    <div class="mt-3 grid gap-4 lg:grid-cols-3">
                        <x-ui.textarea wire:model="assumptions" label="Assumptions" />
                        <x-ui.textarea wire:model="limitations" label="Limitations" />
                        <x-ui.textarea wire:model="preparationNotes" label="Preparation notes" hint="Optional policy questions, financing-flow context, or setup decisions." />
                    </div>
                </div>
                <div class="border-t border-border pt-4">
                    <p class="text-sm font-semibold text-foreground">Classification scope</p>
                    <p class="mt-1 text-xs leading-5 text-muted">HC, HP, and HF are required for every round. Select the extended classifications supported by available evidence.</p>
                    <div class="mt-3 rounded-md border border-border bg-surface-muted p-4">
                        <p class="text-xs font-semibold uppercase tracking-wider text-muted">Required core</p>
                        <div class="mt-3 grid gap-3 sm:grid-cols-3">
                            @foreach ($this->classifications->where('framework_role', 'CORE')->groupBy('dimension') as $dimension => $classifications)
                                <x-ui.select wire:key="core-classification-{{ $dimension }}" :label="$dimension.' classification version'" wire:model.live="coreClassificationIds.{{ $dimension }}" required>
                                    <option value="">Select version</option>
                                    @foreach ($classifications as $classification)
                                        <option value="{{ $classification->id }}">{{ $classification->title }} · {{ $classification->version }}</option>
                                    @endforeach
                                </x-ui.select>
                            @endforeach
                        </div>
                    </div>
                    <div class="mt-4">
                        <x-ui.tag-select id="round-classifications" label="Extended classifications" property="classificationIds" :groups="$this->classifications->where('framework_role', 'EXTENDED')->groupBy('classification_group')->map(fn ($classifications) => $classifications->map(fn ($classification): array => ['value' => (string) $classification->id, 'label' => $classification->dimension.' · '.$classification->title.' ('.$classification->version.')'])->all())->all()" hint="Choose one version per dimension. Beneficiary category sets are grouped but selected independently." />
                    </div>
                    <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($this->classifications->whereIn('id', [...array_map('intval', array_values($this->coreClassificationIds)), ...array_map('intval', $classificationIds)]) as $classification)
                            <x-ui.input type="number" min="1" :max="$classification->codes->max('level')" wire:model="maximumLevels.{{ $classification->id }}" :label="$classification->dimension.' maximum depth'" :hint="'Optional; available levels 1-'.$classification->codes->max('level').'.'" />
                        @endforeach
                    </div>
                </div>
                <x-ui.tag-select id="round-reporting-periods" label="Reporting periods" property="reportingPeriodIds" :groups="['' => $this->reportingPeriods->map(fn ($period): array => ['value' => (string) $period->id, 'label' => $period->label])->all()]" hint="Select periods from the reporting-period catalogue." required />
                @if ($editingRoundId)
                    <div class="flex flex-wrap gap-3">
                        <x-ui.button type="submit"><x-ui.icon name="save" size="4" />Save metadata</x-ui.button>
                        <x-ui.button type="button" wire:click="cancelEdit" variant="secondary">Cancel</x-ui.button>
                    </div>
                @else
                    <x-ui.button type="submit"><x-ui.icon name="plus" size="4" />Create draft round</x-ui.button>
                @endif
            </form>
        </x-ui.panel>
    @else
        <x-ui.panel title="Available rounds" description="Select a round from workspace URLs to keep parallel work independent.">
            <div class="space-y-3">
                @forelse ($this->rounds as $round)
                    <article class="flex flex-wrap items-start justify-between gap-4 rounded-md border border-border p-4">
                        <div>
                            <div class="flex flex-wrap items-center gap-2"><h2 class="font-semibold text-foreground">{{ $round->name }}</h2><x-ui.badge :variant="$round->status === 'OPEN' ? 'success' : 'neutral'">{{ str($round->status)->lower()->headline() }}</x-ui.badge></div>
                            <p class="mt-1 text-sm text-muted">{{ $round->description ?: 'No description provided.' }}</p>
                            <p class="mt-2 text-xs text-muted">{{ $round->periods->pluck('label')->join(', ') }}</p>
                            @if ($round->purpose)
                                <p class="mt-3 text-sm text-foreground"><span class="font-semibold">Purpose:</span> {{ $round->purpose }}</p>
                            @endif
                            @if ($round->analytical_scope)
                                <p class="mt-2 text-sm text-muted"><span class="font-semibold text-foreground">Scope:</span> {{ $round->analytical_scope }}</p>
                            @endif
                            <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted">
                                @if ($round->methodology_version)<span>Method: {{ $round->methodology_version }}</span>@endif
                                @if ($round->reporting_currency)<span>Currency: {{ $round->reporting_currency }}</span>@endif
                                @if ($round->currency_basis)<span>Basis: {{ str($round->currency_basis->value)->lower()->headline() }}</span>@endif
                            </div>
                            <p class="mt-2 text-xs text-muted">Classifications: {{ $round->classifications->map(fn ($classification): string => $classification->dimension.' '.$classification->version)->join(', ') }}</p>
                            <p class="mt-2 text-xs {{ $round->metadataIsEditable() ? 'text-success' : 'text-muted' }}">{{ $round->metadataIsEditable() ? 'Draft scope is editable until activation.' : 'Scope frozen at activation.' }}</p>
                        </div>
                        <div class="flex items-center gap-3">
                            @if ($round->metadataIsEditable())
                                <x-ui.button wire:click="editRound({{ $round->id }})" variant="secondary">Edit</x-ui.button>
                                <x-ui.button wire:click="activateRound({{ $round->id }})">Activate</x-ui.button>
                            @endif
                            @if ($round->status === 'OPEN')
                                <x-ui.button wire:click="closeRound({{ $round->id }})" variant="secondary">Close</x-ui.button>
                            @endif
                        </div>
                    </article>
                @empty
                    <x-ui.empty-state title="No accounting rounds" description="Create and activate a draft round to begin selecting source decisions and compiling accounts." icon="accounts" />
                @endforelse
            </div>
        </x-ui.panel>
    @endif
</div>
