<?php

use App\Enums\CurrencyBasis;
use App\Models\AccountingRound;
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
            $this->roundService->updateMetadata(auth()->user(), AccountingRound::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($this->editingRoundId), $attributes);
            $this->message = 'Accounting round metadata updated.';
            $this->resetRoundForm();

            return;
        }

        $this->roundService->create(auth()->user(), $attributes, $this->reportingPeriodIds);
        $this->resetRoundForm();
        $this->message = 'Accounting round opened.';
    }

    public function editRound(int $roundId): void
    {
        $round = AccountingRound::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($roundId);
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

    #[Computed]
    public function rounds()
    {
        return AccountingRound::query()->with('periods')->withCount('shaAccounts')->where('country_code', config('health_financing.instance.country_code'))->latest()->get();
    }

    #[Computed]
    public function reportingPeriods()
    {
        return ReportingPeriod::query()->where('is_active', true)->orderByDesc('starts_on')->get();
    }

    public function render(): mixed
    {
        return $this->view();
    }

    private function resetRoundForm(): void
    {
        $this->reset(['name', 'description', 'reportingPeriodIds', 'purpose', 'analyticalScope', 'exchangeRateBasis', 'assumptions', 'limitations', 'preparationNotes', 'editingRoundId']);
        $this->methodologyVersion = 'SHA 2011';
        $this->reportingCurrency = CountryCatalog::currency(config('health_financing.instance.country_code')) ?? '';
        $this->currencyBasis = CurrencyBasis::CurrentLocalCurrency->value;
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
                <x-ui.button type="button" wire:click="create"><x-ui.icon name="plus" size="4" /> Open round</x-ui.button>
            @endif
        </x-slot>
    </x-layout.page-header>

    @if ($message)<x-ui.alert class="mb-6" variant="success">{{ $message }}</x-ui.alert>@endif

    @if ($roundView === 'create')
        <x-ui.panel :title="$editingRoundId ? 'Edit round metadata' : 'Open a round'" :description="$editingRoundId ? 'Metadata is editable until the round is closed or its first SHA account is assembled.' : 'Multiple rounds may stay open for the same reporting period.'">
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
                @if ($editingRoundId)
                    <div class="flex flex-wrap gap-3">
                        <x-ui.button type="submit"><x-ui.icon name="save" size="4" />Save metadata</x-ui.button>
                        <x-ui.button type="button" wire:click="cancelEdit" variant="secondary">Cancel</x-ui.button>
                    </div>
                @else
                    <x-ui.tag-select id="round-reporting-periods" label="Reporting periods" property="reportingPeriodIds" :groups="['' => $this->reportingPeriods->map(fn ($period): array => ['value' => (string) $period->id, 'label' => $period->label])->all()]" hint="Select periods from the reporting-period catalogue." required />
                    <x-ui.button type="submit"><x-ui.icon name="plus" size="4" />Open round</x-ui.button>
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
                            @if ($round->classification_versions)
                                <p class="mt-2 text-xs text-muted">Classifications: {{ collect($round->classification_versions)->map(fn (string $version, string $dimension): string => $dimension.' '.$version)->join(', ') }}</p>
                            @endif
                            <p class="mt-2 text-xs {{ $round->metadataIsEditable() ? 'text-success' : 'text-muted' }}">{{ $round->metadataIsEditable() ? 'Editable until an account is assembled or the round is closed.' : 'Metadata locked after account assembly or round closure.' }}</p>
                        </div>
                        <div class="flex items-center gap-3">
                            @if ($round->metadataIsEditable())
                                <x-ui.button wire:click="editRound({{ $round->id }})" variant="secondary">Edit</x-ui.button>
                            @endif
                            @if ($round->status === 'OPEN')
                                <x-ui.button wire:click="closeRound({{ $round->id }})" variant="secondary">Close</x-ui.button>
                            @endif
                        </div>
                    </article>
                @empty
                    <x-ui.empty-state title="No accounting rounds" description="Open a round to begin selecting source decisions and compiling accounts." icon="accounts" />
                @endforelse
            </div>
        </x-ui.panel>
    @endif
</div>
