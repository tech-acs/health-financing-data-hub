<?php

use App\Services\DisplaySettings;
use Livewire\Component;

new class extends Component
{
    public string $currencyDecimalPlaces = '2';

    public bool $saved = false;

    public function mount(DisplaySettings $settings): void
    {
        $this->currencyDecimalPlaces = (string) $settings->currencyDecimalPlaces();
    }

    public function save(DisplaySettings $settings): void
    {
        abort_unless(auth()->user()->can('manage:roles'), 403);

        $this->validate([
            'currencyDecimalPlaces' => ['required', 'integer', 'between:0,6'],
        ]);

        $settings->saveCurrencyDecimalPlaces((int) $this->currencyDecimalPlaces);
        $this->saved = true;
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Settings'], ['label' => 'Display settings']]" />
    <x-layout.page-header eyebrow="System / Settings" title="Display settings" description="Set how monetary figures appear across this country instance." />
    @if ($saved)
        <x-ui.alert variant="success" title="Display settings saved">Currency values will use the new precision when pages are refreshed.</x-ui.alert>
    @endif
    <x-ui.panel title="Currency rounding" description="Stored source values and calculations are unchanged. Working NHA result downloads use the selected display precision.">
        <form wire:submit="save" class="space-y-4">
            <x-ui.select id="currency-decimal-places" label="Decimal places for currency" wire:model="currencyDecimalPlaces" class="sm:max-w-xs" hint="Default: 2. This applies to currency amounts, not years, identifiers or row counts.">
                @for ($places = 0; $places <= 6; $places++)
                    <option value="{{ $places }}">{{ $places }}</option>
                @endfor
            </x-ui.select>
            <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">Save settings</x-ui.button>
        </form>
    </x-ui.panel>
</div>
