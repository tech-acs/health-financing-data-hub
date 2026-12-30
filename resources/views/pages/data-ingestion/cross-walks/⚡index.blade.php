<?php

declare(strict_types=1);

use App\Enums\SourceMappingRuleStatus;
use App\Enums\SourceRowStatus;
use App\Enums\ExpenditureType;
use App\Models\CanonicalShaFact;
use App\Models\AccountingRound;
use App\Http\Middleware\PersistAccountingRound;
use App\Models\IchaClassification;
use App\Models\IchaCode;
use App\Models\SourceMappingRule;
use App\Models\SourceRow;
use App\Models\StagedSource;
use App\Services\CrossWalkService;
use App\Services\CrossWalkAccumulatorService;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

new class extends Component
{
    public string $view = 'mapping-workspace';

    #[Url(as: 'status', except: 'DRAFT')]
    public string $ruleStatusFilter = 'DRAFT';

    #[Url(as: 'tab', except: 'mapped')]
    public string $mappingsTab = 'mapped';

    public string $sourceSystem = '';

    public string $sourceLabel = '';

    public string $sourceCode = '';

    public string $sourceClassification = '';

    public string $sourceClassificationVersion = '';

    public string $ichaDimensionKey = '';

    public string $ichaDimensionValue = '';

    /** @var array<string, string> */
    public array $ichaDimensions = [];

    /** @var array<string, string> */
    public array $ichaClassificationVersions = [];

    public string $expenditureType = 'CURRENT';

    public ?int $stagedSourceId = null;

    public int $currentItemIndex = 0;

    public string $splitRatio = '1';

    public string $splitBasis = '';

    public ?string $effectiveFrom = null;

    public ?string $effectiveUntil = null;

    public ?string $message = null;

    public ?string $allocationError = null;

    public ?int $selectedRowId = null;

    public ?int $selectedRuleId = null;

    public ?int $editingRuleId = null;

    public string $ruleSearch = '';

    private CrossWalkService $crossWalkService;

    private CrossWalkAccumulatorService $accumulatorService;

    public function mount(): void
    {
        $this->initializeClassificationVersions();

        if (request()->routeIs('workspace.sources.crosswalks.create')) {
            $this->view = 'create';

            return;
        }
        $requestedView = (string) (request()->route('crosswalkView') ?? request()->query('view', 'mapping-workspace'));
        $this->view = in_array($requestedView, ['mapping-workspace', 'rules', 'mapping-history'], true) ? $requestedView : 'mapping-workspace';
    }

    public function boot(CrossWalkService $crossWalkService, CrossWalkAccumulatorService $accumulatorService): void
    {
        $this->crossWalkService = $crossWalkService;
        $this->accumulatorService = $accumulatorService;
    }

    public function create(): void
    {
        $this->authorize('create', SourceMappingRule::class);
        $this->view = 'create';
        $this->message = null;
    }

    public function index(): void
    {
        $this->resetForm();
        $this->view = 'mapping-workspace';
    }

    public function saveAllocation(): void
    {
        $source = $this->selectedStagedSource();
        $item = $this->currentAccumulatorItem();
        $remaining = (float) ($item['remaining'] ?? 0);

        if ($source === null || $item === null) {
            $this->allocationError = 'Select a staged dataset and source line first.';
            $this->addError('stagedSourceId', $this->allocationError);

            return;
        }

        if ((float) $this->splitRatio > $remaining + 0.00001) {
            $this->allocationError = 'The split ratio exceeds the remaining allocation for this source line.';
            $this->addError('splitRatio', $this->allocationError);

            return;
        }

        try {
            $this->crossWalkService->createRule(auth()->user(), [
                'data_source_id' => $source->data_source_id,
                'source_system' => (string) ($source->dataSource?->code ?? $source->submission?->source_system),
                'source_label' => $item['source_label'],
                'source_code' => $item['source_code'],
                'source_classification' => $this->sourceClassification,
                'source_classification_version' => $this->sourceClassificationVersion,
                'icha_dimensions' => collect($this->ichaDimensions)->filter()->all() ?: [$this->ichaDimensionKey => $this->ichaDimensionValue],
                'icha_classification_versions' => $this->ichaClassificationVersions,
                'expenditure_type' => $this->expenditureType,
                'split_ratio' => $this->splitRatio,
                'split_basis' => $this->splitBasis,
                'effective_from' => $this->effectiveFrom,
                'effective_until' => $this->effectiveUntil,
                'data_period' => $item['period'],
            ]);
        } catch (ValidationException $exception) {
            $messages = [];
            foreach ($exception->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->addError($field, $message);
                }
            }
            $this->allocationError = collect($exception->errors())->flatten()->implode(' ');
            $this->message = null;

            return;
        }
        unset($this->accumulator);
        $this->message = 'Draft allocation saved.';
        $this->resetAllocationFields();

        $this->advanceToNextIncomplete($source);
    }

    public function updatedStagedSourceId(): void
    {
        $this->currentItemIndex = 0;
        $this->resetAllocationFields();
    }

    public function previousItem(): void
    {
        $this->currentItemIndex = max(0, $this->currentItemIndex - 1);
        $this->resetAllocationFields();
    }

    public function nextItem(): void
    {
        $this->currentItemIndex = min($this->queueTotal() - 1, $this->currentItemIndex + 1);
        $this->resetAllocationFields();
    }

    public function skipItem(): void
    {
        $this->advanceToNextIncomplete();
        $this->resetAllocationFields();
    }

    public function updatedIchaDimensionKey(): void
    {
        $this->ichaDimensionValue = '';
    }

    public function updatedIchaDimensions(): void
    {
        $this->resetValidation('ichaDimensions');
    }

    public function updatedIchaClassificationVersions(mixed $value, string $dimension): void
    {
        unset($this->ichaDimensions[$dimension]);
        $this->resetValidation(['ichaDimensions.'.$dimension, 'ichaClassificationVersions.'.$dimension]);
    }

    public function updatedSourceSystem(): void
    {
        $this->sourceLabel = '';
        $this->sourceCode = '';
    }

    public function updatedSourceLabel(): void
    {
        $this->sourceCode = '';
    }

    public function approveRule(int $ruleId): void
    {
        $rule = SourceMappingRule::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($ruleId);
        $this->crossWalkService->approveRule($rule, auth()->user());
        $this->message = 'Cross-walk rule approved.';
    }

    public function editRule(int $ruleId): void
    {
        $rule = SourceMappingRule::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($ruleId);
        $this->authorize('update', $rule);
        abort_unless($rule->getRawOriginal('status') === SourceMappingRuleStatus::Draft->value, 422, 'Only draft mapping rules can be edited.');

        $this->editingRuleId = $rule->id;
        $this->ichaDimensions = $rule->icha_dimensions ?? [];
        $this->ichaClassificationVersions = $rule->icha_classification_versions ?? [];
        $this->sourceClassification = (string) ($rule->source_classification ?? '');
        $this->sourceClassificationVersion = (string) ($rule->source_classification_version ?? '');
        $this->expenditureType = $rule->expenditure_type->value;
        $this->splitRatio = (string) $rule->split_ratio;
        $this->splitBasis = (string) ($rule->split_basis ?? '');
        $this->effectiveFrom = $rule->effective_from?->toDateString();
        $this->effectiveUntil = $rule->effective_until?->toDateString();
        $this->message = null;
        $this->resetValidation();
    }

    public function saveRule(): void
    {
        $rule = SourceMappingRule::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($this->editingRuleId);

        $this->crossWalkService->updateDraftRule($rule, auth()->user(), [
            'icha_dimensions' => $this->ichaDimensions,
            'icha_classification_versions' => $this->ichaClassificationVersions,
            'source_classification' => $this->sourceClassification,
            'source_classification_version' => $this->sourceClassificationVersion,
            'expenditure_type' => $this->expenditureType,
            'split_ratio' => $this->splitRatio,
            'split_basis' => $this->splitBasis,
            'effective_from' => $this->effectiveFrom,
            'effective_until' => $this->effectiveUntil,
        ]);

        $this->editingRuleId = null;
        $this->resetValidation();
        $this->message = 'Draft cross-walk rule updated.';
    }

    public function cancelEditRule(): void
    {
        $this->editingRuleId = null;
        $this->resetValidation();
    }

    public function retireRule(int $ruleId): void
    {
        $rule = SourceMappingRule::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($ruleId);
        $this->crossWalkService->retireRule($rule, auth()->user());
        $this->message = 'Cross-walk rule retired.';
    }

    public function mapRow(int $rowId, int $ruleId): void
    {
        $row = SourceRow::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($rowId);
        $rule = SourceMappingRule::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($ruleId);
        $round = AccountingRound::query()->where('status', 'OPEN')->findOrFail((int) session(PersistAccountingRound::SESSION_KEY));
        $fact = $this->crossWalkService->mapRow($row, $rule, auth()->user(), $round);
        $this->message = $fact === null ? 'Row remains in the review queue as unmatched.' : 'Canonical SHA fact created with preserved lineage.';
    }

    public function selectRow(int $rowId): void
    {
        $row = SourceRow::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($rowId);

        if ($row->status === SourceRowStatus::Mapped) {
            throw ValidationException::withMessages(['selectedRowId' => 'Mapped rows cannot be selected for a new mapping.']);
        }

        $this->selectedRowId = $row->id;
        $this->selectedRuleId = null;
        $this->resetValidation();
    }

    public function selectRule(int $ruleId): void
    {
        $rule = SourceMappingRule::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($ruleId);

        if ($rule->status !== SourceMappingRuleStatus::Approved) {
            throw ValidationException::withMessages(['selectedRuleId' => 'Only approved mapping rules can be selected.']);
        }

        $this->selectedRuleId = $rule->id;
        $this->resetValidation();
    }

    public function mapSelectedRow(): void
    {
        if ($this->selectedRowId === null) {
            throw ValidationException::withMessages(['selectedRowId' => 'Select an unmatched source row first.']);
        }

        if ($this->selectedRuleId === null) {
            throw ValidationException::withMessages(['selectedRuleId' => 'Select an approved mapping rule first.']);
        }

        $this->mapRow($this->selectedRowId, $this->selectedRuleId);
        $this->selectedRowId = null;
        $this->selectedRuleId = null;
    }

    #[Computed]
    public function rules()
    {
        return SourceMappingRule::query()
            ->with(['dataSource.provider'])
            ->withCount('canonicalFacts')
            ->where('country_code', config('health_financing.instance.country_code'))
            ->latest()
            ->limit(100)
            ->get();
    }

    #[Computed]
    public function approvedRules()
    {
        return SourceMappingRule::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', SourceMappingRuleStatus::Approved)
            ->with('dataSource.provider')
            ->when(trim($this->ruleSearch) !== '', function ($query): void {
                $search = '%'.trim($this->ruleSearch).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('source_system', 'like', $search)
                        ->orWhere('source_label', 'like', $search)
                        ->orWhere('source_code', 'like', $search);
                });
            })
            ->latest()
            ->limit(50)
            ->get();
    }

    #[Computed]
    public function rows()
    {
        return SourceRow::query()
            ->with(['stagedSource.submission', 'stagedSource.dataSource.provider', 'mappingRule.dataSource'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->latest()
            ->limit(100)
            ->get();
    }

    #[Computed]
    public function facts()
    {
        return CanonicalShaFact::query()
            ->with(['mappingRule.dataSource', 'sourceRow.stagedSource.submission', 'sourceRow.stagedSource.dataSource.provider'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->latest()
            ->limit(100)
            ->get();
    }

    #[Computed]
    public function stagedSources()
    {
        return StagedSource::query()
            ->with(['submission', 'dataSource.provider'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->latest('staged_at')
            ->limit(100)
            ->get();
    }

    #[Computed]
    public function mappingDatasets()
    {
        return $this->accumulatorService->datasets();
    }

    #[Computed]
    public function accumulator(): array
    {
        $source = $this->selectedStagedSource();

        if ($source === null) {
            return ['source' => null, 'items' => collect(), 'configured' => 0, 'total' => 0];
        }

        return $this->accumulatorService->snapshot($source);
    }

    #[Computed]
    public function sourceSystems(): array
    {
        return $this->stagedSources
            ->map(fn (StagedSource $source): ?string => $source->submission?->source_system)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    #[Computed]
    public function sourceLabels(): array
    {
        if ($this->sourceSystem === '') {
            return [];
        }

        return SourceRow::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->whereHas('stagedSource.submission', fn ($query) => $query->where('source_system', $this->sourceSystem))
            ->whereNotNull('source_label')
            ->distinct()
            ->orderBy('source_label')
            ->pluck('source_label')
            ->all();
    }

    #[Computed]
    public function sourceCodes(): array
    {
        if ($this->sourceSystem === '' || $this->sourceLabel === '') {
            return [];
        }

        return SourceRow::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('source_label', $this->sourceLabel)
            ->whereHas('stagedSource.submission', fn ($query) => $query->where('source_system', $this->sourceSystem))
            ->whereNotNull('source_code')
            ->distinct()
            ->orderBy('source_code')
            ->pluck('source_code')
            ->all();
    }

    #[Computed]
    public function statuses(): array
    {
        return SourceMappingRuleStatus::cases();
    }

    #[Computed]
    public function rowStatuses(): array
    {
        return SourceRowStatus::cases();
    }

    #[Computed]
    public function summary(): array
    {
        return [
            'draft_rules' => SourceMappingRule::query()->where('country_code', config('health_financing.instance.country_code'))->where('status', SourceMappingRuleStatus::Draft)->count(),
            'approved_rules' => SourceMappingRule::query()->where('country_code', config('health_financing.instance.country_code'))->where('status', SourceMappingRuleStatus::Approved)->count(),
            'retired_rules' => SourceMappingRule::query()->where('country_code', config('health_financing.instance.country_code'))->where('status', SourceMappingRuleStatus::Retired)->count(),
            'review_rows' => SourceRow::query()->where('country_code', config('health_financing.instance.country_code'))->whereIn('status', [SourceRowStatus::Unmapped, SourceRowStatus::Review])->count(),
            'canonical_facts' => CanonicalShaFact::query()->where('country_code', config('health_financing.instance.country_code'))->count(),
        ];
    }

    #[Computed]
    public function ichaClassifications()
    {
        return IchaClassification::query()
            ->where('verification_status', 'VERIFIED')
            ->orderBy('sort_order')
            ->orderBy('dimension')
            ->get()
            ->unique('dimension')
            ->values();
    }

    #[Computed]
    public function ichaClassificationOptions()
    {
        return IchaClassification::query()
            ->where('verification_status', 'VERIFIED')
            ->orderBy('sort_order')
            ->orderBy('version')
            ->get()
            ->groupBy('dimension');
    }

    #[Computed]
    public function ichaCodes()
    {
        return IchaCode::query()
            ->whereHas('classification', fn ($query) => $query->where('dimension', $this->ichaDimensionKey)->where('version', $this->ichaClassificationVersions[$this->ichaDimensionKey] ?? null)->where('verification_status', 'VERIFIED'))
            ->select(['code', 'title', 'level', 'parent_code'])
            ->orderBy('code')
            ->get();
    }

    #[Computed]
    public function ichaCodesByDimension(): array
    {
        return $this->ichaClassifications->pluck('dimension')->mapWithKeys(fn (string $dimension): array => [
            $dimension => IchaCode::query()
                ->whereHas('classification', fn ($query) => $query->where('dimension', $dimension)->where('version', $this->ichaClassificationVersions[$dimension] ?? null)->where('verification_status', 'VERIFIED'))
                ->select(['code', 'title'])
                ->orderBy('code')
                ->get(),
        ])->all();
    }

    #[Computed]
    public function ichaCodeTitles(): array
    {
        return IchaCode::query()
            ->whereHas('classification', fn ($query) => $query->where('verification_status', 'VERIFIED'))
            ->pluck('title', 'code')
            ->all();
    }












    public function render(): mixed
    {
        $this->authorize('viewAny', SourceMappingRule::class);

        return $this->view();
    }

    private function resetForm(): void
    {
        $this->reset('sourceSystem', 'sourceLabel', 'sourceCode', 'sourceClassification', 'sourceClassificationVersion', 'ichaDimensionKey', 'ichaDimensionValue', 'ichaDimensions', 'ichaClassificationVersions', 'expenditureType', 'splitRatio', 'splitBasis', 'effectiveFrom', 'effectiveUntil', 'selectedRowId', 'selectedRuleId', 'editingRuleId', 'ruleSearch', 'stagedSourceId', 'currentItemIndex');
        $this->initializeClassificationVersions();
        $this->expenditureType = ExpenditureType::Current->value;
        $this->splitRatio = '1';
        $this->allocationError = null;
    }

    private function selectedStagedSource(): ?StagedSource
    {
        if ($this->stagedSourceId === null) {
            return null;
        }

        return StagedSource::query()
            ->with('submission')
            ->where('country_code', config('health_financing.instance.country_code'))
            ->whereHas('rows')
            ->find($this->stagedSourceId);
    }

    /** @return array<string, mixed>|null */
    private function currentAccumulatorItem(): ?array
    {
        $items = $this->accumulator['items'];

        return $items->get($this->currentItemIndex);
    }

    private function queueTotal(): int
    {
        return (int) $this->accumulator['total'];
    }

    private function advanceToNextIncomplete(?StagedSource $source = null): void
    {
        $source ??= $this->selectedStagedSource();
        $items = $source === null ? collect() : $this->accumulatorService->snapshot($source)['items'];
        $nextIndex = $items->search(fn (array $item): bool => $item['state'] !== 'configured');

        if ($nextIndex !== false) {
            $this->currentItemIndex = (int) $nextIndex;
        }
    }

    private function resetAllocationFields(): void
    {
        $this->ichaDimensionKey = '';
        $this->ichaDimensionValue = '';
        $this->ichaDimensions = [];
        $this->sourceClassification = '';
        $this->sourceClassificationVersion = '';
        $this->splitRatio = '1';
        $this->splitBasis = '';
        $this->effectiveFrom = null;
        $this->effectiveUntil = null;
        $this->allocationError = null;
        $this->resetValidation();
    }

    private function initializeClassificationVersions(): void
    {
        $this->ichaClassificationVersions = IchaClassification::query()
            ->where('verification_status', 'VERIFIED')
            ->orderBy('sort_order')
            ->get()
            ->groupBy('dimension')
            ->filter(fn ($classifications): bool => $classifications->count() === 1)
            ->map(fn ($classifications): string => $classifications->first()->version)
            ->all();
    }

    private function formatDimensions(array $dimensions): string
    {
        return collect($dimensions)
            ->map(function (mixed $code): string {
                $code = (string) $code;
                $title = $this->ichaCodeTitles[$code] ?? null;

                return $title ? $code.' · '.$title : $code;
            })
            ->implode('; ');
    }
};
?>

<div class="space-y-6">
    @php
        $breadcrumbLabels = ['mapping-workspace' => 'Dataset mapping', 'rules' => 'Cross-walk rules', 'mapping-history' => 'Mapping history', 'create' => 'Dataset mapping'];
    @endphp
    <x-layout.breadcrumbs :items="[['label' => 'Health Accounts Engine'], ['label' => 'ICHA cross-walks'], ['label' => $breadcrumbLabels[$view] ?? 'Dataset mapping']]" />
    @if ($view === 'create')
        @php
            $snapshot = $this->accumulator;
            $currentItem = $snapshot['items']->get($currentItemIndex);
            $progress = $snapshot['total'] > 0 ? round(($snapshot['configured'] / $snapshot['total']) * 100) : 0;
            $stateLabels = ['remaining' => 'Not configured', 'partial' => 'Partial allocation', 'configured' => 'Configured', 'conflict' => 'Over allocated'];
            $stateVariants = ['remaining' => 'neutral', 'partial' => 'warning', 'configured' => 'success', 'conflict' => 'danger'];
            $currencyPlaces = app(\App\Services\DisplaySettings::class)->currencyDecimalPlaces();
            $decimalPlaces = config('health_financing.display.decimal_places', 3);
        @endphp
        <x-layout.page-header eyebrow="Health Accounts Engine" title="Map a staged dataset" description="Work through each source line and allocate it to verified ICHA categories."><x-slot name="actions"><x-ui.button :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'rules'])" wire:navigate variant="secondary"><x-ui.icon name="arrow-left" size="4" /> Rules workspace</x-ui.button></x-slot></x-layout.page-header>

        <x-ui.panel title="Choose a staged dataset" description="Progress is tracked against one immutable dataset. Existing draft and approved rules are included when they apply to its reporting period.">
            <x-ui.select id="accumulator-source" label="Staged dataset" wire:model.live="stagedSourceId">
                <option value="">Select a staged dataset</option>
                @foreach ($this->mappingDatasets as $dataset)
                        <option value="{{ $dataset->id }}">{{ $dataset->displayLabel() }} · {{ $dataset->submission?->period }} · {{ str($dataset->submission?->geography ?? '')->headline() }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.panel>

        @if ($message)<x-ui.alert variant="info" title="Mapping accumulator">{{ $message }}</x-ui.alert>@endif

        @if ($snapshot['total'] === 0)
            <x-ui.empty-state title="Choose a dataset to begin" description="Select a staged dataset above to build its source-line mapping queue." icon="crosswalks" />
        @else
            <section aria-labelledby="mapping-progress-title" class="rounded-panel border border-border bg-surface p-5 sm:p-6">
                <div class="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-widest text-primary">Mapping accumulator</p>
                        <h2 id="mapping-progress-title" class="mt-2 text-xl font-semibold tracking-tight text-foreground">{{ $snapshot['configured'] }} of {{ $snapshot['total'] }} source lines configured</h2>
                    </div>
                    <div class="flex items-center gap-2 text-sm text-muted">
                        <span>{{ $progress }}% complete</span>
                        <span aria-hidden="true">·</span>
                        <span>{{ $snapshot['source']->dataSource?->name ?? 'Unlinked source system' }} · {{ $snapshot['source']->submission?->period }}</span>
                    </div>
                </div>
                <div class="mt-4 h-2 overflow-hidden rounded-full bg-surface-muted" role="progressbar" aria-label="Mapping progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress }}">
                    <div class="h-full rounded-full bg-primary transition-all duration-300" style="width: {{ $progress }}%"></div>
                </div>
                <div class="mt-4 flex flex-wrap gap-2">
                    <x-ui.badge variant="success">{{ $snapshot['items']->where('state', 'configured')->count() }} configured</x-ui.badge>
                    <x-ui.badge variant="warning">{{ $snapshot['items']->where('state', 'partial')->count() }} partial</x-ui.badge>
                    <x-ui.badge variant="danger">{{ $snapshot['items']->where('state', 'conflict')->count() }} conflicts</x-ui.badge>
                    <x-ui.badge variant="neutral">{{ $snapshot['items']->where('state', 'remaining')->count() }} remaining</x-ui.badge>
                </div>
            </section>

            @if ($snapshot['configured'] === $snapshot['total'])
                <x-ui.alert variant="success" title="Dataset mapping configured">Every source line has a complete draft or approved allocation. Review and approve the resulting rules in the Rules workspace.</x-ui.alert>
            @elseif ($currentItem)
                <div class="grid gap-5 xl:grid-cols-[minmax(0,1fr)_20rem]">
                    <div class="order-last space-y-5 xl:order-first">
                        @if ($allocationError)<x-ui.alert variant="danger" title="Allocation not saved">{{ $allocationError }}</x-ui.alert>@endif
                        <section aria-labelledby="source-line-title" class="rounded-panel border border-border bg-surface">
                            <div class="border-b border-border px-5 py-4 sm:px-6">
                                <div class="flex flex-wrap items-start justify-between gap-4">
                                    <div>
                                        <p class="text-xs font-bold uppercase tracking-widest text-primary">Source line {{ $currentItemIndex + 1 }} of {{ $snapshot['total'] }}</p>
                                        <h2 id="source-line-title" class="mt-2 text-xl font-semibold tracking-tight text-foreground">{{ $currentItem['source_label'] }}</h2>
                                        <div class="mt-2 flex flex-wrap items-center gap-2 text-sm text-muted">
                                            @if ($currentItem['source_code'])<span class="rounded bg-surface-muted px-2 py-1 font-mono text-xs text-foreground">{{ $currentItem['source_code'] }}</span>@endif
                                            <span>{{ $currentItem['concept'] }}</span>
                                            <span aria-hidden="true">·</span>
                                            <span>{{ $currentItem['row_count'] }} source row(s)</span>
                                        </div>
                                    </div>
                                    <x-ui.badge :variant="$stateVariants[$currentItem['state']]">{{ $stateLabels[$currentItem['state']] }}</x-ui.badge>
                                </div>
                            </div>
                            <div class="grid gap-4 px-5 py-4 sm:grid-cols-3 sm:px-6">
                                <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Source system</p><p class="mt-1 text-sm font-semibold text-foreground">{{ $snapshot['source']->dataSource?->name ?? 'Unlinked source system' }}</p><p class="mt-1 text-xs text-muted">{{ $snapshot['source']->dataSource?->code ?? $snapshot['source']->submission?->source_system }}</p></div>
                                <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Reporting period</p><p class="mt-1 text-sm font-semibold text-foreground">{{ $currentItem['period'] }}</p></div>
                                <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Value</p><p class="mt-1 text-sm font-semibold text-foreground">{{ Number::format($currentItem['value'], precision: $currencyPlaces) }} {{ $currentItem['unit'] }}</p></div>
                            </div>
                        </section>

                        <section aria-labelledby="allocation-title" class="rounded-panel border border-border bg-surface">
                            <div class="border-b border-border px-5 py-4 sm:px-6">
                                <div class="flex items-center justify-between gap-4">
                                    <div><h2 id="allocation-title" class="text-base font-semibold text-foreground">ICHA allocation</h2><p class="mt-1 text-sm text-muted">Add one target allocation at a time. The total must reach 1.000.</p></div>
                                    <div class="text-right"><p class="text-xs font-semibold uppercase tracking-wider text-muted">Remaining</p><p class="mt-1 text-lg font-semibold text-foreground">{{ Number::format($currentItem['remaining'], precision: $decimalPlaces) }}</p></div>
                                </div>
                            </div>
                            @if ($currentItem['rules']->isNotEmpty())
                                <div class="border-b border-border bg-surface-muted/40 px-5 py-4 sm:px-6">
                                    <p class="text-xs font-semibold uppercase tracking-wider text-muted">Existing allocations</p>
                                    <div class="mt-3 space-y-2">
                                        @foreach ($currentItem['rules'] as $rule)
                                            <div class="flex flex-wrap items-start justify-between gap-3 rounded-md border border-border bg-surface px-3 py-3">
                                                <div><p class="text-sm font-semibold text-foreground">{{ $this->formatDimensions($rule->icha_dimensions) }}</p><p class="mt-1 text-xs text-muted">{{ $rule->split_basis ?: 'No split basis recorded.' }}</p></div>
                                                <div class="text-right"><p class="font-mono text-sm font-semibold text-foreground">{{ Number::format((float) $rule->split_ratio, precision: $decimalPlaces) }}</p><p class="mt-1 text-xs uppercase tracking-wider {{ $rule->status === SourceMappingRuleStatus::Approved ? 'text-success' : 'text-warning' }}">{{ strtolower($rule->status->value) }}</p></div>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                            @if ($currentItem['validation_messages']->isNotEmpty())
                                <x-ui.alert variant="danger" title="Existing allocation needs date correction">
                                    <ul class="list-disc space-y-1 pl-5">@foreach ($currentItem['validation_messages'] as $validationMessage)<li>{{ $validationMessage }}</li>@endforeach</ul>
                                </x-ui.alert>
                            @endif
                            <form wire:submit="saveAllocation" class="space-y-5 p-5 sm:p-6">
                                <div class="grid gap-4 md:grid-cols-3">
                                    <x-ui.select label="Expenditure type" wire:model="expenditureType" required>
                                        @foreach (ExpenditureType::cases() as $type)
                                            <option value="{{ $type->value }}">{{ str($type->value)->lower()->headline() }}</option>
                                        @endforeach
                                    </x-ui.select>
                                    @foreach ($this->ichaClassifications as $classification)
                                        @php
                                            $dimension = $classification->dimension;
                                            $classificationOptions = $this->ichaClassificationOptions[$dimension];
                                        @endphp
                                        <div wire:key="accumulator-icha-{{ $currentItemIndex }}-{{ $dimension }}" class="space-y-3">
                                            @if ($classificationOptions->count() > 1)
                                                <x-ui.select label="{{ $dimension }} classification version" wire:model.live="ichaClassificationVersions.{{ $dimension }}">
                                                    <option value="">Select version</option>
                                                    @foreach ($classificationOptions as $classificationOption)
                                                        <option value="{{ $classificationOption->version }}">{{ $classificationOption->title }} · {{ $classificationOption->version }}</option>
                                                    @endforeach
                                                </x-ui.select>
                                            @endif
                                            <x-ui.select label="{{ $dimension }}: {{ $classification->title }}" wire:model="ichaDimensions.{{ $dimension }}" :disabled="blank($ichaClassificationVersions[$dimension] ?? null)">
                                                <option value="">Select code</option>
                                                @foreach ($this->ichaCodesByDimension[$dimension] as $code)
                                                    <option value="{{ $code->code }}">{{ $code->code }} · {{ $code->title }}</option>
                                                @endforeach
                                            </x-ui.select>
                                        </div>
                                    @endforeach
                                </div>
                                @if (array_key_exists('DIS', array_filter($ichaDimensions)))
                                    <div class="grid gap-4 md:grid-cols-2">
                                        <x-ui.input label="Source disease classification" hint="For example, ICD-10 or a governed local disease vocabulary." wire:model="sourceClassification" required />
                                        <x-ui.input label="Source classification version" wire:model="sourceClassificationVersion" required />
                                    </div>
                                @endif
                                <div class="grid gap-4 md:grid-cols-3">
                                    <x-ui.input label="Split ratio" hint="Share of this source line assigned to the selected category." type="number" min="0.0001" max="{{ $currentItem['remaining'] }}" step="0.0001" wire:model="splitRatio" required />
                                    <x-ui.input label="Effective from" hint="Optional. Leave blank to apply this mapping to all periods." type="date" wire:model="effectiveFrom" />
                                    <x-ui.input label="Effective until" type="date" wire:model="effectiveUntil" />
                                </div>
                                <x-ui.textarea label="Split basis" hint="Documented justification for the split ratio." wire:model="splitBasis" required />
                                <div class="rounded-md border border-warning/30 bg-warning/5 p-4">
                                    <p class="text-sm font-semibold text-foreground">Outside SHA boundary?</p>
                                    <p class="mt-1 text-xs text-muted">Use this only when the source line is valid but does not belong in the SHA healthcare boundary. The exclusion remains pending until approved.</p>
                                    <div class="mt-4 space-y-4">
                                        <x-ui.textarea label="Exclusion rationale" wire:model="exclusionRationale" />
                                        <x-ui.input label="Evidence reference" wire:model="exclusionEvidenceReference" />
                                        <x-ui.button type="button" variant="quiet" wire:click="excludeCurrentItem" wire:loading.attr="disabled" wire:target="excludeCurrentItem">Submit boundary exclusion</x-ui.button>
                                    </div>
                                </div>
                                <div class="flex flex-col-reverse justify-between gap-3 border-t border-border pt-5 sm:flex-row sm:items-center">
                                    <div class="flex items-center gap-2">
                                        <x-ui.button type="button" variant="quiet" wire:click="previousItem" :disabled="$currentItemIndex === 0"><x-ui.icon name="arrow-right" size="4" class="rotate-180" /> Previous</x-ui.button>
                                        <x-ui.button type="button" variant="quiet" wire:click="skipItem" :disabled="$currentItemIndex >= $snapshot['total'] - 1">Skip for now</x-ui.button>
                                    </div>
                                    <x-ui.button class="flex-none whitespace-nowrap" type="submit" wire:loading.attr="disabled" wire:target="saveAllocation" :disabled="$currentItem['state'] === 'configured' || $currentItem['state'] === 'conflict'"><span wire:loading.remove wire:target="saveAllocation" class="inline-flex shrink-0 items-center gap-2 whitespace-nowrap">Save allocation <x-ui.icon name="arrow-right" size="4" class="shrink-0" /></span><span wire:loading wire:target="saveAllocation" class="inline-flex shrink-0 items-center whitespace-nowrap">Saving...</span></x-ui.button>
                                </div>
                            </form>
                        </section>
                    </div>

                    <aside aria-labelledby="queue-title" class="order-first rounded-panel border border-border bg-surface xl:order-last xl:sticky xl:top-6 xl:self-start">
                        <div class="border-b border-border px-5 py-4"><h2 id="queue-title" class="text-base font-semibold text-foreground">Source lines</h2><p class="mt-1 text-sm text-muted">Select a line to review its allocation.</p></div>
                        <div class="max-h-[34rem] divide-y divide-border overflow-y-auto">
                            @foreach ($snapshot['items'] as $index => $item)
                                <button type="button" wire:key="accumulator-item-{{ $index }}" wire:click="$set('currentItemIndex', {{ $index }})" class="flex w-full items-start justify-between gap-3 px-5 py-3 text-left transition hover:bg-surface-muted focus:outline-none focus:ring-2 focus:ring-inset focus:ring-primary {{ $index === $currentItemIndex ? 'bg-primary-soft' : '' }}">
                                    <span class="min-w-0"><span class="block truncate text-sm font-semibold text-foreground">{{ $item['source_label'] }}</span><span class="mt-1 block truncate font-mono text-xs text-muted">{{ $item['source_code'] ?? 'All codes' }}</span></span>
                                    <span class="shrink-0 text-right"><span class="block text-xs font-semibold {{ $item['state'] === 'configured' ? 'text-success' : ($item['state'] === 'conflict' ? 'text-danger' : 'text-muted') }}">{{ Number::format($item['allocated'], precision: $decimalPlaces) }}</span><span class="mt-1 block text-[11px] text-muted">{{ $item['approval_state'] }}</span></span>
                                </button>
                            @endforeach
                        </div>
                    </aside>
                </div>
            @endif
        @endif
    @else
        @php
            $titles = [
                'mapping-workspace' => ['Dataset mapping', 'Monitor cross-walk governance and choose a focused review workspace.'],
                'rules' => ['Cross-walk rules', 'Approve, retire, and time-bound source-to-ICHA mapping rules.'],
                'mapping-history' => ['Mapping history', 'Trace canonical SHA cells and resolve source-data records that have not yet matched an approved cross-walk rule.'],
            ];
            $page = $titles[$view] ?? $titles['mapping-workspace'];
            $decimalPlaces = config('health_financing.display.decimal_places', 3);
            $currencyPlaces = app(\App\Services\DisplaySettings::class)->currencyDecimalPlaces();
        @endphp
        <x-layout.page-header eyebrow="Health Accounts Engine" :title="$page[0]" :description="$page[1]">
            @if ($view === 'rules')
                <x-slot name="actions"><x-ui.button :href="route('workspace.sources.crosswalks.create')"><x-ui.icon name="plus" size="4" /> Add cross-walk rule</x-ui.button></x-slot>
            @endif
        </x-layout.page-header>
        @if ($message)<x-ui.alert variant="info" title="Cross-walk workspace">{{ $message }}@if (str_contains($message, 'Canonical SHA fact'))<span class="mt-2 block"><a href="{{ route('workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-history', 'tab' => 'mapped']) }}" wire:navigate class="font-semibold underline">View mapping history</a></span>@endif</x-ui.alert>@endif
        <x-ui.validation-summary />

        @if ($view === 'mapping-workspace')
            <x-ui.panel title="Cross-walk summary" description="Use the dedicated workspaces below to review rules, resolve unmatched records, and trace canonical facts.">
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <x-data.metric-card :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'rules', 'status' => 'DRAFT'])" label="Draft rules" :value="$this->summary['draft_rules']" />
                    <x-data.metric-card :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'rules', 'status' => 'APPROVED'])" label="Approved rules" :value="$this->summary['approved_rules']" />
                    <x-data.metric-card :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-history', 'tab' => 'unmapped'])" label="Rows needing review" :value="$this->summary['review_rows']" />
                    <x-data.metric-card :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-history', 'tab' => 'mapped'])" label="Canonical facts" :value="$this->summary['canonical_facts']" />
                    <x-data.metric-card :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'rules', 'status' => 'RETIRED'])" label="Retired rules" :value="$this->summary['retired_rules']" />
                </div>
            </x-ui.panel>
            <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                <x-ui.card><p class="text-sm font-semibold text-foreground">Unmapped rows</p><p class="mt-1 text-sm text-muted">Resolve source rows that do not match an approved rule.</p><x-ui.button class="mt-4" :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-history', 'tab' => 'unmapped'])" variant="secondary" size="sm">Open unmapped rows</x-ui.button></x-ui.card>
                <x-ui.card><p class="text-sm font-semibold text-foreground">Approved rules</p><p class="mt-1 text-sm text-muted">Inspect rules currently available for transformation.</p><x-ui.button class="mt-4" :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'rules', 'status' => 'APPROVED'])" variant="secondary" size="sm">View approved rules</x-ui.button></x-ui.card>
                <x-ui.card><p class="text-sm font-semibold text-foreground">Retired rules</p><p class="mt-1 text-sm text-muted">Keep retired versions visible without using them for new mappings.</p><x-ui.button class="mt-4" :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'rules', 'status' => 'RETIRED'])" variant="secondary" size="sm">View retired rules</x-ui.button></x-ui.card>
                <x-ui.card><p class="text-sm font-semibold text-foreground">Mapping history</p><p class="mt-1 text-sm text-muted">Trace canonical facts to their source and rule lineage.</p><x-ui.button class="mt-4" :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-history', 'tab' => 'mapped'])" variant="secondary" size="sm">View history</x-ui.button></x-ui.card>
            </div>
        @endif

        @if ($view === 'rules')
            @if ($editingRuleId)
                <x-ui.modal size="3xl" title="Edit draft cross-walk rule" description="Correct the ICHA allocation before approval. Source system, source code, and source label remain tied to the staged source line." close-action="cancelEditRule">
                    @php
                        $editingRule = $this->rules->firstWhere('id', $editingRuleId);
                    @endphp
                    @if ($editingRule)
                        <div class="grid gap-4 rounded-md border border-border bg-surface-muted p-4 text-sm sm:grid-cols-3">
                            <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Source system</p><p class="mt-1 font-semibold text-foreground">{{ $editingRule->source_system }}</p></div>
                            <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Source code</p><p class="mt-1 font-mono font-semibold text-foreground">{{ $editingRule->source_code ?? 'All codes' }}</p></div>
                            <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Source label</p><p class="mt-1 font-semibold text-foreground">{{ $editingRule->source_label }}</p></div>
                        </div>
                        <form wire:submit="saveRule" class="mt-5 space-y-5">
                            <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                                @foreach ($this->ichaClassifications as $classification)
                                    @php
                                        $dimension = $classification->dimension;
                                        $classificationOptions = $this->ichaClassificationOptions[$dimension];
                                    @endphp
                                    <div wire:key="edit-rule-{{ $editingRuleId }}-{{ $dimension }}" class="space-y-3">
                                        @if ($classificationOptions->count() > 1)
                                            <x-ui.select label="{{ $dimension }} classification version" wire:model.live="ichaClassificationVersions.{{ $dimension }}">
                                                <option value="">Select version</option>
                                                @foreach ($classificationOptions as $classificationOption)
                                                    <option value="{{ $classificationOption->version }}">{{ $classificationOption->title }} · {{ $classificationOption->version }}</option>
                                                @endforeach
                                            </x-ui.select>
                                        @endif
                                        <x-ui.select label="{{ $dimension }}: {{ $classification->title }}" wire:model="ichaDimensions.{{ $dimension }}" :disabled="blank($ichaClassificationVersions[$dimension] ?? null)">
                                            <option value="">Select code</option>
                                            @foreach ($this->ichaCodesByDimension[$dimension] as $code)
                                                <option value="{{ $code->code }}">{{ $code->code }} · {{ $code->title }}</option>
                                            @endforeach
                                        </x-ui.select>
                                    </div>
                                @endforeach
                            </div>
                            <div class="grid gap-4 md:grid-cols-3">
                                <x-ui.select label="Expenditure type" wire:model="expenditureType" required>
                                    @foreach (ExpenditureType::cases() as $type)
                                        <option value="{{ $type->value }}">{{ str($type->value)->lower()->headline() }}</option>
                                    @endforeach
                                </x-ui.select>
                                <x-ui.input label="Split ratio" type="number" min="0.0001" max="1" step="0.0001" wire:model="splitRatio" required />
                                <x-ui.input label="Split basis" wire:model="splitBasis" />
                            </div>
                            @if (array_key_exists('DIS', array_filter($ichaDimensions)))
                                <div class="grid gap-4 md:grid-cols-2">
                                    <x-ui.input label="Source disease classification" wire:model="sourceClassification" required />
                                    <x-ui.input label="Source classification version" wire:model="sourceClassificationVersion" required />
                                </div>
                            @endif
                            <div class="grid gap-4 md:grid-cols-2">
                                <x-ui.input label="Effective from" type="date" wire:model="effectiveFrom" />
                                <x-ui.input label="Effective until" type="date" wire:model="effectiveUntil" />
                            </div>
                            <div class="flex flex-wrap justify-end gap-3 border-t border-border pt-5">
                                <x-ui.button type="button" variant="secondary" wire:click="cancelEditRule">Cancel</x-ui.button>
                                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="saveRule"><span wire:loading.remove wire:target="saveRule">Save draft rule</span><span wire:loading wire:target="saveRule">Saving...</span></x-ui.button>
                            </div>
                        </form>
                    @endif
                </x-ui.modal>
            @endif
            <x-ui.panel title="Cross-walk rules" description="Approve, retire, and time-bound source-to-ICHA mapping rules.">
                @php
                    $ruleTabs = [['DRAFT', 'Draft', $this->summary['draft_rules']], ['APPROVED', 'Approved', $this->summary['approved_rules']], ['RETIRED', 'Retired', $this->summary['retired_rules']]];
                @endphp
                <x-ui.tabs aria-label="Rule status tabs">
                    @foreach ($ruleTabs as [$status, $label, $count])
                        <x-ui.tab :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'rules', 'status' => $status])" wire:navigate :active="$this->ruleStatusFilter === $status" id="rules-tab-{{ strtolower($status) }}" aria-controls="rules-panel-{{ strtolower($status) }}">{{ $label }} <span class="text-xs font-normal text-muted">({{ $count }})</span></x-ui.tab>
                    @endforeach
                </x-ui.tabs>
                <div id="rules-panel-{{ strtolower($this->ruleStatusFilter) }}" role="tabpanel" aria-labelledby="rules-tab-{{ strtolower($this->ruleStatusFilter) }}" class="mt-4 space-y-3">
                    @forelse ($this->rules->filter(fn ($rule): bool => $rule->status->value === $this->ruleStatusFilter) as $rule)
                        @php
                            $statusVariant = $rule->status === SourceMappingRuleStatus::Approved ? 'success' : ($rule->status === SourceMappingRuleStatus::Draft ? 'warning' : 'neutral');
                            $sourceSystemCode = $rule->dataSource?->code ?? $rule->source_system;
                            $effectivePeriod = ($rule->effective_from?->toDateString() ?? 'Open start').' to '.($rule->effective_until?->toDateString() ?? 'Open end');
                        @endphp
                        <article wire:key="rule-{{ $rule->id }}" class="overflow-hidden rounded-md border border-border bg-surface">
                            <header class="flex flex-wrap items-start justify-between gap-3 border-b border-border px-4 py-4 sm:px-5">
                                <div>
                                    <p class="text-sm font-semibold text-foreground">{{ $rule->dataSource?->name ?? 'Unlinked data source' }}</p>
                                    <p class="mt-1 text-xs text-muted">{{ $rule->dataSource?->provider?->name ?? 'Provider not recorded' }}</p>
                                </div>
                                <x-ui.badge :variant="$statusVariant" class="min-w-20 justify-center">{{ str($rule->status->value)->lower()->headline() }}</x-ui.badge>
                            </header>

                            <div class="grid items-stretch md:grid-cols-[minmax(0,1fr)_8rem_minmax(0,1.25fr)]" aria-label="Maps source code to ICHA target">
                                <section aria-label="Source mapping input" class="p-4 sm:p-5">
                                    <p class="text-xs font-bold uppercase tracking-wider text-muted">Source</p>
                                    <div class="mt-3 flex flex-wrap gap-2">
                                        <x-ui.badge variant="neutral"><span class="font-normal">System</span> <span class="font-mono">{{ $sourceSystemCode }}</span></x-ui.badge>
                                        <x-ui.badge variant="info"><span class="font-normal">Source code</span> <span class="font-mono">{{ $rule->source_code ?? 'All codes' }}</span></x-ui.badge>
                                    </div>
                                    <p class="mt-3 text-sm font-semibold text-foreground">{{ $rule->source_label }}</p>
                                    @if ($rule->source_classification)
                                        <p class="mt-1 text-xs text-muted">Source classification: {{ $rule->source_classification }} · {{ $rule->source_classification_version }}</p>
                                    @endif
                                    @if ($rule->source_system !== $sourceSystemCode)
                                        <p class="mt-1 text-xs text-muted">Recorded system: <span class="font-mono">{{ $rule->source_system }}</span></p>
                                    @endif
                                </section>

                                <div class="flex items-center justify-center gap-2 border-y border-border bg-surface-muted px-3 py-3 text-xs font-semibold uppercase tracking-wider text-primary md:flex-col md:border-x md:border-y-0">
                                    <span>Maps to</span>
                                    <x-ui.icon name="arrow-right" size="4" class="rotate-90 md:rotate-0" />
                                </div>

                                <section aria-label="ICHA mapping target" class="p-4 sm:p-5">
                                    <p class="text-xs font-bold uppercase tracking-wider text-muted">ICHA target</p>
                                    <div class="mt-3 space-y-2">
                                        @foreach ($rule->icha_dimensions as $dimension => $code)
                                            <div class="flex flex-wrap items-center gap-2">
                                                <x-ui.badge variant="neutral" size="compact">{{ $dimension }}</x-ui.badge>
                                                <x-ui.badge variant="primary"><span class="font-mono">{{ $code }}</span></x-ui.badge>
                                                <span class="text-xs text-muted">{{ $rule->icha_classification_versions[$dimension] }}</span>
                                                <span class="text-sm text-foreground">{{ $this->ichaCodeTitles[$code] ?? 'Title not available' }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </section>
                            </div>

                            <footer class="border-t border-border bg-surface-muted/40 px-4 py-4 sm:px-5">
                                <dl class="grid gap-3 text-xs sm:grid-cols-2 lg:grid-cols-5">
                                    <div><dt class="font-semibold uppercase tracking-wider text-muted">Expenditure</dt><dd class="mt-1 text-foreground">{{ str($rule->expenditure_type->value)->lower()->headline() }}</dd></div>
                                    <div><dt class="font-semibold uppercase tracking-wider text-muted">Split ratio</dt><dd class="mt-1 text-foreground">{{ Number::format((float) $rule->split_ratio, precision: $decimalPlaces) }}</dd></div>
                                    <div><dt class="font-semibold uppercase tracking-wider text-muted">Effective period</dt><dd class="mt-1 text-foreground">{{ $effectivePeriod }}</dd></div>
                                    <div><dt class="font-semibold uppercase tracking-wider text-muted">Version</dt><dd class="mt-1 font-mono text-foreground">{{ $rule->version }}</dd></div>
                                    <div><dt class="font-semibold uppercase tracking-wider text-muted">Mapped facts</dt><dd class="mt-1 text-foreground">{{ $rule->canonical_facts_count }}</dd></div>
                                </dl>
                                @if ($rule->split_basis)
                                    <p class="mt-3 text-xs text-muted"><span class="font-semibold text-foreground">Split basis:</span> {{ $rule->split_basis }}</p>
                                @endif
                                @if ($rule->status->value === 'DRAFT' || $rule->status->value === 'APPROVED')
                                    <div class="mt-4 flex flex-wrap gap-2 border-t border-border pt-4">
                                        @if ($rule->status->value === 'DRAFT')
                                            <x-ui.button type="button" size="sm" variant="info" wire:click="editRule({{ $rule->id }})">Edit</x-ui.button>
                                            <x-ui.button type="button" size="sm" variant="primary" wire:click="approveRule({{ $rule->id }})" wire:loading.attr="disabled" wire:target="approveRule({{ $rule->id }})"><span wire:loading.remove wire:target="approveRule({{ $rule->id }})">Approve</span><span wire:loading wire:target="approveRule({{ $rule->id }})">Approving...</span></x-ui.button>
                                        @else
                                            <x-ui.button type="button" size="sm" variant="danger" wire:click="retireRule({{ $rule->id }})" wire:loading.attr="disabled" wire:target="retireRule({{ $rule->id }})"><span wire:loading.remove wire:target="retireRule({{ $rule->id }})">Retire</span><span wire:loading wire:target="retireRule({{ $rule->id }})">Retiring...</span></x-ui.button>
                                        @endif
                                    </div>
                                @endif
                            </footer>
                        </article>
                    @empty
                        <x-ui.empty-state title="No {{ str($this->ruleStatusFilter)->lower() }} cross-walk rules" description="No rules match the selected status." icon="crosswalks" />
                    @endforelse
                </div>
            </x-ui.panel>
        @endif

        @if ($view === 'mapping-history' && $this->mappingsTab === 'unmapped')
            <div id="mappings-panel-unmapped" role="tabpanel" aria-labelledby="mappings-tab-unmapped" class="mt-4">
            <x-ui.panel title="Unmatched row review queue" description="Rows without a matching approved rule remain visible for review.">
                <x-ui.tabs aria-label="Mapping status tabs"><x-ui.tab :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-history', 'tab' => 'mapped'])" wire:navigate :active="false" id="mappings-tab-mapped" aria-controls="mappings-panel-mapped">Mapped <span class="text-xs font-normal text-muted">({{ $this->summary['canonical_facts'] }})</span></x-ui.tab><x-ui.tab :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-history', 'tab' => 'unmapped'])" wire:navigate :active="true" id="mappings-tab-unmapped" aria-controls="mappings-panel-unmapped">Unmapped <span class="text-xs font-normal text-muted">({{ $this->summary['review_rows'] }})</span></x-ui.tab></x-ui.tabs>
                <div class="space-y-3">@forelse ($this->rows->filter(fn ($row): bool => $row->status->value !== 'MAPPED') as $row)<article wire:key="source-row-{{ $row->id }}" class="rounded-md border p-4 {{ $selectedRowId === $row->id ? 'border-primary bg-primary-soft' : 'border-border' }}"><div class="flex flex-wrap items-start justify-between gap-3"><div><p class="text-sm font-semibold text-foreground">{{ $row->source_label }} · {{ Number::format((float) $row->value, precision: $currencyPlaces) }} {{ $row->unit }}</p><p class="mt-1 text-xs text-muted">{{ $row->period }} · {{ $row->geography }} · </p></div><div class="flex items-center gap-2"><x-ui.badge :variant="$row->status->value === 'MAPPED' ? 'success' : 'warning'">{{ $row->status->value }}</x-ui.badge>@if ($row->status->value !== 'MAPPED')<x-ui.button type="button" size="sm" variant="secondary" wire:click="selectRow({{ $row->id }})" wire:loading.attr="disabled" wire:target="selectRow({{ $row->id }})"><span wire:loading.remove wire:target="selectRow({{ $row->id }})">Select record</span><span wire:loading wire:target="selectRow({{ $row->id }})">Selecting...</span></x-ui.button>@endif</div></div><p class="mt-2 text-xs text-muted">Dataset: {{ $row->stagedSource->original_filename ?? 'Preserved source payload' }} · {{ $row->stagedSource->submission?->source_name ?? 'Source submission' }}</p>@if ($row->unmatched_reason)<p class="mt-2 text-xs text-warning">{{ $row->unmatched_reason }}</p>@endif</article>@empty<x-ui.empty-state title="No source-data records in this queue" description="Records requiring review will appear here." icon="crosswalks" />@endforelse</div>
                @if ($selectedRowId)
                    @php
                        $selectedRow = $this->rows->firstWhere('id', $selectedRowId);
                    @endphp
                    <div class="mt-5 rounded-md border border-primary/40 bg-primary-soft p-4"><div class="flex flex-wrap items-start justify-between gap-3"><div><p class="text-xs font-bold uppercase tracking-wider text-primary">Mapping selected row</p><p class="mt-1 font-semibold text-foreground">{{ $selectedRow?->source_label }} · {{ $selectedRow?->value !== null ? Number::format((float) $selectedRow->value, precision: $currencyPlaces) : '' }} {{ $selectedRow?->unit }}</p><p class="mt-1 text-xs text-muted">Choose an approved rule to preview the transformation.</p></div><x-ui.button type="button" variant="quiet" size="sm" wire:click="$set('selectedRowId', null)">Cancel</x-ui.button></div><x-ui.input class="mt-4" wire:model.live.debounce.300ms="ruleSearch" label="Find an approved mapping rule" placeholder="Search source system, label, or code" /><div class="mt-3 space-y-2">@forelse ($this->approvedRules as $rule)<button type="button" wire:click="selectRule({{ $rule->id }})" @class(['flex w-full items-start justify-between gap-3 rounded-md border p-3 text-left text-sm', 'border-primary bg-surface' => $selectedRuleId === $rule->id, 'border-border bg-surface hover:border-primary' => $selectedRuleId !== $rule->id])><span><span class="block font-semibold text-foreground">{{ $rule->source_label }}</span><span class="mt-1 block text-xs text-muted">{{ $rule->source_system }}{{ $rule->source_code ? ' · '.$rule->source_code : '' }} · {{ $this->formatDimensions($rule->icha_dimensions) }}</span></span><x-ui.badge variant="success">Approved</x-ui.badge></button>@empty<p class="text-sm text-muted">No approved rules match this search.</p>@endforelse</div>@if ($selectedRuleId)<div class="mt-4 border-t border-primary/20 pt-4"><p class="text-xs font-bold uppercase tracking-wider text-primary">Preview</p><p class="mt-1 text-sm text-foreground">This row will be processed with the selected approved rule. Source lineage and split ratio will be preserved.</p><div class="mt-3 flex justify-end"><x-ui.button type="button" wire:click="mapSelectedRow" wire:loading.attr="disabled" wire:target="mapSelectedRow"><span wire:loading.remove wire:target="mapSelectedRow">Confirm mapping</span><span wire:loading wire:target="mapSelectedRow">Mapping row...</span></x-ui.button></div></div>@endif</div>
                @endif
            </x-ui.panel>
            </div>
        @endif

        @if ($view === 'mapping-history' && $this->mappingsTab === 'mapped')
            <div id="mappings-panel-mapped" role="tabpanel" aria-labelledby="mappings-tab-mapped" class="mt-4">
            <x-ui.panel title="Canonical SHA cells" description="Cells preserve source-data record, staged source dataset, cross-walk version, split, and source-of-record decision lineage.">
                <x-ui.tabs aria-label="Mapping status tabs"><x-ui.tab :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-history', 'tab' => 'mapped'])" wire:navigate :active="true" id="mappings-tab-mapped" aria-controls="mappings-panel-mapped">Mapped <span class="text-xs font-normal text-muted">({{ $this->summary['canonical_facts'] }})</span></x-ui.tab><x-ui.tab :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-history', 'tab' => 'unmapped'])" wire:navigate :active="false" id="mappings-tab-unmapped" aria-controls="mappings-panel-unmapped">Unmapped <span class="text-xs font-normal text-muted">({{ $this->summary['review_rows'] }})</span></x-ui.tab></x-ui.tabs>
                <x-data.table><table class="min-w-full divide-y divide-border text-left"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Fact</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Value</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Dimensions</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Lineage</th></tr></thead><tbody class="divide-y divide-border">@forelse ($this->facts as $fact)<tr><td class="px-5 py-4 text-sm text-foreground"><p class="font-medium">{{ $fact->sourceRow?->source_label ?? 'Source record' }}</p><p class="mt-1 text-xs text-muted">{{ $fact->fact_type->value }} · {{ $fact->period }} · {{ $fact->geography }}</p><details class="mt-2 text-xs"><summary class="cursor-pointer font-semibold text-primary">Technical fact ID</summary><p class="mt-1 break-all text-muted">{{ $fact->fact_id }}</p></details></td><td class="px-5 py-4 text-sm text-foreground">{{ Number::format((float) $fact->value, precision: $currencyPlaces) }} {{ $fact->unit }}<p class="mt-1 text-xs text-muted">Split {{ Number::format((float) $fact->split_ratio, precision: $decimalPlaces) }}</p></td><td class="px-5 py-4 text-xs text-muted">{{ $this->formatDimensions($fact->icha_dimensions) }}</td><td class="px-5 py-4 text-xs text-muted">@if ($fact->sourceRow?->stagedSource)<p class="font-semibold text-foreground">{{ $fact->sourceRow->stagedSource->original_filename ?? 'Preserved source payload' }}</p><p class="mt-1">{{ $fact->sourceRow->stagedSource->submission?->source_name ?? 'Source submission' }} · Rule version {{ $fact->lineage['mapping_rule_version'] ?? '—' }} · Source decision approved</p><details class="mt-2"><summary class="cursor-pointer font-semibold text-primary">Technical lineage</summary><p class="mt-1 break-all">Dataset ID: {{ $fact->lineage['staged_source_id'] ?? '—' }}<br>Decision ID: {{ $fact->lineage['source_decision_id'] ?? '—' }}</p></details>@else<p>Source payload lineage preserved</p>@endif</td></tr>@empty<tr><td colspan="4" class="px-5 py-8"><x-ui.empty-state title="No canonical facts yet" description="Canonical SHA facts appear here after an unmapped source row is matched to an approved cross-walk rule in the mapping workspace." icon="crosswalks"><x-slot name="action"><x-ui.button :href="route('workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-history', 'tab' => 'unmapped'])">Open unmapped rows</x-ui.button></x-slot></x-ui.empty-state></td></tr>@endforelse</tbody></table></x-data.table>
            </x-ui.panel>
            </div>
        @endif
    @endif
</div>
