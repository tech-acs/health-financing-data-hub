<?php

use App\Models\AccountingRound;
use App\Models\ReportingPeriod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', '../resources/views');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function testActiveAccountingRound(User $creator, string $name = 'Test accounting round'): AccountingRound
{
    $round = AccountingRound::query()->create([
        'round_id' => (string) str()->uuid(),
        'country_code' => config('health_financing.instance.country_code'),
        'name' => $name,
        'purpose' => 'Exercise an active round-scoped workflow.',
        'analytical_scope' => 'National health expenditure.',
        'methodology_version' => 'SHA 2011',
        'reporting_currency' => 'ETB',
        'currency_basis' => 'current_local_currency',
        'status' => 'DRAFT',
        'created_by_user_id' => $creator->id,
        'opened_at' => now(),
    ]);
    $periods = collect(['2024', 'FY 2024/25'])->map(fn (string $label): ReportingPeriod => ReportingPeriod::query()->firstOrCreate(
        ['country_code' => config('health_financing.instance.country_code'), 'label' => $label],
        [
            'period_id' => (string) str()->uuid(),
            'period_type' => str_starts_with($label, 'FY') ? 'fiscal_year' : 'calendar_year',
            'starts_on' => '2024-01-01',
            'ends_on' => '2024-12-31',
            'is_active' => true,
        ],
    ));
    $round->periods()->sync($periods->pluck('id')->all());
    $round->update(['status' => 'OPEN', 'opened_at' => now()]);

    return $round;
}
