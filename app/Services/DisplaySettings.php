<?php

namespace App\Services;

use App\Models\SiteSetting;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

class DisplaySettings
{
    private ?int $cachedCurrencyPlaces = null;

    public function currencyDecimalPlaces(): int
    {
        if ($this->cachedCurrencyPlaces !== null) {
            return $this->cachedCurrencyPlaces;
        }

        $saved = SiteSetting::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('key', 'currency_decimal_places')
            ->value('value');

        return $this->cachedCurrencyPlaces = $saved === null ? (int) config('health_financing.display.currency_decimal_places', 2) : (int) $saved;
    }

    public function saveCurrencyDecimalPlaces(int $places): void
    {
        SiteSetting::query()->updateOrCreate(
            ['country_code' => config('health_financing.instance.country_code'), 'key' => 'currency_decimal_places'],
            ['value' => (string) $places],
        );
        $this->cachedCurrencyPlaces = $places;
    }

    public function currency(string|int|float $amount): string
    {
        [$integer, $fraction] = array_pad(explode('.', $this->decimal((string) $amount), 2), 2, null);
        $negative = str_starts_with($integer, '-');
        $grouped = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', ltrim($integer, '-'));

        return ($negative ? '-' : '').$grouped.($fraction === null ? '' : '.'.$fraction);
    }

    public function decimal(string $amount): string
    {
        return (string) BigDecimal::of($amount)->toScale($this->currencyDecimalPlaces(), RoundingMode::HalfUp);
    }
}
