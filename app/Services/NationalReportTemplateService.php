<?php

namespace App\Services;

use App\Models\NationalReportTemplate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class NationalReportTemplateService
{
    public function __construct(private readonly PresentationModuleService $modules) {}

    private const REQUIRED_CHAPTERS = ['executive-summary', 'methodology', 'policy-analysis', 'approved-data'];

    private const ALLOWED_QUERIES = ['dashboard.kpi', 'matrix.hc_hp'];

    private const ALLOWED_ANNEX_MATRICES = ['hc_hp', 'hp_hf', 'hc_hf', 'fs_hf', 'fa_hf', 'fp_hp', 'age_hc', 'sex_hc', 'ses_hc', 'dis_hc', 'hk_hp'];

    private const ALLOWED_ANNEX_VALUATIONS = ['local', 'usd', 'che_percent', 'gdp_percent'];

    /** @param array<string, mixed> $attributes */
    public function create(User $manager, array $attributes): NationalReportTemplate
    {
        Gate::forUser($manager)->authorize('manage:national-report-templates');
        $chapters = $attributes['chapters'] ?? [];
        $this->validateChapters($chapters);
        $this->validateAnnexConfiguration($attributes['annex_configuration'] ?? null);

        return NationalReportTemplate::create([...$attributes, 'template_id' => (string) str()->uuid(), 'country_code' => config('health_financing.instance.country_code'), 'status' => 'DRAFT', 'created_by_user_id' => $manager->id]);
    }

    /** @param list<array<string, mixed>> $chapters @param list<array<string, mixed>>|null $annexConfiguration */
    public function createVersion(User $manager, NationalReportTemplate $template, string $version, array $chapters, ?array $annexConfiguration = null): NationalReportTemplate
    {
        Gate::forUser($manager)->authorize('manage:national-report-templates');
        abort_unless($template->country_code === config('health_financing.instance.country_code'), 404);
        $this->validateChapters($chapters);

        return $this->create($manager, ['name' => $template->name, 'version' => $version, 'chapters' => $chapters, 'annex_configuration' => $annexConfiguration ?? $template->annexConfiguration(), 'supersedes_id' => $template->id]);
    }

    public function activate(User $manager, NationalReportTemplate $template): void
    {
        Gate::forUser($manager)->authorize('manage:national-report-templates');
        $this->validateChapters($template->chapters);
        $this->validateAnnexConfiguration($template->annex_configuration);

        DB::transaction(function () use ($template): void {
            NationalReportTemplate::query()->where('country_code', $template->country_code)->where('name', $template->name)->where('id', '<>', $template->id)->where('status', 'ACTIVE')->update(['status' => 'RETIRED']);
            $template->update(['status' => 'ACTIVE', 'activated_at' => now()]);
        });
    }

    /** @param list<array<string, mixed>> $chapters */
    public function updateDraft(User $manager, NationalReportTemplate $template, array $chapters): NationalReportTemplate
    {
        Gate::forUser($manager)->authorize('manage:national-report-templates');
        abort_unless($template->country_code === config('health_financing.instance.country_code'), 404);
        if ($template->status !== 'DRAFT') {
            throw ValidationException::withMessages(['template' => 'Only draft templates can be edited.']);
        }
        $this->validateChapters($chapters);
        $template->update(['chapters' => $chapters]);

        return $template->fresh();
    }

    public function validateChapters(mixed $chapters): void
    {
        if (! is_array($chapters)) {
            throw ValidationException::withMessages(['chapters' => 'Chapters must be an array.']);
        }
        $types = array_column($chapters, 'type');
        if (array_diff(self::REQUIRED_CHAPTERS, $types) !== [] || count($types) !== count(array_unique($types))) {
            throw ValidationException::withMessages(['chapters' => 'Templates require one unique chapter for each approved chapter type.']);
        }
        foreach ($chapters as $chapter) {
            if (! is_array($chapter) || ! in_array($chapter['type'] ?? null, self::REQUIRED_CHAPTERS, true) || trim((string) ($chapter['title'] ?? '')) === '' || str_contains((string) ($chapter['title'] ?? ''), '<')) {
                throw ValidationException::withMessages(['chapters' => 'Chapter titles must be plain text and use an approved chapter type.']);
            }
            foreach ($chapter['blocks'] ?? [] as $block) {
                if (! is_array($block) || ! in_array($block['type'] ?? null, ['narrative', 'data'], true)) {
                    throw ValidationException::withMessages(['chapters' => 'Blocks must be narrative text or approved data queries.']);
                }
                $blockType = $block['type'];
                if ($blockType === 'narrative' && str_contains((string) ($block['content'] ?? ''), '<')) {
                    throw ValidationException::withMessages(['chapters' => 'Narrative blocks must contain plain text only.']);
                }
                if ($blockType === 'data' && ! in_array($block['query'] ?? null, self::ALLOWED_QUERIES, true)) {
                    throw ValidationException::withMessages(['chapters' => 'Data blocks must reference an approved publication query.']);
                }
            }
        }
    }

    public function validateAnnexConfiguration(mixed $configuration): void
    {
        if ($configuration === null) {
            return;
        }
        if (! is_array($configuration) || $configuration === []) {
            throw ValidationException::withMessages(['annex_configuration' => 'Annex configuration must contain at least one matrix.']);
        }
        $orders = [];
        foreach ($configuration as $annex) {
            if (! is_array($annex) || ! in_array($annex['matrix'] ?? null, self::ALLOWED_ANNEX_MATRICES, true) || ! in_array($annex['valuation'] ?? null, self::ALLOWED_ANNEX_VALUATIONS, true) || ! is_int($annex['order'] ?? null) || ! is_int($annex['hierarchy_depth'] ?? null) || $annex['hierarchy_depth'] < 1 || str_contains((string) ($annex['notes'] ?? ''), '<')) {
                throw ValidationException::withMessages(['annex_configuration' => 'Annexes require a supported matrix, valuation, positive hierarchy depth, order, and safe notes.']);
            }
            if (! ($this->modules->matrixViews()[$annex['matrix']] ?? false)) {
                throw ValidationException::withMessages(['annex_configuration' => "The {$annex['matrix']} matrix is not enabled for publication."]);
            }
            if (in_array($annex['order'], $orders, true)) {
                throw ValidationException::withMessages(['annex_configuration' => 'Annex order positions must be unique.']);
            }
            $orders[] = $annex['order'];
        }
    }
}
