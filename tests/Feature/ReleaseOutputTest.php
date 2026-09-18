<?php

use App\Enums\ShaAccountStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\AccountingRound;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\ReleaseOutputService;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $creator = User::factory()->administrator()->create();
    $this->activeRound = AccountingRound::query()->create([
        'round_id' => (string) str()->uuid(),
        'country_code' => config('health_financing.instance.country_code'),
        'name' => 'Release output test round',
        'purpose' => 'Exercise release outputs.',
        'analytical_scope' => 'National health expenditure.',
        'methodology_version' => 'SHA 2011',
        'reporting_currency' => 'ETB',
        'currency_basis' => 'current_local_currency',
        'status' => 'OPEN',
        'created_by_user_id' => $creator->id,
        'opened_at' => now(),
    ]);

    $this->withSession(['health_financing.accounting_round_id' => $this->activeRound->id]);
});

test('release package outputs read only the explicitly selected package', function () {
    $user = User::factory()->administrator()->create();
    $current = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);
    $other = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => false, 'version' => 'release-v2']);

    $package = app(ReleaseOutputService::class)->packageFor($user, $other);

    expect($package->id)->toBe($other->id)
        ->and($package->id)->not->toBe($current->id)
        ->and($package->quality_assessment['status'])->toBe('PASS');
});

test('published release outputs show included SHA accounts separately from indicators', function () {
    $user = User::factory()->administrator()->create();
    $package = StatisticalReleasePackage::factory()->create(['accounting_round_id' => $this->activeRound->id, 'status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);
    $account = ShaAccount::factory()->create([
        'account_id' => 'sha-account-public',
        'accounting_round_id' => $this->activeRound->id,
        'status' => ShaAccountStatus::Approved,
        'version' => 'sha-account-v2',
    ]);

    ReleasePackageItem::factory()->create([
        'statistical_release_package_id' => $package->id,
        'output_type' => 'sha_account',
        'sha_account_id' => $account->id,
        'derived_indicator_id' => null,
        'output_code' => 'sha-account-public',
        'output_version' => 'sha-account-v2',
    ]);

    $this->actingAs($user)->get(route('workspace.release-outputs.package', ['package' => $package]))
        ->assertSuccessful()
        ->assertSee('SHA accounts')
        ->assertSee('Indicators')
        ->assertSee('sha-account-public')
        ->assertSee('sha-account-v2')
        ->assertSee('Reconciliation');
});

test('release output views and exports are Ethiopia scoped', function () {
    $user = User::factory()->administrator()->create();

    $this->actingAs($user)->get('/workspace/releases')
        ->assertSuccessful()
        ->assertSee('Release packages')
        ->assertSee('Statistical release packages');

    $this->actingAs(User::factory()->create(['country_code' => 'UGA']))
        ->get('/workspace/releases')
        ->assertForbidden();
});

test('release output export requires an explicit current approved package', function () {
    $user = User::factory()->administrator()->create();

    expect(fn () => app(ReleaseOutputService::class)->export($user))->toThrow(HttpException::class);
});

test('release package outputs show one selected package without status tabs', function () {
    $user = User::factory()->administrator()->create();
    $package = StatisticalReleasePackage::factory()->create([
        'accounting_round_id' => $this->activeRound->id,
        'status' => StatisticalReleasePackageStatus::Review,
        'version' => 'release-review',
    ]);

    Livewire::actingAs($user)
        ->test('pages::analytics.releases.outputs.index', ['package' => $package])
        ->assertSee('Release package outputs')
        ->assertSee('release-review')
        ->assertSee('SHA accounts')
        ->assertSee('Indicators')
        ->assertDontSee('Release output views');

    $this->actingAs($user)
        ->get(route('workspace.release-outputs.package', ['package' => $package]))
        ->assertSee('Release package outputs')
        ->assertSee('Analytics & Publication')
        ->assertDontSee('Analytics &amp;amp; Publication', false)
        ->assertSee('release-review');
});
