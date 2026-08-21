<?php

declare(strict_types=1);

use App\Enums\ApprovalWorkStatus;
use App\Models\ApprovalWork;
use App\Models\DataSource;
use App\Models\DisclosureClearance;
use App\Models\IndicatorContract;
use App\Models\ReferenceInput;
use App\Models\ShaAccount;
use App\Models\ShaBalancingAdjustment;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceDecision;
use App\Models\StatisticalReleasePackage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public string $view = 'awaiting';

    public function mount(): void
    {
        $requestedView = (string) request()->route('approvalView', 'awaiting');
        $this->view = in_array($requestedView, ['awaiting', 'submitted', 'completed', 'cancelled'], true)
            ? $requestedView
            : 'awaiting';
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function works()
    {
        $userId = auth()->id();
        $query = ApprovalWork::query()
            ->with(['owner', 'submittedBy', 'decidedBy', 'subject'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('work_type', 'like', $search)
                        ->orWhere('action', 'like', $search)
                        ->orWhereHas('owner', fn ($query) => $query->where('name', 'like', $search));
                });
            });

        if ($this->view === 'awaiting') {
            $query->where('status', ApprovalWorkStatus::Pending)
                ->whereIn('action', $this->approvalActions())
                ->where('owner_id', '!=', $userId)
                ->whereNotNull('subject_type');
        } elseif ($this->view === 'submitted') {
            $query->where(function ($query) use ($userId): void {
                $query->where('owner_id', $userId)->orWhere('submitted_by_user_id', $userId);
            });
        } elseif ($this->view === 'completed') {
            $query->whereIn('status', [ApprovalWorkStatus::Approved, ApprovalWorkStatus::Rejected])
                ->where(function ($query) use ($userId): void {
                    $query->where('owner_id', $userId)
                        ->orWhere('submitted_by_user_id', $userId)
                        ->orWhere('decided_by_user_id', $userId);
                });
        } else {
            $query->where('status', ApprovalWorkStatus::Cancelled)
                ->where(function ($query) use ($userId): void {
                    $query->where('owner_id', $userId)->orWhere('submitted_by_user_id', $userId);
                });
        }

        return $query->latest()->paginate(15);
    }

    #[Computed]
    public function counts(): array
    {
        $userId = auth()->id();
        $query = ApprovalWork::query()->where('country_code', config('health_financing.instance.country_code'));

        return [
            'awaiting' => (clone $query)->where('status', ApprovalWorkStatus::Pending)->whereIn('action', $this->approvalActions())->where('owner_id', '!=', $userId)->count(),
            'submitted' => (clone $query)->where(fn ($query) => $query->where('owner_id', $userId)->orWhere('submitted_by_user_id', $userId))->count(),
            'completed' => (clone $query)->whereIn('status', [ApprovalWorkStatus::Approved, ApprovalWorkStatus::Rejected])->where(fn ($query) => $query->where('owner_id', $userId)->orWhere('submitted_by_user_id', $userId)->orWhere('decided_by_user_id', $userId))->count(),
            'cancelled' => (clone $query)->where('status', ApprovalWorkStatus::Cancelled)->where(fn ($query) => $query->where('owner_id', $userId)->orWhere('submitted_by_user_id', $userId))->count(),
        ];
    }

    /** @return list<string> */
    private function approvalActions(): array
    {
        return auth()->user()->roleAssignments()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->whereNull('revoked_at')
            ->where('effective_from', '<=', now())
            ->where(function ($query): void {
                $query->whereNull('effective_until')->orWhere('effective_until', '>=', now());
            })
            ->get()
            ->flatMap(fn ($assignment): array => is_array($assignment->actions) ? $assignment->actions : [])
            ->filter(fn (mixed $action): bool => is_string($action) && str_starts_with($action, 'approve:'))
            ->unique()
            ->values()
            ->all();
    }

    public function subjectLabel(ApprovalWork $work): string
    {
        $subject = $work->subject;

        return match (true) {
            $subject instanceof SourceAuthorizationGrant => 'Source grant: '.$subject->source_name,
            $subject instanceof SourceDecision => 'Source decision: '.$subject->concept.' / '.$subject->period,
            $subject instanceof ShaAccount => 'SHA account: '.$subject->version,
            $subject instanceof ShaBalancingAdjustment => 'Balancing adjustment: '.$subject->account?->version,
            $subject instanceof ReferenceInput => 'Reference input: '.$subject->series_key.' / '.$subject->version,
            $subject instanceof IndicatorContract => 'Indicator contract: '.$subject->code.' / '.$subject->version,
            $subject instanceof StatisticalReleasePackage => 'Release package: '.$subject->version,
            $subject instanceof DisclosureClearance => 'Disclosure clearance: '.$subject->output_type.' #'.$subject->output_id,
            $subject instanceof Model => Str::headline(class_basename($subject)).' #'.$subject->getKey(),
            default => 'Governance work #'.$work->id,
        };
    }

    public function subjectRoute(ApprovalWork $work): ?string
    {
        $subject = $work->subject;

        return match (true) {
            $subject instanceof SourceAuthorizationGrant => route('administration.authorization-grants'),
            $subject instanceof SourceDecision => route('workspace.sources.decisions'),
            $subject instanceof ShaAccount, $subject instanceof ShaBalancingAdjustment => route('workspace.sha.accounts.view', ['shaView' => $subject instanceof ShaBalancingAdjustment ? 'balancing-adjustments' : 'sha-accounts']),
            $subject instanceof ReferenceInput => route('workspace.analytics.indicators.view', ['indicatorView' => 'reference-inputs']),
            $subject instanceof IndicatorContract => route('workspace.analytics.indicators.view', ['indicatorView' => 'contracts']),
            $subject instanceof StatisticalReleasePackage => route('workspace.releases.view', ['releaseView' => 'review-queue']),
            $subject instanceof DisclosureClearance => route('workspace.governance.disclosure-clearances'),
            default => null,
        };
    }

    public function render(): mixed
    {
        abort_unless(auth()->user()?->can('view approval inbox'), 403);

        return $this->view();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Home', 'url' => route('dashboard')], ['label' => 'Governance'], ['label' => 'Approval inbox']]" />
    <x-layout.page-header eyebrow="Governance" title="Approval inbox" description="Review governed work that is awaiting your action or track decisions connected to your work." />

    <div class="max-w-md"><x-data.search-input id="approval-search" wire:model.live.debounce.300ms="search" placeholder="Domain, action, or submitter" /></div>
    <x-ui.panel title="Governance work" description="Approval authority comes from active, action-scoped assignments. Administrative access does not grant approval authority.">
        <x-ui.tabs aria-label="Approval inbox views">
                @foreach ([['awaiting', 'Awaiting my approval'], ['submitted', 'Submitted by me'], ['completed', 'Completed'], ['cancelled', 'Cancelled']] as [$key, $label])
                    <x-ui.tab :href="route('workspace.governance.approvals', ['approvalView' => $key, 'q' => $this->search])" wire:navigate :active="$view === $key">{{ $label }} <span class="text-xs font-normal text-muted">({{ $this->counts[$key] }})</span></x-ui.tab>
                @endforeach
        </x-ui.tabs>
        <x-data.table class="hidden md:block">
            <table class="min-w-full text-left">
                <caption class="sr-only">Approval inbox records</caption>
                <thead class="bg-surface-muted"><tr><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Governed work</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Submitter</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Action</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th scope="col" class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Open</th></tr></thead>
                <tbody class="divide-y divide-border">
                    @forelse ($this->works as $work)
                        <tr wire:key="approval-work-{{ $work->id }}"><td class="px-5 py-4"><p class="font-medium text-foreground">{{ $this->subjectLabel($work) }}</p><p class="mt-1 text-xs text-muted">{{ str($work->work_type)->headline() }} · Submitted {{ $work->created_at?->toFormattedDateString() }}</p></td><td class="px-5 py-4 text-sm text-muted">{{ $work->submittedBy?->name ?? $work->owner?->name ?? 'Unknown' }}</td><td class="px-5 py-4 text-sm text-muted">{{ str($work->action ?? $work->work_type)->replace('_', ' ')->headline() }}</td><td class="px-5 py-4"><x-ui.badge :variant="$work->status === ApprovalWorkStatus::Pending ? 'warning' : ($work->status === ApprovalWorkStatus::Approved ? 'success' : 'neutral')">{{ $work->status?->value ?? 'PENDING' }}</x-ui.badge></td><td class="px-5 py-4 text-right">@if ($url = $this->subjectRoute($work))<x-ui.button size="compact" variant="secondary" :href="$url">Review</x-ui.button>@else<span class="text-xs text-muted">No linked view</span>@endif</td></tr>
                    @empty
                        <x-data.empty-row :colspan="5" title="No approval work in this view" description="Governance records will appear here when governed work is submitted or decided." icon="review" />
                    @endforelse
                </tbody>
            </table>
        </x-data.table>
        <div class="divide-y divide-border md:hidden">
            @forelse ($this->works as $work)
                <article wire:key="mobile-approval-work-{{ $work->id }}" class="space-y-3 p-5"><div class="flex items-start justify-between gap-3"><div><p class="font-medium text-foreground">{{ $this->subjectLabel($work) }}</p><p class="mt-1 text-xs text-muted">{{ $work->submittedBy?->name ?? $work->owner?->name ?? 'Unknown' }} · {{ $work->created_at?->toFormattedDateString() }}</p></div><x-ui.badge :variant="$work->status === ApprovalWorkStatus::Pending ? 'warning' : ($work->status === ApprovalWorkStatus::Approved ? 'success' : 'neutral')">{{ $work->status?->value ?? 'PENDING' }}</x-ui.badge></div><p class="text-xs text-muted">{{ str($work->action ?? $work->work_type)->replace('_', ' ')->headline() }}</p>@if ($url = $this->subjectRoute($work))<x-ui.button size="sm" variant="secondary" :href="$url">Review governed work</x-ui.button>@endif</article>
            @empty
                <x-ui.empty-state title="No approval work in this view" description="Governance records will appear here when governed work is submitted or decided." icon="review" />
            @endforelse
        </div>
        @if ($this->works->hasPages())<nav aria-label="Approval inbox pagination" class="flex items-center justify-between gap-4 border-t border-border px-5 py-4 text-sm sm:px-6"><p class="text-muted">Showing {{ $this->works->firstItem() }}–{{ $this->works->lastItem() }} of {{ $this->works->total() }} records</p><div class="flex items-center gap-2"><x-ui.button type="button" size="sm" variant="secondary" wire:click="previousPage" :disabled="$this->works->onFirstPage()">Previous</x-ui.button><span class="text-xs text-muted">Page {{ $this->works->currentPage() }} of {{ $this->works->lastPage() }}</span><x-ui.button type="button" size="sm" variant="secondary" wire:click="nextPage" :disabled="! $this->works->hasMorePages()">Next</x-ui.button></div></nav>@endif
    </x-ui.panel>
</div>
