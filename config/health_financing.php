<?php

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

    'roles' => [
        'approver' => [
            'actions' => [
                'approve:source',
                'approve:mapping',
                'approve:review',
                'approve:package',
                'approve:indicator',
                'approve:reference',
            ],
        ],
    ],

    'source_authorization' => [
        'owner_types' => ['MoF', 'MoH', 'ESS', 'ExternalReference'],
        'operations' => ['access', 'staging', 'replay', 'review', 'transformation', 'retention', 'reuse', 'publication'],
    ],

    'source_submission' => [
        'formats' => ['CSV', 'XLSX', 'JSON', 'PDF'],
        'period_types' => ['calendar_year', 'fiscal_year', 'quarter', 'month'],
        'units' => ['ETB', 'USD', '%', 'count', 'ratio'],
        'currency_bases' => ['current_local_currency', 'constant_local_currency', 'current_usd', 'constant_usd', 'not_applicable'],
    ],

    'ingestion' => [
        'schema_version' => 'source-envelope-v1',
        'validation_version' => 'source-validation-v1',
        'code_list_version' => 'ethiopia-source-codes-v1',
        'adapters' => [
            'file' => ['name' => 'generic-file', 'version' => '1.0.0'],
            'external_reference' => ['name' => 'labelled-reference', 'version' => '1.0.0'],
            'manual_fallback' => ['name' => 'manual-envelope', 'version' => '1.0.0'],
            'unknown' => ['name' => 'unknown', 'version' => '0.0.0'],
        ],
        'parser_version' => 'source-parser-v1',
        'transformation_version' => 'transformation-not-applied-v1',
        'cross_walk_version' => 'cross-walk-v1',
    ],
];
