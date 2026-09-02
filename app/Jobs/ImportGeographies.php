<?php

namespace App\Jobs;

use App\Enums\GeographyImportStatus;
use App\Models\GeographyImport;
use App\Services\GeographyImportService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

#[FailOnTimeout]
class ImportGeographies implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 80;

    public function __construct(public int $importId) {}

    public function uniqueId(): string
    {
        return (string) $this->importId;
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        $countryCode = GeographyImport::query()
            ->withoutInstanceScope()
            ->whereKey($this->importId)
            ->value('country_code');

        return [(new WithoutOverlapping('geography-import-'.($countryCode ?? $this->importId)))
            ->releaseAfter(5)
            ->expireAfter(120)];
    }

    public function handle(GeographyImportService $service): void
    {
        $claimed = GeographyImport::query()
            ->withoutInstanceScope()
            ->whereKey($this->importId)
            ->where('status', GeographyImportStatus::Queued->value)
            ->update(['status' => GeographyImportStatus::Processing, 'started_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        $import = GeographyImport::query()->withoutInstanceScope()->findOrFail($this->importId);

        try {
            $service->process($import);
        } catch (Throwable $exception) {
            Log::error('Geography import failed.', ['import_id' => $this->importId, 'exception' => $exception]);
            $this->markFailed('The geography spreadsheet could not be imported. See the application log for more information.');
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Geography import job failed.', ['import_id' => $this->importId, 'exception' => $exception]);
        $this->markFailed('The geography import job failed before it could finish.');
    }

    private function markFailed(string $reason): void
    {
        GeographyImport::query()
            ->withoutInstanceScope()
            ->whereKey($this->importId)
            ->whereIn('status', [GeographyImportStatus::Queued->value, GeographyImportStatus::Processing->value])
            ->update([
                'status' => GeographyImportStatus::Failed,
                'failure_reason' => $reason,
                'completed_at' => now(),
            ]);
    }
}
