<?php

namespace App\Services\Processing;

use App\Models\ExchangeDataset;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
use Brick\Math\BigDecimal;
use Spatie\SimpleExcel\SimpleExcelWriter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

class HaptHandoffExport
{
    public function __construct(private readonly ExchangeDatasetService $warehouse) {}

    public function download(User $actor, ExchangeDataset $dataset): BinaryFileResponse
    {
        abort_unless($this->warehouse->canExport($actor, $dataset), 403);
        $dataset = $this->warehouse->detail($actor, $dataset);
        $handoff = $dataset->metadata['handoff'] ?? [];
        abort_unless(($handoff['kind'] ?? null) === 'hapt' && ($handoff['guide_status'] ?? null) === 'unverified'
            && $dataset->output_name === HaptHandoffService::OUTPUT
            && array_column($dataset->metadata['fields'] ?? [], 'name') === ['amount', 'currency', 'budget_line'], 404);

        $directory = sys_get_temp_dir().'/hapt-'.bin2hex(random_bytes(12));
        if (! mkdir($directory, 0700)) {
            throw new \RuntimeException('HAPT handoff temporary storage is unavailable.');
        }
        $register = $directory.'/source-register.xlsx';
        $expenditure = $directory.'/expenditures.xlsx';
        $archive = tempnam(sys_get_temp_dir(), 'hapt-export-');
        if ($archive === false) {
            rmdir($directory);
            throw new \RuntimeException('HAPT handoff temporary archive is unavailable.');
        }
        try {
            $writer = SimpleExcelWriter::create($register);
            $writer->addHeader(['Data source', 'Data type', 'Data collection method']);
            $writer->addRow([$handoff['source_name'], $handoff['data_type'], $handoff['collection_method']]);
            $writer->close();

            $writer = SimpleExcelWriter::create($expenditure);
            $writer->addHeader(['Data Source Name', 'Currency', 'Amount', 'Budget Line']);
            foreach ($dataset->records as $row) {
                $writer->addRow([
                    $handoff['source_name'], $row['data']['currency'], $row['data']['amount'], $row['data']['budget_line'],
                ]);
            }
            $writer->close();
            $totals = [];
            foreach ($dataset->records as $row) {
                $currency = $row['data']['currency'];
                $totals[$currency] = (string) BigDecimal::of($totals[$currency] ?? '0')->plus((string) $row['data']['amount']);
            }
            ksort($totals);
            $manifest = [
                'contract' => 'HAPT user guide example, unverified in an authorized study',
                'warehouse_dataset_id' => $dataset->id, 'version' => $dataset->version_number,
                'source_id' => $handoff['source_id'], 'source_name' => $handoff['source_name'],
                'row_count' => count($dataset->records), 'totals_by_currency' => $totals,
                'provenance' => $dataset->metadata['provenance'],
                'files' => ['source-register.xlsx' => hash_file('sha256', $register), 'expenditures.xlsx' => hash_file('sha256', $expenditure)],
                'operator_steps' => 'Import the register first; then bind expenditure columns and confirm overwrite or append in HAPT. Verify counts, currencies and totals.',
            ];
            file_put_contents($directory.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $zip = new ZipArchive;
            if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('HAPT handoff archive could not be created.');
            }
            foreach (['source-register.xlsx', 'expenditures.xlsx', 'manifest.json'] as $filename) {
                $zip->addFile($directory.'/'.$filename, $filename);
            }
            $zip->close();
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        } catch (\Throwable $exception) {
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
            unlink($archive);
            throw $exception;
        }

        return response()->download($archive, 'hapt-handoff-'.$dataset->id.'.zip', ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend(true);
    }
}
