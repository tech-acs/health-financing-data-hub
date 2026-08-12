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
            ],
        ],
    ],

    'source_authorization' => [
        'owner_types' => ['MoF', 'MoH', 'ESS', 'ExternalReference'],
        'operations' => ['access', 'staging', 'review', 'transformation', 'retention', 'reuse', 'publication'],
    ],
];
