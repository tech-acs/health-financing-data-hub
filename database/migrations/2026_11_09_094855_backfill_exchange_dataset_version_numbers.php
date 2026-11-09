<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('processing_runs')->select(['id', 'country_code', 'inputs'])->orderBy('id')->chunkById(200, function ($runs): void {
            foreach ($runs as $run) {
                foreach (json_decode($run->inputs, true) ?? [] as $input) {
                    DB::table('dataset_dependencies')->insertOrIgnore([
                        'country_code' => $run->country_code, 'input_kind' => $input['source'] ?? 'warehouse',
                        'input_id' => $input['version_id'], 'output_kind' => 'processing_run', 'output_id' => $run->id,
                    ]);
                }
            }
        });
        DB::table('exchange_datasets')->select(['id', 'country_code', 'metadata', 'processing_run_id', 'version_number'])->orderBy('id')->chunkById(200, function ($datasets): void {
            $editions = [];
            foreach ($datasets as $dataset) {
                $metadata = json_decode($dataset->metadata, true) ?? [];
                $datasetKey = $metadata['dataset_key'] ?? Str::slug($metadata['name'] ?? '');
                $coverage = $metadata['coverage'] ?? '';
                $key = json_encode([$dataset->country_code, $datasetKey, $coverage], JSON_THROW_ON_ERROR);
                if (! isset($editions[$key])) {
                    $existing = DB::table('exchange_dataset_editions')->where('country_code', $dataset->country_code)
                        ->where('dataset_key', $datasetKey)->where('coverage', $coverage)->first();
                    $editions[$key] = $existing === null
                        ? ['id' => DB::table('exchange_dataset_editions')->insertGetId([
                            'country_code' => $dataset->country_code, 'dataset_key' => $datasetKey,
                            'coverage' => $coverage, 'last_version' => 0,
                        ]), 'version' => 0]
                        : ['id' => $existing->id, 'version' => $existing->last_version];
                }
                $editions[$key]['version']++;
                DB::table('exchange_datasets')->where('id', $dataset->id)->whereNull('version_number')->update([
                    'exchange_dataset_edition_id' => $editions[$key]['id'], 'version_number' => $editions[$key]['version'],
                ]);
                DB::table('exchange_dataset_editions')->where('id', $editions[$key]['id'])->update(['last_version' => $editions[$key]['version']]);
                DB::table('dataset_dependencies')->insertOrIgnore([
                    'country_code' => $dataset->country_code, 'input_kind' => 'processing_run', 'input_id' => $dataset->processing_run_id,
                    'output_kind' => 'exchange', 'output_id' => $dataset->id,
                ]);
            }
        });
    }

    public function down(): void
    {
        // Historic version numbers and dependency edges remain valid after rollback.
    }
};
