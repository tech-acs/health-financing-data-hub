<?php

use App\Models\DataSource;
use App\Models\IchaClassification;
use App\Models\IchaCode;
use App\Models\User;
use App\Services\CrossWalkService;
use Database\Seeders\IchaCodeListSeeder;
use Illuminate\Validation\ValidationException;

test('the SHA 2011 seed contains all four ICHA dimensions with hierarchical codes', function () {
    expect(IchaClassification::query()->pluck('dimension')->sort()->values()->all())->toBe(['FS', 'HC', 'HF', 'HP']);
    expect(IchaCode::query()->where('code', 'HC.5.1.1')->value('parent_code'))->toBe('HC.5.1');
    expect(IchaCode::query()->where('code', 'HP.3.1')->value('level'))->toBe(3);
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
    $reviewer = User::factory()->instanceAdministrator()->create();
    $dataSource = DataSource::factory()->create(['code' => 'IFMIS']);

    $rule = app(CrossWalkService::class)->createRule($reviewer, [
        'source_system' => 'IFMIS',
        'data_source_id' => $dataSource->id,
        'source_label' => 'Government health funding',
        'expenditure_type' => 'CURRENT',
        'icha_dimensions' => ['FS' => 'FS.1'],
        'split_ratio' => 1,
    ]);

    expect($rule->icha_dimensions)->toBe(['FS' => 'FS.1']);
});

test('mapping rules reject codes outside the selected SHA 2011 classification', function () {
    $reviewer = User::factory()->instanceAdministrator()->create();

    expect(fn () => app(CrossWalkService::class)->createRule($reviewer, [
        'source_system' => 'IFMIS',
        'data_source_id' => DataSource::factory()->create(['code' => 'IFMIS'])->id,
        'source_label' => 'Unknown classification value',
        'expenditure_type' => 'CURRENT',
        'icha_dimensions' => ['HC' => 'HC.999'],
        'split_ratio' => 1,
    ]))->toThrow(ValidationException::class);
});
