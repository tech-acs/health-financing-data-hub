<?php

namespace App\Livewire;

use App\Models\ShaAccount;
use App\Services\ShaAccountService;
use Illuminate\View\View;
use Livewire\Component;

class ShaAccountWorkspace extends Component
{
    public string $view = 'index';

    public string $period = '2024';

    public string $geography = 'national';

    public string $grain = 'national_total';

    public string $version = 'sha-account-v1';

    public ?string $expectedTotal = null;

    public ?string $message = null;

    public string $rejectionReason = '';

    private ShaAccountService $accountService;

    public function mount(): void
    {
        $requestedView = (string) (request()->route('shaView') ?? request()->query('view', 'sha-accounts'));
        $this->view = in_array($requestedView, ['sha-accounts', 'account-releases', 'reconciliation-checks', 'balancing-adjustments', 'methodological-notes'], true)
            ? $requestedView
            : 'sha-accounts';
    }

    public function boot(ShaAccountService $accountService): void
    {
        $this->accountService = $accountService;
    }

    public function create(): void
    {
        $this->view = 'create';
        $this->message = null;
    }

    public function index(): void
    {
        $this->view = 'sha-accounts';
    }

    public function assemble(): void
    {
        $this->authorize('create', ShaAccount::class);
        $this->accountService->assemble(auth()->user(), [
            'period' => $this->period,
            'geography' => $this->geography,
            'grain' => $this->grain,
            'version' => $this->version,
            'expected_total' => $this->expectedTotal,
        ]);
        $this->message = 'Draft SHA account assembled from approved canonical facts.';
        $this->view = 'index';
    }

    public function reconcile(int $accountId): void
    {
        $account = ShaAccount::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($accountId);
        $this->authorize('update', $account);
        $this->accountService->reconcile($account, $this->expectedTotal !== null ? (float) $this->expectedTotal : null);
        $this->message = 'Read-only reconciliation check refreshed.';
    }

    public function submitForReview(int $accountId): void
    {
        $account = ShaAccount::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($accountId);
        $this->authorize('update', $account);
        $this->accountService->submitForReview($account, auth()->user());
        $this->message = 'SHA account submitted for quality review.';
    }

    public function approve(int $accountId): void
    {
        $account = ShaAccount::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($accountId);
        $this->accountService->approveAccount($account, auth()->user());
        $this->message = 'SHA account approved.';
    }

    public function reject(int $accountId): void
    {
        $account = ShaAccount::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($accountId);
        $this->accountService->rejectAccount($account, auth()->user(), $this->rejectionReason);
        $this->rejectionReason = '';
        $this->message = 'SHA account rejected and preserved for rerun.';
    }

    public function render(): View
    {
        $this->authorize('viewAny', ShaAccount::class);

        return view('livewire.sha-account-workspace', [
            'accounts' => ShaAccount::query()->with(['rows', 'reconciliationChecks', 'balancingAdjustments', 'qualityFindings'])->where('country_code', config('health_financing.instance.country_code'))->latest()->limit(50)->get(),
        ]);
    }
}
