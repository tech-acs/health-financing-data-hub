<?php

use App\Models\User;
use App\Services\NationalReportTemplateService;
use Illuminate\Validation\ValidationException;

function matrixAnnexTemplateChapters(): array
{
    return [
        ['type' => 'executive-summary', 'title' => 'Executive summary', 'blocks' => [['type' => 'narrative', 'content' => 'Summary.'], ['type' => 'data', 'query' => 'dashboard.kpi']]],
        ['type' => 'methodology', 'title' => 'Methodology', 'blocks' => [['type' => 'narrative', 'content' => 'Methods.']]],
        ['type' => 'policy-analysis', 'title' => 'Policy analysis', 'blocks' => [['type' => 'narrative', 'content' => 'Analysis.']]],
        ['type' => 'approved-data', 'title' => 'Approved data', 'blocks' => [['type' => 'data', 'query' => 'matrix.hc_hp']]],
    ];
}

test('a report template stores ordered matrix annex configuration', function () {
    $administrator = User::factory()->administrator()->create();
    $template = app(NationalReportTemplateService::class)->create($administrator, [
        'name' => 'National report', 'version' => 'v9', 'chapters' => matrixAnnexTemplateChapters(),
        'annex_configuration' => [
            ['matrix' => 'hp_hf', 'order' => 2, 'hierarchy_depth' => 3, 'valuation' => 'usd', 'notes' => 'Provider annex.'],
            ['matrix' => 'hc_hp', 'order' => 1, 'hierarchy_depth' => 2, 'valuation' => 'local', 'notes' => 'Core annex.'],
        ],
    ]);

    expect($template->annexConfiguration())->toHaveCount(2)
        ->and($template->annexConfiguration()[0]['matrix'])->toBe('hp_hf')
        ->and($template->annexConfiguration()[1]['order'])->toBe(1);
});

test('annex configuration rejects unsupported matrices, valuations, and depths', function () {
    $administrator = User::factory()->administrator()->create();

    expect(fn () => app(NationalReportTemplateService::class)->create($administrator, [
        'name' => 'Invalid', 'version' => 'v1', 'chapters' => matrixAnnexTemplateChapters(),
        'annex_configuration' => [['matrix' => 'unsupported', 'order' => 1, 'hierarchy_depth' => 0, 'valuation' => 'bitcoin', 'notes' => 'Nope.']],
    ]))->toThrow(ValidationException::class);
});

test('annex configuration rejects duplicate order positions', function () {
    $administrator = User::factory()->administrator()->create();

    expect(fn () => app(NationalReportTemplateService::class)->create($administrator, [
        'name' => 'Invalid', 'version' => 'v1', 'chapters' => matrixAnnexTemplateChapters(),
        'annex_configuration' => [
            ['matrix' => 'hc_hp', 'order' => 1, 'hierarchy_depth' => 2, 'valuation' => 'local', 'notes' => 'One.'],
            ['matrix' => 'hp_hf', 'order' => 1, 'hierarchy_depth' => 2, 'valuation' => 'local', 'notes' => 'Two.'],
        ],
    ]))->toThrow(ValidationException::class);
});
