<?php

use App\Models\BuiltInPipelineRun;
use App\Models\DataSource;
use App\Models\ExchangeDataset;
use App\Models\IchaClassification;
use App\Models\IchaCode;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\CrossWalkService;
use Database\Seeders\IchaCodeListSeeder;
use Illuminate\Validation\ValidationException;

test('the SHA 2011 seed contains core and extended classifications with hierarchical codes', function () {
    expect(IchaClassification::query()->distinct()->pluck('dimension')->sort()->values()->all())->toBe(['AGE', 'DIS', 'FA', 'FP', 'FS', 'HC', 'HF', 'HK', 'HP', 'SES', 'SEX']);
    expect(IchaCode::query()->where('code', 'HC.5.1.1')->value('parent_code'))->toBe('HC.5.1');
    expect(IchaCode::query()->where('code', 'HP.3.1')->value('level'))->toBe(2);
});

test('the ICHA seed is idempotent and preserves provenance metadata', function () {
    $before = IchaCode::query()->count();

    $this->seed(IchaCodeListSeeder::class);

    expect(IchaCode::query()->count())->toBe($before)
        ->and(IchaClassification::query()->where('dimension', 'HC')->value('source_uri'))->toContain('dst.dk')
        ->and(IchaClassification::query()->where('dimension', 'FS')->value('source_uri'))->toContain('international-classification-of-health-accounts-sha-2011.xlsx')
        ->and(IchaClassification::query()->where('dimension', 'FS')->value('verification_status'))->toBe('VERIFIED')
        ->and(IchaCode::query()->where('code', 'FS.7.2.1.1')->value('title'))->toBe('Direct bilateral aid in goods')
        ->and(IchaCode::query()->where('code', 'FS.RI.1.1')->exists())->toBeFalse();
});

test('verified FS codes can be used in a mapping rule', function () {
    expect(WarehouseDatasetVersion::query()->count())->toBe(0)
        ->and(BuiltInPipelineRun::query()->count())->toBe(0)
        ->and(ExchangeDataset::query()->count())->toBe(0);

    $reviewer = User::factory()->administrator()->create();
    $dataSource = DataSource::factory()->create(['code' => 'IFMIS']);

    $rule = app(CrossWalkService::class)->createRule($reviewer, [
        'source_system' => 'IFMIS',
        'data_source_id' => $dataSource->id,
        'source_label' => 'Government health funding',
        'expenditure_type' => 'CURRENT',
        'icha_dimensions' => ['FS' => 'FS.1'],
        'icha_classification_versions' => ['FS' => 'SHA-2011'],
        'split_ratio' => 1,
    ]);

    expect($rule->icha_dimensions)->toBe(['FS' => 'FS.1'])
        ->and($rule->icha_classification_versions)->toBe(['FS' => 'SHA-2011']);
});

test('disease mappings explicitly target either adapted GBD or ICD-10 classifications', function (string $sourceLabel, string $targetCode, string $targetVersion) {
    $reviewer = User::factory()->administrator()->create();
    $dataSource = DataSource::factory()->create(['code' => 'HIS']);

    $rule = app(CrossWalkService::class)->createRule($reviewer, [
        'source_system' => 'HIS',
        'data_source_id' => $dataSource->id,
        'source_label' => $sourceLabel,
        'expenditure_type' => 'CURRENT',
        'icha_dimensions' => ['DIS' => $targetCode],
        'icha_classification_versions' => ['DIS' => $targetVersion],
        'source_classification' => 'ICD-10',
        'source_classification_version' => '2004',
        'split_ratio' => 1,
    ]);

    expect($rule->icha_dimensions)->toBe(['DIS' => $targetCode])
        ->and($rule->icha_classification_versions)->toBe(['DIS' => $targetVersion])
        ->and($rule->source_classification)->toBe('ICD-10')
        ->and($rule->source_classification_version)->toBe('2004');
})->with([
    'adapted GBD target' => ['Cardiovascular programme', 'GBD.2.7', 'SHA-2011-GBD'],
    'ICD-10 chapter target' => ['Circulatory diagnosis', 'ICD10.IX', 'ICD-10-2004-CHAPTERS'],
]);

test('mapping rules reject codes outside the selected SHA 2011 classification', function () {
    $reviewer = User::factory()->administrator()->create();

    expect(fn () => app(CrossWalkService::class)->createRule($reviewer, [
        'source_system' => 'IFMIS',
        'data_source_id' => DataSource::factory()->create(['code' => 'IFMIS'])->id,
        'source_label' => 'Unknown classification value',
        'expenditure_type' => 'CURRENT',
        'icha_dimensions' => ['HC' => 'HC.999'],
        'icha_classification_versions' => ['HC' => 'SHA-2011'],
        'split_ratio' => 1,
    ]))->toThrow(ValidationException::class);
});
