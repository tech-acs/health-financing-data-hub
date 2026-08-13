<?php

namespace App\Livewire;

use App\Enums\ReferenceInputDataType;
use App\Models\DerivedIndicator;
use App\Models\IndicatorContract;
use App\Models\ReferenceInput;
use App\Models\ShaAccount;
use App\Services\DerivedIndicatorService;
use App\Services\IndicatorContractService;
use Illuminate\View\View;
use Livewire\Component;

class IndicatorContractWorkspace extends Component
{
    public string $view = 'catalogue';

    public ?string $message = null;

    public string $calculationPeriod = '2024';

    public string $calculationGeography = 'national';

    public string $code = '';

    public string $version = 'indicator-v1';

    public string $title = '';

    public string $domain = 'Fiscal space';

    public string $definition = '';

    public string $numerator = '';

    public string $denominator = '';

    public string $unit = 'PERCENT';

    public string $period = 'annual';

    public string $sourcePath = '';

    public string $calculationMethod = '';

    public array $qualityRules = ['requires_approved_sha_account' => true];

    public string $limitations = '';

    public ?int $supersedesContractId = null;

    public ?int $selectedShaAccountId = null;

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

    public string $checksum = '';

    public string $lineage = '';

    public string $approvalContext = '';

    public string $referenceVersion = 'reference-v1';

    private IndicatorContractService $contractService;

    private DerivedIndicatorService $derivedIndicatorService;

    public function mount(): void
    {
        $requestedView = (string) (request()->route('indicatorView') ?? request()->query('view', 'catalogue'));
        $this->view = in_array($requestedView, ['catalogue', 'contracts', 'reference-inputs', 'review-queue', 'approved-contracts', 'domain-gaps', 'derived-results'], true) ? $requestedView : 'catalogue';
    }

    public function boot(IndicatorContractService $contractService, DerivedIndicatorService $derivedIndicatorService): void
    {
        $this->contractService = $contractService;
        $this->derivedIndicatorService = $derivedIndicatorService;
    }

    public function index(): void
    {
        $this->view = 'catalogue';
        $this->message = null;
    }

    public function createContractView(): void
    {
        $this->authorize('create', IndicatorContract::class);
        $this->view = 'create-contract';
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
            'data_type' => $this->dataType, 'checksum' => $this->checksum, 'lineage' => ['statement' => $this->lineage], 'approval_context' => ['statement' => $this->approvalContext],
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
        if ($this->selectedShaAccountId !== null) {
            $dependencies[] = ['type' => 'sha_account', 'id' => $this->selectedShaAccountId, 'role' => 'numerator'];
        }
        if ($this->selectedReferenceInputId !== null) {
            $dependencies[] = ['type' => 'reference_input', 'id' => $this->selectedReferenceInputId, 'role' => 'denominator'];
        }
        $this->contractService->createContract(auth()->user(), [
            'code' => $this->code, 'version' => $this->version, 'title' => $this->title, 'domain' => $this->domain,
            'definition' => $this->definition, 'numerator' => $this->numerator, 'denominator' => $this->denominator,
            'unit' => $this->unit, 'period' => $this->period, 'source_path' => $this->sourcePath,
            'calculation_method' => $this->calculationMethod, 'quality_rules' => $this->qualityRules,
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
        $this->derivedIndicatorService->calculate(auth()->user(), $contract, $this->calculationPeriod, $this->calculationGeography);
        $this->message = 'Derived indicator calculated from approved dependencies.';
        $this->view = 'derived-results';
    }

    public function render(): View
    {
        $this->authorize('viewAny', IndicatorContract::class);

        $contractQuery = IndicatorContract::query()->with(['dependencies.shaAccount', 'dependencies.referenceInput'])->where('country_code', config('health_financing.instance.country_code'));
        if ($this->view === 'review-queue') {
            $contractQuery->where('status', 'REVIEW');
        } elseif ($this->view === 'approved-contracts') {
            $contractQuery->where('status', 'APPROVED');
        }

        return view('livewire.indicator-contract-workspace', [
            'contracts' => $contractQuery->latest()->limit(100)->get(),
            'references' => ReferenceInput::query()->where('country_code', config('health_financing.instance.country_code'))->latest()->limit(100)->get(),
            'approvedAccounts' => ShaAccount::query()->where('country_code', config('health_financing.instance.country_code'))->where('status', 'APPROVED')->latest()->limit(100)->get(),
            'results' => DerivedIndicator::query()->with('contract')->where('country_code', config('health_financing.instance.country_code'))->latest()->limit(100)->get(),
            'candidates' => $this->contractService->candidateDefinitions(),
            'dataTypes' => ReferenceInputDataType::cases(),
        ]);
    }

    private function contract(int $contractId): IndicatorContract
    {
        $contract = IndicatorContract::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($contractId);
        $this->authorize('update', $contract);

        return $contract;
    }
}
