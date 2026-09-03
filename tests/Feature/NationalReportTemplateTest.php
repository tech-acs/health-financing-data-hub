<?php

use App\Enums\PresentationModule;
use App\Models\NationalReportTemplate;
use App\Models\PresentationModuleFeature;
use App\Models\User;
use App\Services\NationalReportTemplateService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

function reportTemplateChapters(string $summary = 'A governed summary.'): array
{
    return [
        ['type' => 'executive-summary', 'title' => 'Executive summary', 'blocks' => [
            ['type' => 'narrative', 'content' => $summary],
            ['type' => 'data', 'query' => 'dashboard.kpi'],
        ]],
        ['type' => 'methodology', 'title' => 'Methodology', 'blocks' => [['type' => 'narrative', 'content' => 'Approved release evidence only.']]],
        ['type' => 'policy-analysis', 'title' => 'Policy analysis', 'blocks' => [['type' => 'narrative', 'content' => 'Policy context.']]],
        ['type' => 'approved-data', 'title' => 'Approved data', 'blocks' => [['type' => 'data', 'query' => 'matrix.hc_hp']]],
    ];
}

test('a report manager creates a new template version without changing the prior version', function () {
    $administrator = User::factory()->administrator()->create();
    $service = app(NationalReportTemplateService::class);
    $first = $service->create($administrator, ['name' => 'National report', 'version' => 'v1', 'chapters' => reportTemplateChapters()]);
    $service->activate($administrator, $first);
    $second = $service->createVersion($administrator, $first, 'v2', reportTemplateChapters('A revised summary.'));

    expect($first->fresh()->version)->toBe('v1')
        ->and($first->fresh()->chapters[0]['blocks'][0]['content'])->toBe('A governed summary.')
        ->and($second->version)->toBe('v2')
        ->and($second->status)->toBe('DRAFT');
});

test('template validation rejects executable markup and unapproved data queries', function () {
    $administrator = User::factory()->administrator()->create();

    expect(fn () => app(NationalReportTemplateService::class)->create($administrator, [
        'name' => 'Unsafe', 'version' => 'v1', 'chapters' => [['type' => 'executive-summary', 'title' => '<script>alert(1)</script>', 'blocks' => [['type' => 'data', 'query' => 'indicator.raw']]]],
    ]))->toThrow(ValidationException::class);
});

test('only report managers can create templates', function () {
    expect(fn () => app(NationalReportTemplateService::class)->create(User::factory()->create(), [
        'name' => 'National report', 'version' => 'v1', 'chapters' => reportTemplateChapters(),
    ]))->toThrow(AuthorizationException::class);
});

test('template rows are immutable after activation', function () {
    $administrator = User::factory()->administrator()->create();
    $template = app(NationalReportTemplateService::class)->create($administrator, ['name' => 'National report', 'version' => 'v1', 'chapters' => reportTemplateChapters()]);
    app(NationalReportTemplateService::class)->activate($administrator, $template);

    expect(fn () => $template->update(['name' => 'Changed']))->toThrow(LogicException::class);
});

test('a manager can edit a draft before activation', function () {
    $administrator = User::factory()->administrator()->create();
    $service = app(NationalReportTemplateService::class);
    $template = $service->create($administrator, ['name' => 'National report', 'version' => 'v1', 'chapters' => reportTemplateChapters()]);
    $updated = $service->updateDraft($administrator, $template, reportTemplateChapters('Edited before publication.'));

    expect($updated->chapters[0]['blocks'][0]['content'])->toBe('Edited before publication.');
});

test('an activated template preview is explicitly marked as unpublished and versioned', function () {
    [$administrator, $package] = nationalReportFixture();
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::MatrixTables, 'statistical_release_package_id' => $package->id]);
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::NationalReports, 'statistical_release_package_id' => $package->id]);
    $template = app(NationalReportTemplateService::class)->create($administrator, ['name' => 'National report', 'version' => 'v8', 'chapters' => reportTemplateChapters()]);
    app(NationalReportTemplateService::class)->activate($administrator, $template);

    $this->actingAs($administrator)->get(route('administration.report-templates.preview', $template))
        ->assertSuccessful()
        ->assertSee('PREVIEW ONLY: this report has not been published.')
        ->assertSee('Template v8');
});

test('template preview requires an authenticated report manager', function () {
    $template = NationalReportTemplate::factory()->create(['status' => 'ACTIVE']);

    $this->get(route('administration.report-templates.preview', $template))->assertRedirect();
});

test('preview escapes narrative markup instead of rendering executable HTML', function () {
    [$administrator, $package] = nationalReportFixture();
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::MatrixTables, 'statistical_release_package_id' => $package->id]);
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::NationalReports, 'statistical_release_package_id' => $package->id]);
    $template = NationalReportTemplate::factory()->create(['status' => 'ACTIVE', 'version' => 'unsafe-preview', 'chapters' => reportTemplateChapters('<script>alert(1)</script>')]);

    $this->actingAs($administrator)->get(route('administration.report-templates.preview', $template))
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
        ->assertDontSee('<script>alert(1)</script>', false);
});
