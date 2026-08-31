<?php

use App\Enums\CurrencyBasis;
use App\Enums\SourceAuthorizationOperation;
use App\Enums\SourceFormat;
use App\Enums\SourcePeriodType;

return [
    'instance' => [
        'id' => 'ethiopia',
        'country_code' => 'ETH',
        'country_name' => 'Ethiopia',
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
            'external_reference' => ['name' => 'labelled-reference', 'version' => '1.0.0'],
            'manual_fallback' => ['name' => 'manual-envelope', 'version' => '1.0.0'],
            'unknown' => ['name' => 'unknown', 'version' => '0.0.0'],
        ],
        'parser_version' => 'source-parser-v1',
        'transformation_version' => 'transformation-not-applied-v1',
        'cross_walk_version' => 'cross-walk-v1',
    ],
];
