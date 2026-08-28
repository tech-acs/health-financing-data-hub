<?php

use App\Models\ReportingPeriod;
use App\Models\User;
use Livewire\Livewire;

test('instance administrators can manage the reporting period catalogue', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::administration.reporting-periods.index')
        ->set('label', 'Q1 2025/26')
        ->set('periodType', 'quarter')
        ->set('startsOn', '2025-07-01')
        ->set('endsOn', '2025-09-30')
        ->call('savePeriod')
        ->assertRedirect('/administration/reporting-periods?saved=1');

    $period = ReportingPeriod::query()->where('label', 'Q1 2025/26')->firstOrFail();

    expect($period->period_type)->toBe('quarter')
        ->and($period->is_active)->toBeTrue();

    Livewire::actingAs($administrator)
        ->test('pages::administration.reporting-periods.index')
        ->call('archivePeriod', $period->id)
        ->assertRedirect('/administration/reporting-periods?archived=1');

    expect($period->fresh()->is_active)->toBeFalse();

    Livewire::actingAs($administrator)
        ->test('pages::administration.reporting-periods.index')
        ->call('reactivatePeriod', $period->id)
        ->assertRedirect('/administration/reporting-periods?reactivated=1');

    expect($period->fresh()->is_active)->toBeTrue();
});

test('reporting period definitions are country scoped and immutable', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $period = ReportingPeriod::query()->firstOrFail();

    expect($period->country_code)->toBe('ETH')
        ->and(ReportingPeriod::query()->where('country_code', 'KEN')->count())->toBe(0);

    Livewire::actingAs($administrator)
        ->test('pages::administration.reporting-periods.index')
        ->assertSee($period->label)
        ->assertDontSee('Edit');
});
