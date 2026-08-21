<?php

namespace App\Http\Controllers;

use App\Models\ApprovalWork;
use App\Models\AuthorizationEvent;
use App\Models\DerivedIndicator;
use App\Models\DisclosureClearance;
use App\Models\SimulatorRun;
use App\Models\SourceDecision;
use App\Models\SourceMappingRule;
use App\Models\SourceSubmission;
use App\Services\CurrentReleaseService;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(private readonly CurrentReleaseService $currentReleaseService) {}

    public function __invoke(): View
    {
        $countryCode = config('health_financing.instance.country_code');
        $userId = auth()->id();
        $currentRelease = $this->currentReleaseService->latestPublishedForInstance();
        $currentReleaseIndicatorCount = $currentRelease?->items()->where('output_type', 'derived_indicator')->count() ?? 0;
        $sourceCount = SourceSubmission::query()->where('country_code', $countryCode)->count();
        $verifiedSourceCount = SourceSubmission::query()->where('country_code', $countryCode)->where('status', 'STAGED')->count();
        $indicatorCount = DerivedIndicator::query()->where('country_code', $countryCode)->count();
        $passedIndicatorCount = DerivedIndicator::query()->where('country_code', $countryCode)->where('quality_status', 'PASS')->count();
        $openReviewItems = [
            ['label' => 'Data submissions', 'count' => SourceSubmission::query()->where('country_code', $countryCode)->where('status', 'QUARANTINED')->count(), 'variant' => 'warning', 'url' => route('workspace.sources.index')],
            ['label' => 'Source-of-record decisions', 'count' => SourceDecision::query()->where('country_code', $countryCode)->where('status', 'REVIEW')->count(), 'variant' => 'info', 'url' => route('workspace.sources.decisions')],
            ['label' => 'Disclosure clearances', 'count' => DisclosureClearance::query()->where('country_code', $countryCode)->where('decision', 'PENDING')->count(), 'variant' => 'danger', 'url' => route('workspace.governance.disclosure-clearances')],
            ['label' => 'Mapping review', 'count' => SourceMappingRule::query()->where('country_code', $countryCode)->where('status', 'DRAFT')->count(), 'variant' => 'info', 'url' => route('workspace.sources.crosswalks.view', ['crosswalkView' => 'rules', 'status' => 'DRAFT'])],
        ];
        $myWork = [
            ['label' => 'Approval work you own', 'count' => ApprovalWork::query()->where('country_code', $countryCode)->where('owner_id', $userId)->count(), 'variant' => 'warning', 'url' => route('workspace.sources.decisions')],
            ['label' => 'Quarantined submissions', 'count' => SourceSubmission::query()->where('country_code', $countryCode)->where('submitted_by_user_id', $userId)->where('status', 'QUARANTINED')->count(), 'variant' => 'danger', 'url' => route('workspace.sources.index')],
            ['label' => 'Disclosure reviews', 'count' => DisclosureClearance::query()->where('country_code', $countryCode)->where('reviewer_user_id', $userId)->where('decision', 'PENDING')->count(), 'variant' => 'info', 'url' => route('workspace.governance.disclosure-clearances')],
            ['label' => 'Simulator runs in progress', 'count' => SimulatorRun::query()->where('country_code', $countryCode)->where('submitted_by_user_id', $userId)->whereIn('status', ['QUEUED', 'RUNNING'])->count(), 'variant' => 'info', 'url' => route('workspace.simulator.view', ['simulatorView' => 'status'])],
        ];

        return view('dashboard', [
            'currentRelease' => $currentRelease,
            'currentReleaseIndicatorCount' => $currentReleaseIndicatorCount,
            'sourceCount' => $sourceCount,
            'verifiedSourceCount' => $verifiedSourceCount,
            'qualityCoverage' => $indicatorCount > 0 ? (int) round(($passedIndicatorCount / $indicatorCount) * 100) : 0,
            'openReviewCount' => collect($openReviewItems)->sum('count'),
            'openReviewItems' => $openReviewItems,
            'myWork' => $myWork,
            'activities' => AuthorizationEvent::query()
                ->where('country_code', $countryCode)
                ->latest()
                ->limit(5)
                ->get()
                ->map(fn (AuthorizationEvent $event): array => [
                    'title' => str($event->event_type)->replace('_', ' ')->headline()->toString(),
                    'meta' => 'Authorization · '.$event->created_at?->diffForHumans(),
                    'status' => str($event->event_type)->contains(['revoked', 'expired']) ? 'warning' : 'success',
                ]),
        ]);
    }
}
