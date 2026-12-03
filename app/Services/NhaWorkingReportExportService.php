<?php

namespace App\Services;

use App\Models\ExchangeDataset;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class NhaWorkingReportExportService
{
    public function __construct(
        private readonly NhaWorkingReportService $reports,
        private readonly ExchangeDatasetService $exchange,
        private readonly NationalReportRenderer $renderer,
    ) {}

    public function csv(User $actor, ExchangeDataset $dataset): StreamedResponse
    {
        $report = $this->reportForExport($actor, $dataset);

        return response()->streamDownload(function () use ($report): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, ['section', 'code', 'label', 'amount', 'currency', 'classification_version', 'period', 'geography', 'warehouse_dataset_id', 'warehouse_version', 'dataset_name', 'report_status'], ',', '"', '');
            foreach ($this->rows($report) as $row) {
                fputcsv($stream, array_map($this->safeCell(...), $row), ',', '"', '');
            }
            fclose($stream);
        }, $this->filename($dataset, 'csv'), [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function pdf(User $actor, ExchangeDataset $dataset): BinaryFileResponse
    {
        $report = $this->reportForExport($actor, $dataset);
        $id = (string) Str::uuid();
        $storageIdentity = 'reports/nha-working-'.$id.'.pdf';

        try {
            $this->renderer->render(view('pages.health-accounts.working-report-pdf', compact('report'))->render(), $id, $storageIdentity);

            return response()->download(Storage::disk('local')->path($storageIdentity), $this->filename($dataset, 'pdf'), [
                'Content-Type' => 'application/pdf',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ])->deleteFileAfterSend(true);
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storageIdentity);

            throw $exception;
        }
    }

    /** @return array<string, mixed> */
    private function reportForExport(User $actor, ExchangeDataset $dataset): array
    {
        abort_unless($this->exchange->canExport($actor, $dataset), 403, 'Source authorization does not permit this report export.');

        return $this->reports->report($actor, $dataset->id);
    }

    private function filename(ExchangeDataset $dataset, string $extension): string
    {
        return "nha-working-report-dataset-{$dataset->id}-v{$dataset->version_number}.{$extension}";
    }

    /** @param array<string, mixed> $report @return list<list<string>> */
    private function rows(array $report): array
    {
        $dataset = $report['dataset'];
        $common = [
            $report['period'], $report['geography'],
            (string) $dataset->id, (string) $dataset->version_number,
            (string) ($dataset->metadata['name'] ?? $dataset->metadata['dataset_key'] ?? 'Warehouse dataset'),
            'Working report - not an approved statistical release',
        ];
        $rows = [];
        foreach (['functions' => ['HC', $report['hc_version']], 'schemes' => ['HF', $report['hf_version']]] as $table => [$section, $version]) {
            if ($report[$table] === null) {
                continue;
            }
            foreach ($report[$table] as $row) {
                $rows[] = [$section, $row['code'], $row['label'], $row['value'], $report['currency'], $version, ...$common];
            }
            $rows[] = [$section, '', 'Total current expenditure (same expenditure across HC and HF; do not add)', $report['current_total'], $report['currency'], $version, ...$common];
        }
        if ($report['capital_total'] !== null) {
            $rows[] = ['CAPITAL', '', 'Capital expenditure (separate from current)', $report['capital_total'], $report['currency'], '', ...$common];
        }

        return $rows;
    }

    private function safeCell(string $cell): string
    {
        return preg_match('/^\s*[=+\-@]/u', $cell) === 1 ? "'".$cell : $cell;
    }
}
