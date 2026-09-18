<?php

use App\Enums\ReferenceInputDataType;
use App\Enums\CurrencyBasis;
use App\Enums\IndicatorContractStatus;
use App\Enums\IndicatorPeriodicity;
use App\Enums\GeographyLevel;
use App\Http\Middleware\PersistAccountingRound;
use App\Models\DerivedIndicator;
use App\Models\Geography;
use App\Models\IchaClassification;
use App\Models\AccountingRound;
use App\Models\IndicatorContract;
use App\Models\IndicatorContractPreset;
use App\Models\ReferenceInput;
use App\Models\ReportingPeriod;
use App\Models\ShaAccount;
use App\Services\DerivedIndicatorService;
use App\Services\IndicatorContractService;
use Illuminate\Support\Number;
use Illuminate\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

new class extends Component
{
    public string $view = 'catalogue';

    public string $statusFilter = 'all';

    public ?string $message = null;

    public string $calculationPeriod = '2024';

    #[Url(as: 'round', except: '')]
    public string $round = '';

    public string $calculationGeography = 'national';

    public string $calculationDiseaseCode = '';

    public string $geographyApplicability = 'national_only';

    public array $geographyLevels = [];

    public string $geographyAggregation = 'sum';

    public string $code = '';

    public string $version = 'indicator-v1';

    public string $title = '';

    public string $domain = 'Fiscal space';

    public string $definition = '';

    public string $numerator = '';

    public string $denominator = '';

    public string $unit = 'PERCENT';

    public string $period = 'annual';

    public string $diseaseApplicability = 'none';

    public string $diseaseClassificationVersion = '';

    public string $diseaseAggregation = 'sum';

    /** @var array<int, string> */
    public array $diseaseScope = [];

    public string $sourcePath = '';

    public string $calculationMethod = '';

    public array $qualityRules = ['requires_approved_sha_account' => true];

    public string $limitations = '';

    public ?int $supersedesContractId = null;

    /** @var array<int, int> */
    public array $selectedShaAccountIds = [];

    public ?int $selectedReferenceInputId = null;

    public string $seriesKey = '';

    public string $referenceLabel = '';

    public string $sourceName = '';

    public string $referenceSourcePath = '';

    public string $vintage = '';

    public string $referencePeriod = '';

    public string $referenceValue = '';

    public string $referenceUnit = '';

    public string $currencyBasis = '';

    public string $dataType = 'REPORTED';

    public string $lineage = '';

    public string $approvalContext = '';

    public string $referenceVersion = 'reference-v1';

    private IndicatorContractService $contractService;

    private DerivedIndicatorService $derivedIndicatorService;

    public function mount(): void
    {
        if (request()->routeIs('workspace.analytics.indicators.contracts.create')) {
            $this->view = 'create-contract';

            return;
        }
        if (request()->routeIs('workspace.analytics.indicators.references.create')) {
            $this->view = 'create-reference';

            return;
        }
        $requestedView = (string) (request()->route('indicatorView') ?? request()->query('view', 'catalogue'));
        $this->statusFilter = (string) request()->query('status', 'all');
        $this->view = match ($requestedView) {
            'review-queue' => 'contracts',
            'approved-contracts' => 'contracts',
            'domain-gaps' => 'catalogue',
            default => in_array($requestedView, ['catalogue', 'contracts', 'reference-inputs', 'derived-results'], true) ? $requestedView : 'catalogue',
        };
        if ($requestedView === 'review-queue') {
            $this->statusFilter = 'REVIEW';
        } elseif ($requestedView === 'approved-contracts') {
            $this->statusFilter = 'APPROVED';
        }
    }

    public function boot(IndicatorContractService $contractService, DerivedIndicatorService $derivedIndicatorService): void
    {
        $this->contractService = $contractService;
        $this->derivedIndicatorService = $derivedIndicatorService;
    }

    public function index(): void
    {
        $this->view = 'catalogue';
        $this->statusFilter = 'all';
        $this->message = null;
    }

    public function updatedStatusFilter(): void
    {
        unset($this->contracts);
    }

    public function createContractView(): void
    {
        $this->authorize('create', IndicatorContract::class);
        $this->view = 'create-contract';
    }

    public function usePreset(string $code): void
    {
        $this->authorize('create', IndicatorContract::class);
        $preset = IndicatorContractPreset::query()->where('code', $code)->where('is_active', true)->firstOrFail();
        $readiness = $this->contractService->presetReadiness($preset);

        if (! $readiness['ready']) {
            throw ValidationException::withMessages(['preset' => 'This preset is not realizable in the current environment. Missing: '.implode(', ', $readiness['missing']).'.']);
        }

        $this->code = $preset->code;
        $this->version = $preset->version;
        $this->title = $preset->title;
        $this->domain = $preset->domain;
        $this->definition = $preset->definition;
        $this->numerator = $preset->numerator;
        $this->denominator = $preset->denominator;
        $this->unit = $preset->unit;
        $this->period = $preset->period;
        $this->sourcePath = $preset->source_path;
        $this->calculationMethod = $preset->calculation_method;
        $this->qualityRules = $preset->quality_rules;
        $this->limitations = (string) ($preset->limitations['statement'] ?? '');
        $this->selectedShaAccountIds = $readiness['sha_account_ids'];
        $this->selectedReferenceInputId = $readiness['reference_input_id'];
        $this->view = 'create-contract';
        $this->message = 'Preset loaded. Review the pinned dependencies before creating the draft.';
    }

    public function createReferenceView(): void
    {
        $this->authorize('registerReferenceInput', IndicatorContract::class);
        $this->view = 'create-reference';
    }

    public function createReference(): void
    {
        $this->contractService->createReferenceInput(auth()->user(), [
            'series_key' => $this->seriesKey, 'label' => $this->referenceLabel, 'source_name' => $this->sourceName,
            'source_path' => $this->referenceSourcePath, 'vintage' => $this->vintage, 'period' => $this->referencePeriod,
            'value' => $this->referenceValue, 'unit' => $this->referenceUnit, 'currency_basis' => $this->currencyBasis,
            'data_type' => $this->dataType, 'lineage' => ['statement' => $this->lineage], 'approval_context' => ['statement' => $this->approvalContext],
            'version' => $this->referenceVersion,
        ]);
        $this->message = 'Reference input draft registered.';
        $this->view = 'reference-inputs';
    }

    public function submitReference(int $inputId): void
    {
        $input = ReferenceInput::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($inputId);
        $this->contractService->submitReferenceForReview($input, auth()->user());
        $this->message = 'Reference input submitted for review.';
    }

    public function approveReference(int $inputId): void
    {
        $input = ReferenceInput::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($inputId);
        $this->contractService->approveReferenceInput($input, auth()->user());
        $this->message = 'Reference input approved and pinned for future calculations.';
    }

    public function createContract(): void
    {
        $dependencies = [];
        foreach ($this->selectedShaAccountIds as $index => $selectedShaAccountId) {
            $dependencies[] = ['type' => 'sha_account', 'id' => $selectedShaAccountId, 'role' => $index === 0 ? 'numerator' : 'denominator'];
        }
        if ($this->selectedReferenceInputId !== null) {
            $dependencies[] = ['type' => 'reference_input', 'id' => $this->selectedReferenceInputId, 'role' => 'denominator'];
        }
        $this->contractService->createContract(auth()->user(), [
            'code' => $this->code, 'version' => $this->version, 'title' => $this->title, 'domain' => $this->domain,
            'definition' => $this->definition, 'numerator' => $this->numerator, 'denominator' => $this->denominator,
            'unit' => $this->unit, 'period' => $this->period, 'source_path' => $this->sourcePath,
            'calculation_method' => $this->calculationMethod, 'quality_rules' => $this->qualityRules,
            'disease_applicability' => $this->diseaseApplicability, 'disease_classification_version' => $this->diseaseClassificationVersion ?: null,
            'disease_aggregation' => $this->diseaseApplicability === 'specific' ? $this->diseaseAggregation : null, 'disease_scope' => $this->diseaseApplicability === 'specific' ? $this->diseaseScope : null,
            'geography_applicability' => $this->geographyApplicability, 'geography_levels' => $this->geographyLevels, 'geography_aggregation' => $this->geographyApplicability === 'national_only' ? null : $this->geographyAggregation,
            'limitations' => $this->limitations === '' ? null : ['statement' => $this->limitations],
            'supersedes_id' => $this->supersedesContractId,
        ], $dependencies);
        $this->message = 'Indicator contract draft created with pinned dependencies.';
        $this->view = 'contracts';
    }

    public function submitContract(int $contractId): void
    {
        $contract = $this->contract($contractId);
        $this->contractService->submitContractForReview($contract, auth()->user());
        $this->message = 'Indicator contract submitted for review.';
    }

    public function approveContract(int $contractId): void
    {
        $contract = $this->contract($contractId);
        $this->contractService->approveContract($contract, auth()->user());
        $this->message = 'Indicator contract approved.';
    }

    public function retireContract(int $contractId): void
    {
        $contract = $this->contract($contractId);
        $this->contractService->retireContract($contract, auth()->user());
        $this->message = 'Indicator contract retired. Create a new version for changes.';
    }

    public function calculate(int $contractId): void
    {
        $contract = IndicatorContract::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($contractId);
        $this->authorize('calculate', $contract);
        $accountingRound = AccountingRound::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'OPEN')
            ->findOrFail((int) session(PersistAccountingRound::SESSION_KEY));

        $existing = DerivedIndicator::query()
            ->where('indicator_contract_id', $contract->id)
            ->where('period', $this->calculationPeriod)
            ->where('geography', $this->calculationGeography)
            ->where('accounting_round_id', $accountingRound->id)
            ->where('disease_code', $contract->disease_applicability === 'specific' ? $this->calculationDiseaseCode : null)
            ->oldest('id')
            ->first();

        if ($existing !== null) {
            $this->message = 'This indicator is already calculated for the selected period and geography.';
            $this->view = 'derived-results';

            return;
        }

        $this->derivedIndicatorService->calculate(auth()->user(), $contract, $this->calculationPeriod, $this->calculationGeography, $accountingRound, $this->calculationDiseaseCode ?: null);
        $this->message = 'Indicator calculated from approved dependencies.';
        $this->view = 'derived-results';
    }


    #[Computed]
    public function contracts()
    {
        $contractQuery = IndicatorContract::query()
            ->with(['dependencies.shaAccount', 'dependencies.referenceInput'])
            ->where('country_code', config('health_financing.instance.country_code'));

        if ($this->statusFilter !== 'all') {
            $contractQuery->where('status', $this->statusFilter);
        }

        return $contractQuery->latest()->limit(100)->get();
    }

    #[Computed]
    public function statusCounts(): array
    {
        $counts = IndicatorContract::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return ['all' => (int) $counts->sum(), ...collect(IndicatorContractStatus::cases())->mapWithKeys(fn (IndicatorContractStatus $status): array => [$status->value => (int) ($counts[$status->value] ?? 0)])->all()];
    }

    #[Computed]
    public function references()
    {
        return ReferenceInput::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->latest()
            ->limit(100)
            ->get();
    }

    #[Computed]
    public function approvedAccounts()
    {
        return ShaAccount::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'APPROVED')
            ->latest()
            ->limit(100)
            ->get();
    }

    #[Computed]
    public function results()
    {
        return DerivedIndicator::query()
            ->with('contract')
            ->where('country_code', config('health_financing.instance.country_code'))
            ->latest()
            ->limit(100)
            ->get();
    }

    #[Computed]
    public function diseaseClassifications()
    {
        return IchaClassification::query()->where('dimension', 'DIS')->where('verification_status', 'VERIFIED')->orderBy('version')->get();
    }

    #[Computed]
    public function diseaseCodes()
    {
        if ($this->diseaseClassificationVersion === '') {
            return collect();
        }

        return IchaClassification::query()
            ->where('dimension', 'DIS')
            ->where('version', $this->diseaseClassificationVersion)
            ->where('verification_status', 'VERIFIED')
            ->first()
            ?->codes()
            ->selectable()
            ->orderBy('code')
            ->get() ?? collect();
    }

    #[Computed]
    public function candidates(): array
    {
        return $this->contractService->candidateDefinitions();
    }

    #[Computed]
    public function dataTypes(): array
    {
        return ReferenceInputDataType::cases();
    }

    #[Computed]
    public function reportingPeriods()
    {
        return ReportingPeriod::query()->where('is_active', true)->orderByDesc('starts_on')->get();
    }

    #[Computed]
    public function calculationGeographies()
    {
        return Geography::query()->where('is_active', true)->orderBy('level')->orderBy('name')->get();
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', IndicatorContract::class);

        return $this->view();
    }

    private function contract(int $contractId): IndicatorContract
    {
        $contract = IndicatorContract::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($contractId);
        $this->authorize('update', $contract);

        return $contract;
    }
}

?>

<div class="space-y-6">
    @php
        $headers = [
            'catalogue' => ['Indicator templates', 'Browse indicator templates and check whether their approved evidence paths are ready.'],
            'contracts' => ['Indicator contracts', 'Define versioned indicator evidence, formulas, denominators, quality rules, and pinned dependencies before calculating results.'],
            'reference-inputs' => ['Reference data', 'Review versioned reference inputs that support approved indicator calculations.'],
            'derived-results' => ['Indicators', 'Calculate and inspect derived indicators from approved contracts and pinned dependencies.'],
            'create-contract' => ['Create indicator contract', 'Define a versioned indicator contract and pin its approved dependencies.'],
            'create-reference' => ['Register reference data', 'Register a versioned reference input for review before it can support an indicator calculation.'],
        ];
        $header = $headers[$view] ?? $headers['contracts'];
    @endphp
    <x-layout.breadcrumbs :items="[['label' => 'Analytics & Publication'], ['label' => 'Indicators'], ['label' => $header[0]]]" />
    <x-layout.page-header eyebrow="Analytics & Publication" :title="$header[0]" :description="$header[1]">
        <x-slot name="actions">
            @if (in_array($view, ['create-contract', 'create-reference'], true))
                <x-ui.button :href="route('workspace.analytics.indicators.view', ['indicatorView' => 'contracts'])" wire:navigate variant="secondary"><x-ui.icon name="arrow-left" size="4" /> Back to indicators</x-ui.button>
            @elseif ($view === 'contracts')
                <x-ui.button :href="route('workspace.analytics.indicators.contracts.create')"><x-ui.icon name="plus" size="4" /> Add contract</x-ui.button>
            @elseif ($view === 'reference-inputs')
                <x-ui.button :href="route('workspace.analytics.indicators.references.create')"><x-ui.icon name="plus" size="4" /> Add reference</x-ui.button>
            @endif
        </x-slot>
    </x-layout.page-header>

    @if ($message)<x-ui.alert variant="success" title="Indicator workspace">{{ $message }}</x-ui.alert>@endif
    <x-ui.validation-summary />

    @if ($view === 'catalogue')
        <x-ui.panel title="Indicator templates" description="Templates remain unavailable until a contract and eligible evidence path are approved.">
            <div class="grid gap-3 md:grid-cols-2">
                @foreach ($this->candidates as $candidateCode => $candidate)
                    <div class="rounded-md border border-border bg-surface-muted p-4"><div class="flex items-start justify-between gap-3"><h3 class="text-sm font-semibold text-foreground">{{ $candidate['title'] }}</h3><span class="font-mono text-[11px] text-muted">{{ $candidateCode }}</span></div><div class="mt-3 flex gap-2 text-xs text-muted"><span>{{ $candidate['domain'] }}</span><span class="text-border">|</span><span>{{ $candidate['unit'] }}</span></div><div class="mt-4 flex items-center justify-between gap-3"><div class="text-xs text-muted">@if ($candidate['readiness']['ready']) Ready to configure @else Missing: {{ implode(', ', $candidate['readiness']['missing']) }} @endif</div><x-ui.button wire:click="usePreset('{{ $candidateCode }}')" wire:loading.attr="disabled" wire:target="usePreset('{{ $candidateCode }}')" variant="secondary" size="sm" :disabled="! $candidate['readiness']['ready']">Use preset</x-ui.button></div></div>
                @endforeach
            </div>
        </x-ui.panel>
    @elseif ($view === 'derived-results')
        <x-ui.panel title="Calculate indicator" description="Calculations use only approved contracts and their pinned approved dependencies.">
            <div class="grid gap-4 md:grid-cols-4"><x-ui.select wire:model.live="calculationPeriod" label="Period" required><option value="">Select period</option>@foreach ($this->reportingPeriods as $reportingPeriod)<option value="{{ $reportingPeriod->label }}">{{ $reportingPeriod->label }}</option>@endforeach</x-ui.select><x-ui.select wire:model.live="calculationGeography" label="Geography" required><option value="">Select geography</option>@foreach ($this->calculationGeographies as $geography)<option value="{{ $geography->code }}">{{ $geography->name }} ({{ $geography->code }})</option>@endforeach</x-ui.select><x-ui.input wire:model="calculationDiseaseCode" label="Disease code" hint="Required for disease-specific contracts." /><div class="flex items-end"><span wire:loading wire:target="calculate" class="text-xs text-muted">Calculating from approved dependencies...</span></div></div>
            <div class="mt-5 grid gap-3 md:grid-cols-2">@foreach ($this->contracts->filter(fn ($contract) => $contract->status->value === 'APPROVED') as $contract)@php($existingResult = $this->results->first(fn ($result): bool => $result->indicator_contract_id === $contract->id && $result->period === $calculationPeriod && $result->geography === $calculationGeography && $result->disease_code === ($contract->disease_applicability === 'specific' ? $calculationDiseaseCode : null)))<div class="flex items-center justify-between gap-3 rounded-md border border-border bg-surface-muted p-4"><div><p class="text-sm font-semibold text-foreground">{{ $contract->title }}</p><p class="font-mono text-xs text-muted">{{ $contract->code }} / {{ $contract->version }}</p></div>@if ($existingResult)<x-ui.badge variant="success">Already calculated · {{ $existingResult->result_version }}</x-ui.badge>@else<x-ui.button wire:click="calculate({{ $contract->id }})" wire:loading.attr="disabled" variant="primary" size="sm">Calculate</x-ui.button>@endif</div>@endforeach</div>
        </x-ui.panel>
            <x-ui.panel title="Derived results" description="Exact values, display precision, quality, and dependency lineage remain available for verification."><x-data.table><table class="min-w-full text-left text-sm"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Indicator</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Value</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Numerator / denominator</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Quality</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Lineage</th></tr></thead><tbody class="divide-y divide-border">@forelse ($this->results as $result)@php($currencyPlaces = config('health_financing.display.currency_decimal_places', 2))@php($formatValue = static fn (mixed $value, ?string $unit): string => $value === null ? 'n/a' : Number::format((float) $value, precision: in_array($unit, ['CURRENCY', 'ETB', 'USD', 'USD_PER_CAPITA'], true) ? $currencyPlaces : $result->display_precision))<tr><td class="px-5 py-4"><p class="font-medium text-foreground">{{ $result->code }}</p><p class="text-xs text-muted">{{ $result->period }} / {{ $result->geography }} / {{ $result->result_version }}</p></td><td class="px-5 py-4"><p class="font-semibold text-foreground">{{ $formatValue($result->display_value, $result->unit) }} {{ $result->unit }}</p><p class="text-xs text-muted">Exact: {{ $result->unrounded_value }}</p></td><td class="px-5 py-4 text-xs text-muted">{{ $formatValue($result->numerator_value, $result->numerator_unit) }} {{ $result->numerator_unit }} / {{ $formatValue($result->denominator_value, $result->denominator_unit) }} {{ $result->denominator_unit ?? '' }}</td><td class="px-5 py-4"><x-ui.badge :variant="$result->quality_status->value === 'PASS' ? 'success' : 'warning'">{{ $result->quality_status->value }} / {{ $result->data_type }}</x-ui.badge></td><td class="px-5 py-4 text-xs text-muted">{{ count($result->dependency_manifest) }} pinned dependencies</td></tr>@empty<x-data.empty-row :colspan="5" title="No derived results calculated yet" description="Calculate an approved indicator contract to produce derived results." icon="indicators" />@endforelse</tbody></table></x-data.table></x-ui.panel>
    @elseif ($view === 'create-reference')
        <x-ui.panel title="Register reference input" description="Every input is versioned and reviewed before a contract can use it.">
            <form wire:submit="createReference" class="grid gap-4 md:grid-cols-2">
                <x-ui.select wire:model="seriesKey" label="Series key" required><option value="">Select series</option><option value="GDP_CURRENT_ETB">GDP current prices</option><option value="GOVERNMENT_EXPENDITURE_ETB">Government expenditure</option><option value="POPULATION_PERSONS">Population</option></x-ui.select><x-ui.input wire:model="referenceLabel" label="Label" placeholder="Gross domestic product" required />
                <x-ui.input wire:model="sourceName" label="Source institution" placeholder="National statistics office" required /><x-ui.input wire:model="referenceSourcePath" label="Source document URI" type="url" placeholder="https://example.org/document" required />
                <x-ui.input wire:model="vintage" label="Vintage" hint="Source edition or release date, e.g. 2026-01." placeholder="2026-01" required /><x-ui.select wire:model="referencePeriod" label="Reference period" required><option value="">Select period</option>@foreach ($this->reportingPeriods as $reportingPeriod)<option value="{{ $reportingPeriod->label }}">{{ $reportingPeriod->label }}</option>@endforeach</x-ui.select>
                <x-ui.input wire:model="referenceValue" label="Value" type="number" step="any" required /><x-ui.select wire:model="referenceUnit" label="Unit" required><option value="">Select unit</option><option value="ETB">ETB</option><option value="USD">USD</option><option value="persons">Persons</option><option value="ratio">Ratio</option></x-ui.select>
                <x-ui.select wire:model="currencyBasis" label="Currency basis"><option value="">Not specified</option>@foreach (CurrencyBasis::cases() as $basis)<option value="{{ $basis->value }}">{{ str($basis->value)->replace('_', ' ')->title() }}</option>@endforeach</x-ui.select><x-ui.select wire:model="dataType" label="Data type" required><option value="">Select type</option>@foreach ($this->dataTypes as $type)<option value="{{ $type->value }}">{{ $type->value }}</option>@endforeach</x-ui.select>
                <x-ui.input wire:model="referenceVersion" label="Version" hint="Immutable input version, e.g. reference-v1." required />
                <details class="md:col-span-2 rounded-md border border-border bg-surface-muted p-4"><summary class="cursor-pointer text-sm font-semibold text-foreground">Provenance and approval context</summary><div class="mt-4 grid gap-4 md:grid-cols-2"><x-ui.textarea wire:model="lineage" label="Lineage statement" placeholder="Source document, extraction context, and transformation note" required /><x-ui.textarea wire:model="approvalContext" label="Approval context" placeholder="Why this source is eligible for this release context" required /></div></details>
                <div class="flex items-end justify-end gap-2 md:col-span-2"><x-ui.button type="button" wire:click="index" wire:loading.attr="disabled" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="createReference" variant="primary"><span wire:loading.remove wire:target="createReference">Create draft</span><span wire:loading wire:target="createReference">Creating draft...</span></x-ui.button></div>
            </form>
        </x-ui.panel>
    @elseif ($view === 'create-contract')
        <x-ui.panel title="Define indicator contract" description="Pin dependencies now; approval will verify their final status and version.">
            <form wire:submit="createContract" class="grid gap-4 md:grid-cols-2">
                <x-ui.select wire:model="code" label="Indicator code" required><option value="">Select indicator</option>@foreach ($this->candidates as $candidateCode => $candidate)<option value="{{ $candidateCode }}">{{ $candidateCode }} · {{ $candidate['title'] }}</option>@endforeach</x-ui.select><x-ui.input wire:model="version" label="Contract version" required />
                <x-ui.input wire:model="title" label="Title" placeholder="Current health expenditure as % of GDP" required class="md:col-span-2" /><x-ui.input wire:model="domain" label="Domain" required />
                <x-ui.select wire:model="unit" label="Unit" required><option value="">Select unit</option><option value="PERCENT">Percent</option><option value="CURRENCY">Currency</option><option value="USD_PER_CAPITA">USD per capita</option><option value="PER_1000">Per 1,000</option></x-ui.select><x-ui.select wire:model="period" label="Periodicity" required><option value="">Select periodicity</option>@foreach (IndicatorPeriodicity::cases() as $periodicity)<option value="{{ $periodicity->value }}">{{ str($periodicity->value)->replace('_', ' ')->title() }}</option>@endforeach</x-ui.select><x-ui.input wire:model="sourcePath" label="Source-of-record path" required />
                <x-ui.select wire:model.live="diseaseApplicability" label="Disease applicability"><option value="none">Not disease-scoped</option><option value="specific">Disease-specific</option></x-ui.select>
                <x-ui.select wire:model.live="geographyApplicability" label="Geography applicability"><option value="national_only">National only</option><option value="regional">Regional only</option><option value="national_and_regional">National and regional</option></x-ui.select>
                @if ($geographyApplicability !== 'national_only')<x-ui.select wire:model="geographyLevels" label="Regional geography levels" multiple required>@foreach (GeographyLevel::cases() as $level)@if ($level !== GeographyLevel::National)<option value="{{ $level->value }}">{{ str($level->value)->headline() }}</option>@endif @endforeach</x-ui.select><x-ui.select wire:model="geographyAggregation" label="Regional aggregation" required><option value="sum">Sum</option><option value="average">Average</option><option value="non_additive">Non-additive</option></x-ui.select>@endif
                @if ($diseaseApplicability === 'specific')<x-ui.select wire:model.live="diseaseClassificationVersion" label="Disease classification" required><option value="">Select verified classification</option>@foreach ($this->diseaseClassifications as $classification)<option value="{{ $classification->version }}">{{ $classification->version }} / {{ $classification->title }}</option>@endforeach</x-ui.select><x-ui.select wire:model="diseaseAggregation" label="Disease aggregation" required><option value="sum">Sum</option><option value="average">Average</option><option value="non_additive">Non-additive</option></x-ui.select><x-ui.select wire:model="diseaseScope" label="Disease codes" multiple required>@foreach ($this->diseaseCodes as $diseaseCode)<option value="{{ $diseaseCode->code }}">{{ $diseaseCode->code }} / {{ $diseaseCode->title }}</option>@endforeach</x-ui.select>@endif
                <x-ui.textarea wire:model="definition" label="Definition" required class="md:col-span-2" /><x-ui.textarea wire:model="numerator" label="Numerator" required /><x-ui.textarea wire:model="denominator" label="Denominator" required /><x-ui.textarea wire:model="calculationMethod" label="Calculation method" required class="md:col-span-2" /><x-ui.textarea wire:model="limitations" label="Limitations and evidence status" class="md:col-span-2" />
                <x-ui.select wire:model="selectedShaAccountIds" label="SHA account dependencies" multiple required>@foreach ($this->approvedAccounts as $account)<option value="{{ $account->id }}">{{ $account->period }} / {{ $account->version }} / {{ $account->account_id }}</option>@endforeach</x-ui.select>
                <x-ui.select wire:model="selectedReferenceInputId" label="Reference input dependency"><option value="">No reference selected</option>@foreach ($this->references as $input)<option value="{{ $input->id }}">{{ $input->series_key }} / {{ $input->version }} / {{ $input->status->value }}</option>@endforeach</x-ui.select>
                <x-ui.select wire:model="supersedesContractId" label="Supersedes version"><option value="">New indicator family</option>@foreach ($this->contracts as $prior)<option value="{{ $prior->id }}">{{ $prior->code }} / {{ $prior->version }}</option>@endforeach</x-ui.select>
                <div class="flex items-end justify-end gap-2 md:col-span-2"><x-ui.button type="button" wire:click="index" wire:loading.attr="disabled" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="createContract" variant="primary"><span wire:loading.remove wire:target="createContract">Create draft</span><span wire:loading wire:target="createContract">Creating draft...</span></x-ui.button></div>
            </form>
        </x-ui.panel>
    @elseif ($view === 'reference-inputs')
        <x-ui.panel title="Reference input registry" description="Approved inputs retain their vintage, checksum, lineage, and approval context."><x-data.table><table class="min-w-full text-left text-sm"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Series</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Period</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Value</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Action</th></tr></thead><tbody class="divide-y divide-border">@forelse ($this->references as $input)<tr><td class="px-5 py-4"><p class="font-medium text-foreground">{{ $input->label }}</p><p class="text-xs text-muted">{{ $input->source_name }} / {{ $input->version }}</p></td><td class="px-5 py-4 text-muted">{{ $input->period }}</td><td class="px-5 py-4 text-foreground">{{ Number::format((float) $input->value, precision: config('health_financing.display.currency_decimal_places', 2)) }} {{ $input->unit }}</td><td class="px-5 py-4"><x-ui.badge :variant="$input->status->value === 'APPROVED' ? 'success' : ($input->status->value === 'REVIEW' ? 'warning' : 'neutral')">{{ $input->status->value }}</x-ui.badge></td><td class="whitespace-nowrap px-5 py-4 text-right">@if ($input->status->value === 'DRAFT')<x-ui.button wire:click="submitReference({{ $input->id }})" wire:loading.attr="disabled" variant="secondary" size="compact">Submit</x-ui.button>@elseif ($input->status->value === 'REVIEW')<x-ui.button wire:click="approveReference({{ $input->id }})" wire:loading.attr="disabled" variant="primary" size="compact">Approve</x-ui.button>@endif</td></tr>@empty<x-data.empty-row :colspan="5" title="No reference inputs registered" description="Register an approved reference input before calculating dependent indicators." icon="indicators" />@endforelse</tbody></table></x-data.table></x-ui.panel>
    @else
        <x-ui.panel title="Indicator contract registry" description="Review versioned definitions and their pinned dependencies. Only approved versions can produce derived indicators.">
            <div class="-mx-5 mb-5 border-b border-border px-5 sm:-mx-6 sm:px-6">
                <x-ui.tabs aria-label="Indicator contract status tabs">
                    <x-ui.tab :href="route('workspace.analytics.indicators.view', ['indicatorView' => 'contracts', 'status' => 'all'])" wire:navigate :active="$this->statusFilter === 'all'">All <span class="text-xs font-normal text-muted">({{ $this->statusCounts['all'] }})</span></x-ui.tab>
                    @foreach (IndicatorContractStatus::cases() as $status)
                        <x-ui.tab :href="route('workspace.analytics.indicators.view', ['indicatorView' => 'contracts', 'status' => $status->value])" wire:navigate :active="$this->statusFilter === $status->value">{{ str($status->value)->lower()->headline() }} <span class="text-xs font-normal text-muted">({{ $this->statusCounts[$status->value] }})</span></x-ui.tab>
                    @endforeach
                </x-ui.tabs>
            </div>
            <x-data.table><table class="min-w-full text-left text-sm"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Indicator</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Definition</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Dependencies</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Action</th></tr></thead><tbody class="divide-y divide-border">@forelse ($this->contracts as $contract)<tr><td class="px-5 py-4"><p class="font-medium text-foreground">{{ $contract->title }}</p><p class="font-mono text-xs text-muted">{{ $contract->code }} / {{ $contract->version }}</p></td><td class="max-w-sm px-3 py-3 text-muted">{{ $contract->definition }}</td><td class="px-5 py-4 text-muted">{{ $contract->dependencies->count() }} pinned</td><td class="px-5 py-4"><x-ui.badge :variant="$contract->status->value === 'APPROVED' ? 'success' : ($contract->status->value === 'REVIEW' ? 'warning' : 'neutral')">{{ $contract->status->value }}</x-ui.badge></td><td class="whitespace-nowrap px-5 py-4 text-right">@if ($contract->status->value === 'DRAFT')<x-ui.button wire:click="submitContract({{ $contract->id }})" wire:loading.attr="disabled" variant="secondary" size="compact">Submit</x-ui.button>@elseif ($contract->status->value === 'REVIEW')<x-ui.button wire:click="approveContract({{ $contract->id }})" wire:loading.attr="disabled" variant="primary" size="compact">Approve</x-ui.button>@elseif ($contract->status->value === 'APPROVED')<x-ui.button wire:click="retireContract({{ $contract->id }})" wire:confirm="Retire this indicator contract? Approved results will retain their existing contract version." wire:loading.attr="disabled" variant="secondary" size="compact">Retire</x-ui.button>@endif</td></tr>@empty<x-data.empty-row :colspan="5" title="No indicator contracts match this filter" description="Broaden the contract status filter to see other indicator definitions." icon="indicators" />@endforelse</tbody></table></x-data.table></x-ui.panel>
    @endif
</div>
