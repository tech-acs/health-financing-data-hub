<?php

namespace App\Http\Controllers;

use App\Models\ExchangeDataset;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\NhaWorkingReportExportService;
use App\Services\NhaWorkingReportService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class NhaWorkingReportController extends Controller
{
    public function __construct(
        private readonly NhaWorkingReportService $reports,
        private readonly NhaWorkingReportExportService $exports,
        private readonly ExchangeDatasetService $exchange,
    ) {}

    public function __invoke(Request $request): View
    {
        $datasets = $this->reports->datasets($request->user());
        $selected = $request->query('dataset');
        $report = null;
        $error = null;
        $canExport = false;
        if ($selected !== null && $selected !== '') {
            $id = filter_var($selected, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                $error = 'Choose a valid warehouse dataset version.';
            } else {
                try {
                    $report = $this->reports->report($request->user(), $id);
                    $canExport = $this->exchange->canExport($request->user(), $report['dataset']);
                } catch (ValidationException $exception) {
                    $error = $exception->errors()['dataset'][0] ?? 'This dataset cannot produce a working report.';
                }
            }
        }

        return view('pages.health-accounts.working-report', compact('datasets', 'selected', 'report', 'error', 'canExport'));
    }

    public function csv(Request $request, ExchangeDataset $dataset): StreamedResponse
    {
        return $this->exports->csv($request->user(), $dataset);
    }

    public function pdf(Request $request, ExchangeDataset $dataset): BinaryFileResponse
    {
        return $this->exports->pdf($request->user(), $dataset);
    }
}
