<?php

use App\Enums\NationalReportArtifactStatus;
use App\Enums\PresentationAccessLevel;
use App\Enums\PresentationModule;
use App\Enums\ShaAccountStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DerivedIndicator;
use App\Models\DisclosureClearance;
use App\Models\PresentationModuleFeature;
use App\Models\PresentationModuleSetting;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\NationalReportService;
use App\Services\NationalReportTemplateService;
use Illuminate\Support\Facades\Storage;

function nationalReportFixture(): array
{
    $administrator = User::factory()->administrator()->create();
    PresentationModuleSetting::query()->where('module', PresentationModule::ExecutivePolicyDashboard)->update(['access_level' => PresentationAccessLevel::Authenticated]);
    $package = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true, 'version' => 'release-v6']);
    $indicator = DerivedIndicator::factory()->create(['code' => 'OOP_CHE']);
    $account = ShaAccount::factory()->create(['status' => ShaAccountStatus::Approved]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'derived_indicator', 'derived_indicator_id' => $indicator->id, 'sha_account_id' => null]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'sha_account', 'sha_account_id' => $account->id, 'derived_indicator_id' => null]);
    ShaAccountRow::factory()->withCoordinates(['FS' => 'FS.1', 'HF' => 'HF.1', 'HP' => 'HP.1', 'HC' => 'HC.1'])->create(['sha_account_id' => $account->id, 'expenditure_type' => 'CURRENT', 'value' => 100]);
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::ExecutivePolicyDashboard, 'statistical_release_package_id' => $package->id]);
    DisclosureClearance::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'sha_account', 'output_id' => $account->id, 'audience' => 'public', 'decision' => 'CLEARED']);

    return [$administrator, $package];
}

test('authorized administrators can open the report templates page', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get('/administration/report-templates')
        ->assertSuccessful()
        ->assertSee('Versioned report templates');
});

test('an authorized report manager generates an immutable national PDF artifact', function () {
    [$administrator, $package] = nationalReportFixture();
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::MatrixTables, 'statistical_release_package_id' => $package->id]);
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::NationalReports, 'statistical_release_package_id' => $package->id]);
    Storage::fake('local');

    $artifact = app(NationalReportService::class)->generate($administrator);

    expect($artifact->status)->toBe(NationalReportArtifactStatus::Draft)
        ->and($artifact->checksum)->toHaveLength(64)
        ->and($artifact->release_manifest)->toBeArray()
        ->and(Storage::disk('local')->exists($artifact->storage_identity))->toBeTrue();
});

test('a failed report generation records a safe failure artifact', function () {
    Storage::fake('local');
    $administrator = User::factory()->administrator()->create();

    $artifact = app(NationalReportService::class)->generate($administrator);

    expect($artifact->status)->toBe(NationalReportArtifactStatus::Failed)
        ->and($artifact->failure_reason)->toBe('Report generation failed safely.');
});

test('generated artifacts retain the exact template snapshot used at generation', function () {
    [$administrator, $package] = nationalReportFixture();
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::MatrixTables, 'statistical_release_package_id' => $package->id]);
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::NationalReports, 'statistical_release_package_id' => $package->id]);
    Storage::fake('local');
    $template = app(NationalReportTemplateService::class)->create($administrator, ['name' => 'National report', 'version' => 'v7', 'chapters' => [
        ['type' => 'executive-summary', 'title' => 'Executive summary', 'blocks' => [['type' => 'narrative', 'content' => 'Original editorial text.'], ['type' => 'data', 'query' => 'dashboard.kpi']]],
        ['type' => 'methodology', 'title' => 'Methodology', 'blocks' => [['type' => 'narrative', 'content' => 'Methods.']]],
        ['type' => 'policy-analysis', 'title' => 'Policy analysis', 'blocks' => [['type' => 'narrative', 'content' => 'Analysis.']]],
        ['type' => 'approved-data', 'title' => 'Approved data', 'blocks' => [['type' => 'data', 'query' => 'matrix.hc_hp']]],
    ]]);
    app(NationalReportTemplateService::class)->activate($administrator, $template);

    $artifact = app(NationalReportService::class)->generate($administrator, $template->id);
    app(NationalReportTemplateService::class)->activate($administrator, app(NationalReportTemplateService::class)->createVersion($administrator, $template, 'v8', [
        ['type' => 'executive-summary', 'title' => 'Executive summary', 'blocks' => [['type' => 'narrative', 'content' => 'Replacement text.'], ['type' => 'data', 'query' => 'dashboard.kpi']]],
        ['type' => 'methodology', 'title' => 'Methodology', 'blocks' => [['type' => 'narrative', 'content' => 'Methods.']]],
        ['type' => 'policy-analysis', 'title' => 'Policy analysis', 'blocks' => [['type' => 'narrative', 'content' => 'Analysis.']]],
        ['type' => 'approved-data', 'title' => 'Approved data', 'blocks' => [['type' => 'data', 'query' => 'matrix.hc_hp']]],
    ]));
    $artifact->refresh();

    expect($artifact->template_version)->toBe('v7')
        ->and($artifact->template_snapshot['chapters'][0]['blocks'][0]['content'])->toBe('Original editorial text.')
        ->and($artifact->template_snapshot['annex_configuration'][0]['matrix'])->toBe('hc_hp')
        ->and($artifact->national_report_template_id)->toBe($template->id);
});
