<?php

use App\Enums\CurrencyBasis;
use App\Enums\SourceAuthorizationOperation;
use App\Enums\SourceFormat;
use App\Enums\SourcePeriodType;

return [
    'report' => ['chromium_binary' => env('HEALTH_FINANCING_CHROMIUM_BINARY', 'google-chrome')],
    'instance' => [
        'id' => env('HEALTH_FINANCING_INSTANCE_ID', 'ethiopia'),
        'country_code' => env('HEALTH_FINANCING_COUNTRY_CODE', 'ETH'),
        'country_name' => env('HEALTH_FINANCING_COUNTRY_NAME', 'Ethiopia'),
    ],

    'health' => [
        'endpoint' => '/up',
    ],

    'seams' => [
        'identity' => [
            'label' => 'Identity and governance',
            'status' => 'reserved',
        ],
        'ingestion' => [
            'label' => 'Source ingestion and staging',
            'status' => 'reserved',
        ],
        'canonical_sha_data' => [
            'label' => 'Canonical SHA 2011 data',
            'status' => 'reserved',
        ],
        'analytics' => [
            'label' => 'Analytics and publication',
            'status' => 'reserved',
        ],
        'scenario_storage' => [
            'label' => 'Scenario storage',
            'status' => 'reserved',
        ],
    ],

    'governance' => [
        'allow_self_approval' => env('APP_ENV', 'production') === 'local',
    ],

    'display' => [
        'decimal_places' => 3,
        'currency_decimal_places' => 2,
    ],

    'accounting_round' => [
        'methodology_versions' => ['SHA 2011'],
        'currencies' => ['DZD', 'AOA', 'BIF', 'BWP', 'CDF', 'CVE', 'DJF', 'EGP', 'ERN', 'ETB', 'EUR', 'GHS', 'GMD', 'GNF', 'KES', 'KMF', 'LRD', 'LSL', 'LYD', 'MAD', 'MGA', 'MRU', 'MUR', 'MWK', 'MZN', 'NAD', 'NGN', 'RWF', 'SCR', 'SDG', 'SLE', 'SOS', 'SSP', 'STN', 'SZL', 'TND', 'TZS', 'UGX', 'USD', 'XAF', 'XOF', 'ZAR', 'ZMW', 'ZWG'],
    ],

    'indicators' => [
        'reference_series_keys' => ['GDP_CURRENT_ETB', 'GOVERNMENT_EXPENDITURE_ETB', 'POPULATION_PERSONS'],
        'reference_units' => ['ETB', 'USD', 'persons', 'ratio'],
        'units' => ['ETB', 'PERCENT', 'CURRENCY', 'USD_PER_CAPITA', 'PER_1000'],
    ],

    'source_authorization' => [
        'operations' => array_map(static fn (SourceAuthorizationOperation $operation): string => $operation->value, SourceAuthorizationOperation::cases()),
    ],

    'source_submission' => [
        'formats' => array_map(static fn (SourceFormat $format): string => $format->value, SourceFormat::cases()),
        'period_types' => array_map(static fn (SourcePeriodType $type): string => $type->value, SourcePeriodType::cases()),
        'units' => ['ETB', 'USD', '%', 'count', 'ratio'],
        'currency_bases' => array_map(static fn (CurrencyBasis $basis): string => $basis->value, CurrencyBasis::cases()),
    ],

    'ingestion' => [
        'schema_version' => 'source-envelope-v1',
        'validation_version' => 'source-validation-v1',
        'code_list_version' => 'ethiopia-source-codes-v1',
        'adapters' => [
            'file' => ['name' => 'generic-file', 'version' => '1.0.0'],
            'api' => ['name' => 'api-result', 'version' => '1.0.0'],
            'sftp' => ['name' => 'sftp-pickup', 'version' => '1.0.0'],
            'unknown' => ['name' => 'unknown', 'version' => '0.0.0'],
        ],
        'parser_version' => 'source-parser-v1',
        'transformation_version' => 'transformation-not-applied-v1',
        'cross_walk_version' => 'cross-walk-v1',
    ],
];
