<?php

namespace App\Livewire;

use App\Models\DerivedIndicator;
use App\Models\ShaAccount;
use App\Models\StatisticalReleasePackage;
use App\Services\StatisticalReleasePackageService;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Component;

class StatisticalReleasePackageWorkspace extends Component
{
    public string $view = 'catalogue';

    public ?string $message = null;

    public string $referencePeriod = '2024';

    public string $referencePeriods = '2024';

    public string $version = 'release-v1';

    public string $geography = 'national';

    public bool $isPartial = false;

    public string $excludedOutputs = '';

    public string $domainGaps = '';

    public string $limitations = '';

    public array $selectedAccounts = [];

    public array $selectedIndicators = [];

    public string $rejectionReason = '';

    public string $governanceReason = '';

    public ?int $replacementPackageId = null;

    private StatisticalReleasePackageService $packageService;

    public function mount(): void
    {
        $requestedView = (string) (request()->route('releaseView') ?? request()->query('view', 'catalogue'));
        $this->view = in_array($requestedView, ['catalogue', 'draft-packages', 'review-queue', 'current-package', 'release-manifests'], true) ? $requestedView : 'catalogue';
    }

    public function boot(StatisticalReleasePackageService $packageService): void
    {
        $this->packageService = $packageService;
    }

    public function create(): void
    {
        $this->authorize('create', StatisticalReleasePackage::class);
        $this->view = 'create';
    }

    public function index(): void
    {
        $this->view = 'catalogue';
        $this->message = null;
    }

    public function assemble(): void
    {
        $periods = $this->parseLines($this->referencePeriods);
        $periods = $periods === [] ? [$this->referencePeriod] : $periods;
        $items = collect($this->selectedAccounts)->map(fn ($id): array => ['type' => 'sha_account', 'id' => (int) $id])->merge(collect($this->selectedIndicators)->map(fn ($id): array => ['type' => 'derived_indicator', 'id' => (int) $id]))->values()->all();
        $this->packageService->assemble(auth()->user(), [
            'reference_period' => $periods[0], 'reference_periods' => $periods, 'version' => $this->version,
            'scope' => ['geography' => $this->geography], 'is_partial' => $this->isPartial,
            'excluded_outputs' => $this->parseLines($this->excludedOutputs), 'domain_gaps' => $this->parseLines($this->domainGaps),
            'limitations' => $this->parseLines($this->limitations), 'quality_assessment' => ['status' => 'PENDING'],
        ], $items);
        $this->message = 'Draft statistical release package assembled.';
        $this->view = 'draft-packages';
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
        $package = $this->package($packageId);
        $this->packageService->reject($package, auth()->user(), $this->rejectionReason);
        $this->rejectionReason = '';
        $this->message = 'Release package rejected and preserved for audit.';
    }

    public function withdraw(int $packageId): void
    {
        $package = $this->package($packageId);
        $scope = $package->getAttribute('scope');
        $scope = is_array($scope) ? $scope : [];
        $this->packageService->withdraw(auth()->user(), auth()->user(), $package, $this->governanceReason, ['geography' => $scope['geography'] ?? 'national']);
        $this->governanceReason = '';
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
        $this->governanceReason = '';
        $this->replacementPackageId = null;
        $this->message = 'Release package superseded and replacement marked current.';
    }

    public function render(): View
    {
        $this->authorize('viewAny', StatisticalReleasePackage::class);
        $packageQuery = StatisticalReleasePackage::query()->with('items')->where('country_code', config('health_financing.instance.country_code'));
        if ($this->view === 'draft-packages') {
            $packageQuery->where('status', 'DRAFT');
        } elseif ($this->view === 'review-queue') {
            $packageQuery->where('status', 'REVIEW');
        } elseif ($this->view === 'current-package') {
            $packageQuery->where('status', 'APPROVED')->where('is_current', true);
        }

        return view('livewire.statistical-release-package-workspace', [
            'packages' => $packageQuery->latest()->limit(100)->get(),
            'accounts' => ShaAccount::query()->where('country_code', config('health_financing.instance.country_code'))->where('status', 'APPROVED')->where('period', $this->referencePeriod)->where('geography', $this->geography)->latest()->limit(100)->get(),
            'indicators' => DerivedIndicator::query()->where('country_code', config('health_financing.instance.country_code'))->where('period', $this->referencePeriod)->where('geography', $this->geography)->latest()->limit(100)->get(),
        ]);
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
}
