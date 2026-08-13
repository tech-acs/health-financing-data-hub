<?php

namespace App\Livewire;

use App\Enums\DisclosureClearanceDecision;
use App\Models\DerivedIndicator;
use App\Models\DisclosureClearance;
use App\Services\DisclosureClearanceService;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Component;

class DisclosureClearanceWorkspace extends Component
{
    public string $audience = 'private';

    public string $reReviewAt = '';

    public ?string $message = null;

    public bool $sourceTermsAllowed = false;

    public array $assessment = ['re_identification' => '', 'small_cell' => '', 'geography' => '', 'uniqueness' => '', 'sensitive_group' => '', 'differencing' => '', 'package_combination' => '', 'audience' => '', 'source_terms' => ''];

    private DisclosureClearanceService $clearanceService;

    public function boot(DisclosureClearanceService $clearanceService): void
    {
        $this->clearanceService = $clearanceService;
    }

    public function create(int $indicatorId): void
    {
        $indicator = DerivedIndicator::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($indicatorId);
        $this->clearanceService->create(auth()->user(), ['artifact_type' => $indicator->restricted_artifact_type ?? 'derived_indicator', 'artifact_id' => $indicator->restricted_artifact_id ?? $indicator->id, 'output_type' => 'derived_indicator', 'output_id' => $indicator->id, 'audience' => $this->audience, 'assessment' => $this->assessment, 'source_terms' => ['publication_allowed' => $this->sourceTermsAllowed], 'manifest_linkage' => ['derived_indicator_id' => $indicator->derived_indicator_id, 'version' => $indicator->result_version]]);
        $this->message = 'Disclosure clearance review created.';
    }

    public function decide(int $clearanceId, string $decision): void
    {
        if (! in_array($decision, array_column(DisclosureClearanceDecision::cases(), 'value'), true)) {
            throw ValidationException::withMessages(['decision' => 'The disclosure decision is invalid.']);
        }
        $clearance = DisclosureClearance::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($clearanceId);
        $this->clearanceService->decide($clearance, auth()->user(), DisclosureClearanceDecision::from($decision), ['method' => $decision === 'GENERALIZED' ? 'Aggregate to national geography.' : null], ['statement' => $decision === 'CLEARED' ? null : 'Output transformed or withheld pending safe disclosure.'], $this->reReviewAt ?: null);
        $this->message = 'Disclosure clearance decision recorded.';
    }

    public function render(): View
    {
        $this->authorize('viewAny', DisclosureClearance::class);

        return view('livewire.disclosure-clearance-workspace', [
            'clearances' => DisclosureClearance::query()->with('reviewer')->where('country_code', config('health_financing.instance.country_code'))->latest()->limit(100)->get(),
            'restrictedIndicators' => DerivedIndicator::query()->where('country_code', config('health_financing.instance.country_code'))->where('is_restricted', true)->latest()->limit(100)->get(),
        ]);
    }
}
