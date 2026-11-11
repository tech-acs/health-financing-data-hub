<?php

namespace App\Services;

use App\Enums\ApprovalWorkStatus;
use App\Enums\NationalReportArtifactStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\ApprovalWork;
use App\Models\NationalReportArtifact;
use App\Models\NationalReportLifecycleEvent;
use App\Models\PresentationModuleSetting;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class NationalReportLifecycleService
{
    public function __construct(private readonly ApprovalService $approval, private readonly ReleaseOutputService $outputs) {}

    public function submitForReview(User $actor, NationalReportArtifact $artifact): NationalReportArtifact
    {
        $this->ensureActorScope($actor);
        Gate::forUser($actor)->authorize('submit:national-reports-for-review');

        return DB::transaction(function () use ($actor, $artifact): NationalReportArtifact {
            $artifact = $this->lockedArtifact($artifact);
            $this->transition($artifact, NationalReportArtifactStatus::Draft);
            $work = ApprovalWork::create(['work_type' => 'report', 'owner_id' => $artifact->created_by_user_id, 'country_code' => $artifact->country_code, 'subject_type' => $artifact->getMorphClass(), 'subject_id' => $artifact->id, 'action' => 'approve:report', 'submitted_by_user_id' => $actor->id]);
            $artifact->update(['status' => NationalReportArtifactStatus::Review, 'approval_work_id' => $work->id]);
            $this->record($artifact, $actor, NationalReportArtifactStatus::Draft, NationalReportArtifactStatus::Review);

            return $artifact->refresh();
        });
    }

    public function publish(User $actor, NationalReportArtifact $artifact): NationalReportArtifact
    {
        $this->ensureActorScope($actor);
        Gate::forUser($actor)->authorize('publish:national-reports');
        if ($artifact->approval_work_id === null) {
            throw ValidationException::withMessages(['report' => 'The report has no pending approval work.']);
        }
        $this->approval->check($actor, ['work_id' => $artifact->approval_work_id, 'action' => 'approve:report']);

        return DB::transaction(function () use ($actor, $artifact): NationalReportArtifact {
            $artifact = $this->lockedArtifact($artifact);
            $this->transition($artifact, NationalReportArtifactStatus::Review);
            $this->ensurePublishable($artifact);
            $this->approval->complete($artifact->approvalWork()->firstOrFail(), $actor, ApprovalWorkStatus::Approved);
            $now = now();
            PresentationModuleSetting::query()->where('module', 'national-reports')->lockForUpdate()->firstOrFail();
            $current = NationalReportArtifact::query()->where('country_code', $artifact->country_code)->where('status', NationalReportArtifactStatus::Published)->lockForUpdate()->get();
            $artifact->update(['status' => NationalReportArtifactStatus::Published, 'published_by_user_id' => $actor->id, 'published_at' => $now]);
            $this->record($artifact, $actor, NationalReportArtifactStatus::Review, NationalReportArtifactStatus::Published, effectiveAt: $now);
            foreach ($current as $previous) {
                $previous->update(['status' => NationalReportArtifactStatus::Superseded]);
                $this->record($previous, $actor, NationalReportArtifactStatus::Published, NationalReportArtifactStatus::Superseded, 'Superseded by a newer national report.', $artifact->id, $now);
            }

            return $artifact->refresh();
        });
    }

    public function withdraw(User $actor, NationalReportArtifact $artifact, string $reason): NationalReportArtifact
    {
        $this->ensureActorScope($actor);
        Gate::forUser($actor)->authorize('withdraw:national-reports');
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A withdrawal reason is required.']);
        }

        return DB::transaction(function () use ($actor, $artifact, $reason): NationalReportArtifact {
            $artifact = $this->lockedArtifact($artifact);
            $this->transition($artifact, NationalReportArtifactStatus::Published);
            $artifact->update(['status' => NationalReportArtifactStatus::Withdrawn, 'withdrawn_by_user_id' => $actor->id, 'withdrawn_at' => now()]);
            $this->record($artifact, $actor, NationalReportArtifactStatus::Published, NationalReportArtifactStatus::Withdrawn, $reason);

            return $artifact->refresh();
        });
    }

    /** @return array<int, NationalReportArtifact> */
    public function published(): array
    {
        return NationalReportArtifact::query()->where('country_code', config('health_financing.instance.country_code'))->where('status', NationalReportArtifactStatus::Published)->latest('published_at')->limit(10)->get()->filter($this->artifactIsEligible(...))->values()->all();
    }

    /** @return array<int, NationalReportArtifact> */
    public function workflow(User $actor): array
    {
        $this->ensureActorScope($actor);
        Gate::forUser($actor)->authorize('view:national-report-history');

        return NationalReportArtifact::query()->where('country_code', config('health_financing.instance.country_code'))->whereIn('status', [NationalReportArtifactStatus::Draft, NationalReportArtifactStatus::Review])->latest()->limit(10)->get()->all();
    }

    /** @return array<int, NationalReportLifecycleEvent> */
    public function history(User $actor): array
    {
        $this->ensureActorScope($actor);
        Gate::forUser($actor)->authorize('view:national-report-history');

        return NationalReportLifecycleEvent::query()->where('country_code', config('health_financing.instance.country_code'))->with(['artifact', 'actor'])->latest('effective_at')->limit(100)->get()->all();
    }

    public function canDownload(?User $actor, NationalReportArtifact $artifact): bool
    {
        return $this->artifactIsEligible($artifact) && ($actor === null || $actor->country_code === config('health_financing.instance.country_code'));
    }

    public function download(?User $actor, int $artifactId): BinaryFileResponse
    {
        $artifact = NationalReportArtifact::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($artifactId);
        abort_unless($this->canDownload($actor, $artifact), 404);
        $path = Storage::disk('local')->path((string) $artifact->storage_identity);
        abort_unless(is_file($path), 404);

        return response()->download($path, 'national-report-'.$artifact->report_id.'.pdf', ['Content-Type' => 'application/pdf']);
    }

    private function ensurePublishable(NationalReportArtifact $artifact): void
    {
        if (! $this->artifactContentIsIntact($artifact) || $this->eligibleRelease($artifact) === null) {
            throw ValidationException::withMessages(['report' => 'The report requires an eligible release, complete checksum, successful generation, and release manifest before publication.']);
        }
    }

    private function artifactIsEligible(NationalReportArtifact $artifact): bool
    {
        return $artifact->country_code === config('health_financing.instance.country_code')
            && $artifact->getRawOriginal('status') === NationalReportArtifactStatus::Published->value
            && $this->artifactContentIsIntact($artifact)
            && $this->eligibleRelease($artifact) !== null;
    }

    private function artifactContentIsIntact(NationalReportArtifact $artifact): bool
    {
        if ($artifact->generated_at === null || empty($artifact->release_manifest) || $artifact->checksum === null || ! preg_match('/^[a-f0-9]{64}$/', $artifact->checksum) || $artifact->storage_identity === null) {
            return false;
        }
        $path = Storage::disk('local')->path($artifact->storage_identity);

        return is_file($path) && hash_file('sha256', $path) === $artifact->checksum;
    }

    private function eligibleRelease(NationalReportArtifact $artifact): ?StatisticalReleasePackage
    {
        return StatisticalReleasePackage::query()->whereKey($artifact->statistical_release_package_id)->where('country_code', $artifact->country_code)->where('status', StatisticalReleasePackageStatus::Approved)->where('is_current', true)->lockForUpdate()->get()->first(function (StatisticalReleasePackage $package) use ($artifact): bool {
            return $package->getAttribute('dependency_manifest') === $artifact->release_manifest
                && $this->outputs->canPresent($package, 'export');
        });
    }

    private function lockedArtifact(NationalReportArtifact $artifact): NationalReportArtifact
    {
        return NationalReportArtifact::query()->where('country_code', config('health_financing.instance.country_code'))->lockForUpdate()->findOrFail($artifact->id);
    }

    private function transition(NationalReportArtifact $artifact, NationalReportArtifactStatus $expected): void
    {
        if ($artifact->getRawOriginal('status') !== $expected->value) {
            throw ValidationException::withMessages(['report' => "Only {$expected->value} reports can be transitioned from this action."]);
        }
    }

    private function ensureActorScope(User $actor): void
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code'), 403, 'This report action is outside the configured country scope.');
    }

    private function record(NationalReportArtifact $artifact, User $actor, NationalReportArtifactStatus $from, NationalReportArtifactStatus $to, ?string $reason = null, ?int $replacement = null, ?CarbonInterface $effectiveAt = null): void
    {
        NationalReportLifecycleEvent::create(['national_report_artifact_id' => $artifact->id, 'actor_user_id' => $actor->id, 'country_code' => $artifact->country_code, 'from_status' => $from, 'to_status' => $to, 'reason' => $reason, 'affected_scope' => ['country_code' => $artifact->country_code, 'report_type' => 'national'], 'replacement_artifact_id' => $replacement, 'effective_at' => $effectiveAt ?? now()]);
    }
}
