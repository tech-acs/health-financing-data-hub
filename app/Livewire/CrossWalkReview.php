<?php

namespace App\Livewire;

use App\Enums\SourceMappingRuleStatus;
use App\Enums\SourceRowStatus;
use App\Models\CanonicalShaFact;
use App\Models\SourceMappingRule;
use App\Models\SourceRow;
use App\Models\StagedSource;
use App\Services\CrossWalkService;
use Illuminate\View\View;
use Livewire\Component;

class CrossWalkReview extends Component
{
    public string $view = 'mapping-workspace';

    public string $sourceSystem = '';

    public string $sourceLabel = '';

    public string $sourceCode = '';

    public string $ichaDimensionKey = 'health_care_function';

    public string $ichaDimensionValue = '';

    public string $splitRatio = '1';

    public string $splitBasis = '';

    public ?string $effectiveFrom = null;

    public ?string $effectiveUntil = null;

    public ?int $stagedSourceId = null;

    public string $rowValue = '';

    public string $rowUnit = '';

    public string $rowPeriod = '';

    public string $rowGeography = '';

    public string $rowGrain = '';

    public ?string $message = null;

    private CrossWalkService $crossWalkService;

    public function mount(): void
    {
        $requestedView = (string) (request()->route('crosswalkView') ?? request()->query('view', 'mapping-workspace'));
        $this->view = in_array($requestedView, ['mapping-workspace', 'review-queue', 'approved-mappings', 'retired-mappings', 'mapping-history'], true)
            ? $requestedView
            : 'mapping-workspace';
    }

    public function boot(CrossWalkService $crossWalkService): void
    {
        $this->crossWalkService = $crossWalkService;
    }

    public function create(): void
    {
        $this->authorize('create', SourceMappingRule::class);
        $this->view = 'create';
        $this->message = null;
    }

    public function createRowView(): void
    {
        $this->authorize('create', SourceMappingRule::class);
        $this->view = 'row';
        $this->message = null;
    }

    public function index(): void
    {
        $this->resetForm();
        $this->view = 'mapping-workspace';
    }

    public function createRule(): void
    {
        $this->crossWalkService->createRule(auth()->user(), [
            'source_system' => $this->sourceSystem,
            'source_label' => $this->sourceLabel,
            'source_code' => $this->sourceCode ?: null,
            'icha_dimensions' => [$this->ichaDimensionKey => $this->ichaDimensionValue],
            'split_ratio' => $this->splitRatio,
            'split_basis' => $this->splitBasis,
            'effective_from' => $this->effectiveFrom,
            'effective_until' => $this->effectiveUntil,
        ]);
        $this->message = 'Mapping rule draft created.';
        $this->resetForm();
        $this->view = 'mapping-workspace';
    }

    public function createRow(): void
    {
        $this->crossWalkService->createRow(auth()->user(), [
            'staged_source_id' => $this->stagedSourceId,
            'source_code' => $this->sourceCode,
            'source_label' => $this->sourceLabel,
            'value' => $this->rowValue,
            'unit' => $this->rowUnit,
            'period' => $this->rowPeriod,
            'geography' => $this->rowGeography,
            'grain' => $this->rowGrain,
        ]);
        $this->message = 'Unmapped source row added to the review queue.';
        $this->resetForm();
        $this->view = 'mapping-workspace';
    }

    public function approveRule(int $ruleId): void
    {
        $rule = SourceMappingRule::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($ruleId);
        $this->crossWalkService->approveRule($rule, auth()->user());
        $this->message = 'Mapping rule approved.';
    }

    public function retireRule(int $ruleId): void
    {
        $rule = SourceMappingRule::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($ruleId);
        $this->crossWalkService->retireRule($rule, auth()->user());
        $this->message = 'Mapping rule retired.';
    }

    public function mapRow(int $rowId, int $ruleId): void
    {
        $row = SourceRow::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($rowId);
        $rule = SourceMappingRule::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($ruleId);
        $fact = $this->crossWalkService->mapRow($row, $rule, auth()->user());
        $this->message = $fact === null ? 'Row remains in the review queue as unmatched.' : 'Canonical SHA fact created with preserved lineage.';
    }

    public function render(): View
    {
        $this->authorize('viewAny', SourceMappingRule::class);

        return view('livewire.cross-walk-review', [
            'rules' => SourceMappingRule::query()->withCount('canonicalFacts')->where('country_code', config('health_financing.instance.country_code'))->latest()->limit(100)->get(),
            'rows' => SourceRow::query()->with(['stagedSource', 'mappingRule'])->where('country_code', config('health_financing.instance.country_code'))->latest()->limit(100)->get(),
            'facts' => CanonicalShaFact::query()->with('mappingRule')->where('country_code', config('health_financing.instance.country_code'))->latest()->limit(100)->get(),
            'stagedSources' => StagedSource::query()->where('country_code', config('health_financing.instance.country_code'))->latest('staged_at')->limit(100)->get(),
            'statuses' => SourceMappingRuleStatus::cases(),
            'rowStatuses' => SourceRowStatus::cases(),
        ]);
    }

    private function resetForm(): void
    {
        $this->reset('sourceSystem', 'sourceLabel', 'sourceCode', 'ichaDimensionKey', 'ichaDimensionValue', 'splitRatio', 'splitBasis', 'effectiveFrom', 'effectiveUntil', 'stagedSourceId', 'rowValue', 'rowUnit', 'rowPeriod', 'rowGeography', 'rowGrain');
        $this->splitRatio = '1';
    }
}
