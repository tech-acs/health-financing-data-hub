<?php

namespace App\Services;

use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Process\Process;

class PolicyBriefingService
{
    public function __construct(private readonly PolicyComparisonService $comparison, private readonly ReleaseOutputService $outputs) {}

    /** @param array<string, mixed> $filters */
    public function download(?User $user, array $filters = []): BinaryFileResponse
    {
        $result = $this->comparison->compare($user, $filters);
        abort_unless($result->available, 404, $result->reason);
        foreach (collect($result->rows)->pluck('release_id')->unique() as $releaseId) {
            $package = StatisticalReleasePackage::query()->where('country_code', config('health_financing.instance.country_code'))->find($releaseId);
            abort_unless($package !== null && $this->outputs->canPresent($package, 'export'), 403);
        }
        $fileId = (string) str()->uuid();
        $htmlPath = storage_path('app/'.$fileId.'.html');
        $pdfPath = Storage::disk('local')->path('briefings/'.$fileId.'.pdf');
        Storage::disk('local')->makeDirectory('briefings');
        file_put_contents($htmlPath, view('pages.presentation.policy-briefing', ['comparison' => $result])->render());

        try {
            $process = new Process([config('health_financing.report.chromium_binary', 'google-chrome'), '--headless', '--disable-gpu', '--no-pdf-header-footer', '--print-to-pdf='.$pdfPath, 'file://'.$htmlPath]);
            $process->setTimeout(120);
            $process->run();
            abort_unless($process->isSuccessful() && is_file($pdfPath), 503, 'The policy briefing could not be generated.');
        } finally {
            @unlink($htmlPath);
        }

        return response()->download($pdfPath, 'policy-briefing.pdf', ['Content-Type' => 'application/pdf'])->deleteFileAfterSend(true);
    }
}
