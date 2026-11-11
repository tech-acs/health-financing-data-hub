<?php

namespace App\Services;

use App\Enums\PresentationModule;
use App\Models\NationalReportArtifact;
use App\Models\NationalReportTemplate;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class NationalReportService
{
    public function __construct(private readonly PresentationEvidenceService $evidence, private readonly PolicyDashboardService $dashboard, private readonly MatrixTableService $matrix, private readonly NationalReportTemplateService $templates, private readonly NationalReportRenderer $renderer, private readonly ReleaseOutputService $outputs) {}

    public function generate(User $user, ?int $templateId = null): NationalReportArtifact
    {
        abort_unless($user->country_code === config('health_financing.instance.country_code'), 403, 'This report action is outside the configured country scope.');
        Gate::forUser($user)->authorize('generate:national-reports');
        $template = $this->template($user, $templateId);
        $composition = $this->compose($user, $template);
        $releaseEvidence = $composition['releaseEvidence'];
        $dashboard = $composition['dashboard'];
        $annexes = $composition['annexes'];
        $matrix = $composition['matrix'];
        $release = $composition['release'];
        $reportId = (string) Str::uuid();
        $storageIdentity = 'reports/'.$reportId.'.pdf';
        $artifactAttributes = ['report_id' => $reportId, 'country_code' => config('health_financing.instance.country_code'), 'statistical_release_package_id' => $release?->id, 'national_report_template_id' => $template->id, 'release_manifest' => $release?->getAttribute('dependency_manifest') ?? [], 'template_version' => $template->version, 'template_snapshot' => ['chapters' => $template->chapters, 'annex_configuration' => $template->annexConfiguration()], 'checksum' => null, 'created_by_user_id' => $user->id, 'status' => 'GENERATING', 'storage_identity' => $storageIdentity, 'failure_reason' => null, 'generated_at' => null];

        try {
            if (! $releaseEvidence->available || ! $dashboard->available || ! $matrix->available || $release === null || $dashboard->release?->id !== $release->id || $matrix->package?->id !== $release->id || ! $this->outputs->canPresent($release, 'export')) {
                throw new \RuntimeException('The selected release does not contain all required report outputs.');
            }
            $html = view('pages.presentation.national-report', compact('dashboard', 'matrix', 'annexes', 'release', 'template'))->render();
            $artifactAttributes['checksum'] = $this->renderer->render($html, $reportId, $storageIdentity);
            $artifactAttributes['status'] = 'DRAFT';
            $artifactAttributes['generated_at'] = now();
        } catch (\Throwable $exception) {
            $artifactAttributes['status'] = 'FAILED';
            $artifactAttributes['failure_reason'] = 'Report generation failed safely.';
            Log::error('National report generation failed.', ['report_id' => $reportId, 'exception' => $exception->getMessage()]);
            Storage::disk('local')->delete($storageIdentity);
        }

        return NationalReportArtifact::create($artifactAttributes);
    }

    public function preview(User $user, NationalReportTemplate $template): View
    {
        Gate::forUser($user)->authorize('manage:national-report-templates');
        abort_unless($template->country_code === config('health_financing.instance.country_code'), 404);
        $composition = $this->compose($user, $template);
        $releaseEvidence = $composition['releaseEvidence'];
        abort_unless($releaseEvidence->available && $releaseEvidence->package !== null, 404, $releaseEvidence->reason);
        $dashboard = $composition['dashboard'];
        $annexes = $composition['annexes'];
        $matrix = $composition['matrix'];
        abort_unless($dashboard->available && $matrix->available, 404);
        $release = $composition['release'];

        return view('pages.presentation.national-report', compact('dashboard', 'matrix', 'annexes', 'release', 'template'))->with('preview', true);
    }

    private function template(User $user, ?int $templateId): NationalReportTemplate
    {
        if ($templateId !== null) {
            return NationalReportTemplate::query()->where('status', 'ACTIVE')->findOrFail($templateId);
        }

        $template = NationalReportTemplate::query()->where('status', 'ACTIVE')->latest('activated_at')->first();
        if ($template !== null) {
            return $template;
        }

        $template = $this->templates->create($user, ['name' => 'National report', 'version' => 'v1', 'chapters' => [
            ['type' => 'executive-summary', 'title' => 'Executive summary', 'blocks' => [['type' => 'narrative', 'content' => 'The approved release provides the following evidence.'], ['type' => 'data', 'query' => 'dashboard.kpi']]],
            ['type' => 'methodology', 'title' => 'Methodology', 'blocks' => [['type' => 'narrative', 'content' => 'This report presents approved statistical release evidence.']]],
            ['type' => 'policy-analysis', 'title' => 'Policy analysis', 'blocks' => [['type' => 'narrative', 'content' => 'Policy analysis is provided by the report manager.']]],
            ['type' => 'approved-data', 'title' => 'Approved data', 'blocks' => [['type' => 'data', 'query' => 'matrix.hc_hp']]],
        ]]);
        $this->templates->activate($user, $template);

        return $template->fresh();
    }

    /** @return array<string, mixed> */
    private function compose(User $user, NationalReportTemplate $template): array
    {
        $releaseEvidence = $this->evidence->resolve($user, PresentationModule::NationalReports);
        $dashboard = $this->dashboard->dashboard($user);
        $annexes = collect($template->annexConfiguration())->sortBy('order')->map(fn (array $annex): array => ['configuration' => $annex, 'grid' => $this->matrix->grid($user, $annex['matrix'], $annex['valuation'], $releaseEvidence->package?->version)])->values()->all();
        $matrix = $annexes[0]['grid'] ?? $this->matrix->grid($user);

        return compact('releaseEvidence', 'dashboard', 'annexes', 'matrix') + ['release' => $releaseEvidence->package ?? $dashboard->release];
    }
}
