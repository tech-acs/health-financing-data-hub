<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

class NationalReportRenderer
{
    public function render(string $html, string $reportId, string $storageIdentity): string
    {
        $htmlPath = storage_path('app/'.$reportId.'.html');
        file_put_contents($htmlPath, $html);

        try {
            $pdfPath = Storage::disk('local')->path($storageIdentity);
            Storage::disk('local')->makeDirectory('reports');
            $process = new Process([config('health_financing.report.chromium_binary', 'google-chrome'), '--headless', '--disable-gpu', '--no-pdf-header-footer', '--print-to-pdf='.$pdfPath, 'file://'.$htmlPath]);
            $process->setTimeout(120);
            $process->run();

            if (! $process->isSuccessful() || ! is_file($pdfPath)) {
                throw new \RuntimeException('The browser renderer did not produce a PDF.');
            }

            return hash_file('sha256', $pdfPath);
        } finally {
            @unlink($htmlPath);
        }
    }
}
