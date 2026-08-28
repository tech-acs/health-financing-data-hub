<?php

use App\Models\ApprovalWork;
use App\Models\AuthorizationEvent;
use App\Models\DerivedIndicator;
use App\Models\DisclosureClearance;
use App\Models\SimulatorRun;
use App\Models\SourceDecision;
use App\Models\SourceMappingRule;
use App\Models\SourceSubmission;
use App\Services\CurrentReleaseService;
use Illuminate\Support\Collection;
use Livewire\Component;

new class extends Component
{
    public ?\App\Models\StatisticalReleasePackage $currentRelease = null;

    public int $currentReleaseIndicatorCount = 0;

    public int $sourceCount = 0;

    public int $verifiedSourceCount = 0;

    public int $qualityCoverage = 0;

    public int $openReviewCount = 0;

    public array $openReviewItems = [];

    public array $myWork = [];

    public Collection $activities;

    public function mount(CurrentReleaseService $currentReleaseService): void
    {
        $countryCode = config('health_financing.instance.country_code');
        $userId = auth()->id();
        $this->currentRelease = $currentReleaseService->latestPublishedForInstance();
        $this->currentReleaseIndicatorCount = $this->currentRelease?->items()->where('output_type', 'derived_indicator')->count() ?? 0;
        $this->sourceCount = SourceSubmission::query()->where('country_code', $countryCode)->count();
        $this->verifiedSourceCount = SourceSubmission::query()->where('country_code', $countryCode)->where('status', 'STAGED')->count();
        $indicatorCount = DerivedIndicator::query()->where('country_code', $countryCode)->count();
        $passedIndicatorCount = DerivedIndicator::query()->where('country_code', $countryCode)->where('quality_status', 'PASS')->count();
        $this->openReviewItems = [
            ['label' => 'Data submissions', 'count' => SourceSubmission::query()->where('country_code', $countryCode)->where('status', 'QUARANTINED')->count(), 'variant' => 'warning', 'url' => route('workspace.sources.index')],
            ['label' => 'Source-of-record decisions', 'count' => SourceDecision::query()->where('country_code', $countryCode)->where('status', 'REVIEW')->count(), 'variant' => 'info', 'url' => route('workspace.sources.decisions')],
            ['label' => 'Disclosure clearances', 'count' => DisclosureClearance::query()->where('country_code', $countryCode)->where('decision', 'PENDING')->count(), 'variant' => 'danger', 'url' => route('workspace.governance.disclosure-clearances')],
            ['label' => 'Mapping review', 'count' => SourceMappingRule::query()->where('country_code', $countryCode)->where('status', 'DRAFT')->count(), 'variant' => 'info', 'url' => route('workspace.sources.crosswalks.view', ['crosswalkView' => 'rules', 'status' => 'DRAFT'])],
        ];
        $this->openReviewCount = collect($this->openReviewItems)->sum('count');
        $this->myWork = [
            ['label' => 'Approval work you own', 'count' => ApprovalWork::query()->where('country_code', $countryCode)->where('owner_id', $userId)->count(), 'variant' => 'warning', 'url' => route('workspace.sources.decisions')],
            ['label' => 'Quarantined submissions', 'count' => SourceSubmission::query()->where('country_code', $countryCode)->where('submitted_by_user_id', $userId)->where('status', 'QUARANTINED')->count(), 'variant' => 'danger', 'url' => route('workspace.sources.index')],
            ['label' => 'Disclosure reviews', 'count' => DisclosureClearance::query()->where('country_code', $countryCode)->where('reviewer_user_id', $userId)->where('decision', 'PENDING')->count(), 'variant' => 'info', 'url' => route('workspace.governance.disclosure-clearances')],
            ['label' => 'Simulator runs in progress', 'count' => SimulatorRun::query()->where('country_code', $countryCode)->where('submitted_by_user_id', $userId)->whereIn('status', ['QUEUED', 'RUNNING'])->count(), 'variant' => 'info', 'url' => route('workspace.simulator.view', ['simulatorView' => 'status'])],
        ];
        $this->qualityCoverage = $indicatorCount > 0 ? (int) round(($passedIndicatorCount / $indicatorCount) * 100) : 0;
        $this->activities = AuthorizationEvent::query()
            ->where('country_code', $countryCode)
            ->latest()
            ->limit(5)
            ->get()
            ->map(fn (AuthorizationEvent $event): array => [
                'title' => str($event->event_type)->replace('_', ' ')->headline()->toString(),
                'meta' => 'Authorization · '.$event->created_at?->diffForHumans(),
                'status' => str($event->event_type)->contains(['revoked', 'expired']) ? 'warning' : 'success',
            ]);
    }
};

?>

<div>
    <x-layout.page-header eyebrow="Health Financing Data Hub" title="Workspace overview" description="A clear view of the current release, data quality, and work that needs attention.">
        <x-slot name="actions"><x-ui.button variant="secondary"><x-ui.icon name="download" size="4" /> Export summary</x-ui.button></x-slot>
    </x-layout.page-header>

    <div class="mt-7 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-data.metric-card label="Current release" :value="$currentRelease?->version ?? 'Not published'" :change="$currentRelease ? 'Updated '.$currentRelease->updated_at?->toFormattedDateString() : 'No approved current package'" />
        <x-data.metric-card label="Source datasets in catalogue" :value="(string) $sourceCount" :change="$verifiedSourceCount.' staged and verified'" />
        <x-data.metric-card label="Quality coverage" :value="$qualityCoverage.'%'" change="Derived indicators passing quality checks" />
        <x-data.metric-card label="Open review items" :value="(string) $openReviewCount" change="Across active review queues" />
    </div>

    <div class="mt-7 grid gap-6 xl:grid-cols-[1.4fr_1fr]">
        <x-ui.panel title="Current release summary" :description="$currentRelease ? 'Statistical release '.$currentRelease->version.' · Updated '.$currentRelease->updated_at?->toFormattedDateString() : 'No approved current statistical release'">
            <div class="grid gap-5 sm:grid-cols-3">
                <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Indicators</p><p class="mt-2 text-xl font-semibold text-foreground">{{ $currentReleaseIndicatorCount }}</p><p class="mt-1 text-xs text-muted">Included in current release</p></div>
                <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Coverage</p><p class="mt-2 text-xl font-semibold text-foreground">{{ $currentRelease?->reference_period ?? '—' }}</p><p class="mt-1 text-xs text-muted">Reference period</p></div>
                <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Assurance</p><p class="mt-2"><x-ui.status-indicator :status="$currentRelease ? 'success' : 'warning'" :label="$currentRelease ? 'Approved current release' : 'Release required'" /></p><p class="mt-1 text-xs text-muted">{{ $currentRelease ? 'Ready for governed use' : 'Assemble and approve a package' }}</p></div>
            </div>
            <div class="mt-6 border-t border-border pt-5"><a href="{{ route('workspace.releases.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm font-semibold text-primary hover:text-primary-strong">View release details <x-ui.icon name="arrow-right" size="4" /></a></div>
        </x-ui.panel>
        <x-ui.panel title="Data-quality summary" description="Across active release inputs">
            <div class="space-y-4">
                @foreach ([['label' => 'Quality pass rate', 'value' => $qualityCoverage], ['label' => 'Source-dataset staging', 'value' => $sourceCount > 0 ? (int) round(($verifiedSourceCount / $sourceCount) * 100) : 0], ['label' => 'Release readiness', 'value' => $currentRelease ? 100 : 0]] as $quality)
                    <div><div class="mb-1.5 flex justify-between text-sm"><span class="text-foreground">{{ $quality['label'] }}</span><span class="font-semibold text-foreground">{{ $quality['value'] }}%</span></div><progress max="100" value="{{ $quality['value'] }}" aria-label="{{ $quality['label'] }}" class="h-1.5 w-full accent-primary"></progress></div>
                @endforeach
            </div>
        </x-ui.panel>
    </div>

    <div class="mt-6 grid gap-6 xl:grid-cols-[1.4fr_1fr]">
        <x-ui.panel title="Recent activity" description="Latest changes across the workspace">
            <div class="divide-y divide-border">
                @forelse ($activities as $activity)
                    <div class="flex gap-3 py-4 first:pt-0 last:pb-0">
                        @if ($activity['status'] === 'success')<span class="mt-1.5 size-2 shrink-0 rounded-full bg-success" aria-hidden="true"></span>@elseif ($activity['status'] === 'info')<span class="mt-1.5 size-2 shrink-0 rounded-full bg-info" aria-hidden="true"></span>@else<span class="mt-1.5 size-2 shrink-0 rounded-full bg-warning" aria-hidden="true"></span>@endif
                        <div><p class="text-sm font-medium text-foreground">{{ $activity['title'] }}</p><p class="mt-1 text-xs text-muted">{{ $activity['meta'] }}</p></div>
                    </div>
                @empty
                    <x-ui.empty-state title="No authorization activity yet" description="Recent approval decisions and audit events will appear here." icon="governance" />
                @endforelse
            </div>
        </x-ui.panel>
        <x-ui.panel title="My work" description="Items connected to your account and current review responsibilities">
            <div class="space-y-3">@foreach ($myWork as $item)<a href="{{ $item['url'] }}" wire:navigate class="-mx-2 flex items-center justify-between gap-3 rounded-md px-2 py-2 hover:bg-surface-muted"><span class="text-sm text-foreground">{{ $item['label'] }}</span><x-ui.badge :variant="$item['variant']">{{ $item['count'] }} open</x-ui.badge></a>@endforeach</div>
            <div class="mt-5 border-t border-border pt-4"><a href="{{ route('workspace.governance.disclosure-clearances') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm font-semibold text-primary hover:text-primary-strong">View team queues <x-ui.icon name="arrow-right" size="4" /></a></div>
        </x-ui.panel>
    </div>
</div>
