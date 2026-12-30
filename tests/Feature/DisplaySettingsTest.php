<?php

use App\Models\SiteSetting;
use App\Models\User;
use App\Services\DisplaySettings;
use App\Services\Processing\ProcessingWorkflowService;
use Livewire\Livewire;

test('administrators can set currency display precision without changing stored amounts', function () {
    $administrator = User::factory()->administrator()->create();
    $settings = app(DisplaySettings::class);

    expect($settings->currency('1234.5678'))->toBe('1,234.57');

    Livewire::actingAs($administrator)->test('pages::administration.settings.index')
        ->set('currencyDecimalPlaces', '3')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Display settings saved');

    expect(SiteSetting::query()->where('country_code', $administrator->country_code)->where('key', 'currency_decimal_places')->value('value'))->toBe('3')
        ->and(app(DisplaySettings::class)->currency('1234.5678'))->toBe('1,234.568')
        ->and(app(DisplaySettings::class)->currency('293968730790.123456'))->toBe('293,968,730,790.123');
});

test('only authorized users may change site display settings', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('administration.settings'))->assertForbidden();
    Livewire::actingAs($user)->test('pages::administration.settings.index')->set('currencyDecimalPlaces', '4')->call('save')->assertForbidden();
    expect(SiteSetting::count())->toBe(0);
});

test('currency precision accepts zero through six decimal places only', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)->test('pages::administration.settings.index')
        ->set('currencyDecimalPlaces', '6')->call('save')->assertHasNoErrors()
        ->set('currencyDecimalPlaces', '7')->call('save')->assertHasErrors(['currencyDecimalPlaces']);

    expect(app(DisplaySettings::class)->currency('10.1234567'))->toBe('10.123457')
        ->and(SiteSetting::query()->where('country_code', $administrator->country_code)->value('value'))->toBe('6');
});

test('custom workflow details show saved configuration without exposing another country workflow', function () {
    $manager = User::factory()->administrator()->create();
    $workflow = app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Check Togo inputs',
        'inputs' => [['name' => 'source']],
        'steps' => [['type' => 'check', 'input' => 'source', 'output' => 'checked', 'required_fields' => ['value'], 'severity' => 'blocking']],
        'outputs' => ['checked'],
    ]);

    $this->actingAs($manager)->get(route('processing.workflows.index'))->assertSuccessful()->assertSee('View details');
    $this->get(route('processing.workflows.show', $workflow))->assertSuccessful()
        ->assertSee('Check Togo inputs')->assertSee('Ordered processing steps')->assertSee('value');

    $workflow->forceFill(['country_code' => 'ZZZ'])->saveQuietly();
    $this->get(route('processing.workflows.show', $workflow))->assertNotFound();
});
