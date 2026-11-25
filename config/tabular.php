<?php

return [
    'limits' => [
        'bytes' => (int) env('TABULAR_MAX_BYTES', 10 * 1024 * 1024),
        'records' => (int) env('TABULAR_MAX_RECORDS', 10000),
        'columns' => (int) env('TABULAR_MAX_COLUMNS', 1000),
        'selected_columns' => (int) env('TABULAR_MAX_SELECTED_COLUMNS', 100),
        'cell_bytes' => (int) env('TABULAR_MAX_CELL_BYTES', 65536),
        'record_bytes' => (int) env('TABULAR_MAX_RECORD_BYTES', 1048576),
        'seconds' => (int) env('TABULAR_DEADLINE_SECONDS', 300),
        'memory_bytes' => (int) env('TABULAR_MEMORY_BYTES', 128 * 1024 * 1024),
        'findings' => 1000,
        'per_user' => 1,
        'per_instance' => 2,
    ],
];
