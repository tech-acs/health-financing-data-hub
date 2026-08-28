<?php

namespace App\Services;

use Illuminate\Support\Arr;

class CountryCatalog
{
    /** @var array<string, array{name: string, currency: ?string}> */
    private const COUNTRIES = [
        'DZA' => ['name' => 'Algeria', 'currency' => 'DZD'],
        'AGO' => ['name' => 'Angola', 'currency' => 'AOA'],
        'BEN' => ['name' => 'Benin', 'currency' => 'XOF'],
        'BWA' => ['name' => 'Botswana', 'currency' => 'BWP'],
        'BFA' => ['name' => 'Burkina Faso', 'currency' => 'XOF'],
        'BDI' => ['name' => 'Burundi', 'currency' => 'BIF'],
        'CPV' => ['name' => 'Cabo Verde', 'currency' => 'CVE'],
        'CMR' => ['name' => 'Cameroon', 'currency' => 'XAF'],
        'CAF' => ['name' => 'Central African Republic', 'currency' => 'XAF'],
        'TCD' => ['name' => 'Chad', 'currency' => 'XAF'],
        'COM' => ['name' => 'Comoros', 'currency' => 'KMF'],
        'COG' => ['name' => 'Republic of the Congo', 'currency' => 'XAF'],
        'COD' => ['name' => 'Democratic Republic of the Congo', 'currency' => 'CDF'],
        'CIV' => ['name' => 'Cote d’Ivoire', 'currency' => 'XOF'],
        'DJI' => ['name' => 'Djibouti', 'currency' => 'DJF'],
        'EGY' => ['name' => 'Egypt', 'currency' => 'EGP'],
        'GNQ' => ['name' => 'Equatorial Guinea', 'currency' => 'XAF'],
        'ERI' => ['name' => 'Eritrea', 'currency' => 'ERN'],
        'SWZ' => ['name' => 'Eswatini', 'currency' => 'SZL'],
        'ETH' => ['name' => 'Ethiopia', 'currency' => 'ETB'],
        'GAB' => ['name' => 'Gabon', 'currency' => 'XAF'],
        'GMB' => ['name' => 'The Gambia', 'currency' => 'GMD'],
        'GHA' => ['name' => 'Ghana', 'currency' => 'GHS'],
        'GIN' => ['name' => 'Guinea', 'currency' => 'GNF'],
        'GNB' => ['name' => 'Guinea-Bissau', 'currency' => 'XOF'],
        'KEN' => ['name' => 'Kenya', 'currency' => 'KES'],
        'LSO' => ['name' => 'Lesotho', 'currency' => 'LSL'],
        'LBR' => ['name' => 'Liberia', 'currency' => 'LRD'],
        'LBY' => ['name' => 'Libya', 'currency' => 'LYD'],
        'MDG' => ['name' => 'Madagascar', 'currency' => 'MGA'],
        'MWI' => ['name' => 'Malawi', 'currency' => 'MWK'],
        'MLI' => ['name' => 'Mali', 'currency' => 'XOF'],
        'MRT' => ['name' => 'Mauritania', 'currency' => 'MRU'],
        'MUS' => ['name' => 'Mauritius', 'currency' => 'MUR'],
        'MAR' => ['name' => 'Morocco', 'currency' => 'MAD'],
        'MOZ' => ['name' => 'Mozambique', 'currency' => 'MZN'],
        'NAM' => ['name' => 'Namibia', 'currency' => 'NAD'],
        'NER' => ['name' => 'Niger', 'currency' => 'XOF'],
        'NGA' => ['name' => 'Nigeria', 'currency' => 'NGN'],
        'RWA' => ['name' => 'Rwanda', 'currency' => 'RWF'],
        'STP' => ['name' => 'Sao Tome and Principe', 'currency' => 'STN'],
        'SEN' => ['name' => 'Senegal', 'currency' => 'XOF'],
        'SYC' => ['name' => 'Seychelles', 'currency' => 'SCR'],
        'SLE' => ['name' => 'Sierra Leone', 'currency' => 'SLE'],
        'SOM' => ['name' => 'Somalia', 'currency' => 'SOS'],
        'ZAF' => ['name' => 'South Africa', 'currency' => 'ZAR'],
        'SSD' => ['name' => 'South Sudan', 'currency' => 'SSP'],
        'SDN' => ['name' => 'Sudan', 'currency' => 'SDG'],
        'TZA' => ['name' => 'Tanzania', 'currency' => 'TZS'],
        'TGO' => ['name' => 'Togo', 'currency' => 'XOF'],
        'TUN' => ['name' => 'Tunisia', 'currency' => 'TND'],
        'UGA' => ['name' => 'Uganda', 'currency' => 'UGX'],
        'ZMB' => ['name' => 'Zambia', 'currency' => 'ZMW'],
        'ZWE' => ['name' => 'Zimbabwe', 'currency' => 'ZWG'],
    ];

    /** @return array<string, array{name: string, currency: ?string}> */
    public static function all(): array
    {
        return self::COUNTRIES;
    }

    public static function exists(string $code): bool
    {
        return Arr::has(self::COUNTRIES, strtoupper($code));
    }

    public static function name(string $code): string
    {
        return self::COUNTRIES[strtoupper($code)]['name'] ?? strtoupper($code);
    }

    public static function currency(string $code): ?string
    {
        return self::COUNTRIES[strtoupper($code)]['currency'] ?? null;
    }
}
