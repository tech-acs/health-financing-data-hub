<?php

use App\Models\IchaClassification;
use App\Models\IchaCode;
use Database\Seeders\IchaCodeListSeeder;

test('the verified catalogue contains the three core and six extended classification groups', function () {
    $classifications = IchaClassification::query()->where('verification_status', 'VERIFIED')->get();

    expect($classifications->where('framework_role', 'CORE')->pluck('dimension')->sort()->values()->all())
        ->toBe(['HC', 'HF', 'HP'])
        ->and($classifications->where('framework_role', 'EXTENDED')->pluck('classification_group')->unique()->sort()->values()->all())
        ->toBe(['BENEFICIARY_CHARACTERISTICS', 'BENEFICIARY_DISEASE', 'CAPITAL', 'FACTOR_PROVISION', 'FINANCING_AGENT', 'REVENUE']);
});

test('extended classifications use authoritative SHA categories and are idempotent', function () {
    $before = IchaCode::query()->count();

    $this->seed(IchaCodeListSeeder::class);

    expect(IchaCode::query()->count())->toBe($before)
        ->and(IchaCode::query()->where('code', 'FA.1.1.1')->value('title'))->toBe('Ministry of Health')
        ->and(IchaCode::query()->where('code', 'FP.3.2.1')->value('title'))->toBe('Pharmaceuticals')
        ->and(IchaCode::query()->where('code', 'HK.1.1.2.1')->value('title'))->toBe('Medical equipment')
        ->and(IchaCode::query()->where('code', 'GBD.2.7')->value('title'))->toBe('Cardiovascular diseases')
        ->and(IchaCode::query()->where('code', 'AGE.95+')->value('title'))->toBe('95 years and over')
        ->and(IchaCode::query()->where('code', 'FS.1')->value('source_reference'))->toBe('SHA 2011 Table 8.2')
        ->and(IchaCode::query()->where('code', 'FA.1')->value('source_reference'))->toBe('SHA 2011 Annex D, Table D.1.1')
        ->and(IchaCode::query()->where('code', 'FP.1')->value('source_reference'))->toBe('SHA 2011 Tables 9.1 and 9.2')
        ->and(IchaCode::query()->whereIn('code', ['FS.6.nec', 'FS.7.2.nec', 'FS.nec'])->exists())->toBeFalse()
        ->and(IchaCode::query()->where('code', 'GBD.2.7')->value('source_reference'))->toBe('SHA 2011 Table 10.1; ICD-10 I00-I99')
        ->and(IchaCode::query()->where('code', 'GBD.1')->value('parent_code'))->toBeNull()
        ->and(IchaCode::query()->where('code', 'GBD.1')->value('level'))->toBe(1)
        ->and(IchaCode::query()->where('code', 'GBD.1.1')->value('parent_code'))->toBe('GBD.1')
        ->and(IchaCode::query()->where('code', 'GBD.1.1')->value('level'))->toBe(2);
});
