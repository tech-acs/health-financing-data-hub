<?php

namespace App\Http\Controllers;

use App\Models\ExchangeDataset;
use App\Models\ShaAccount;
use App\Services\DisplaySettings;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\NationalReportRenderer;
use App\Services\NhaAccountResultService;
use App\Services\NhaInputInventoryService;
use App\Services\ShaAccountService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/** @phpstan-import-type NhaResult from NhaAccountResultService */
class NhaAccountController extends Controller
{
    public function __construct(
        private readonly ShaAccountService $accounts,
        private readonly NhaAccountResultService $results,
        private readonly ExchangeDatasetService $exchange,
        private readonly NationalReportRenderer $renderer,
        private readonly DisplaySettings $displaySettings,
        private readonly NhaInputInventoryService $inventory,
    ) {}

    public function dashboard(Request $request): View
    {
        return $this->page($request, 'dashboard');
    }

    public function tables(Request $request): View
    {
        return $this->page($request, 'tables');
    }

    private function page(Request $request, string $tab): View
    {
        $available = ShaAccount::query()->where('country_code', $request->user()->country_code)
            ->with('accountingRound')->latest()->limit(100)->get()
            ->filter(fn (ShaAccount $account): bool => $this->accounts->canViewAccount($request->user(), $account))->values();
        $requestedAccountId = $request->query('account');
        $selected = $requestedAccountId === null ? $available->first() : $available->firstWhere('id', filter_var($requestedAccountId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0);
        if ($requestedAccountId !== null) {
            abort_unless($selected !== null, 404);
        }
        $result = $selected === null ? null : $this->results->result($selected);
        $canExport = $selected !== null && $this->canExport($request, $selected);
        $inputFinding = $selected === null ? null : $this->accounts->updatedExchangeInputFinding($selected);
        $reportingYears = $this->inventory->reportingYears();

        return view('pages.health-accounts.account-result', compact('available', 'result', 'tab', 'canExport', 'inputFinding', 'reportingYears'));
    }

    public function csv(Request $request, ShaAccount $account): StreamedResponse
    {
        $result = $this->exportResult($request, $account);

        return response()->streamDownload(function () use ($result): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, ['section', 'code', 'label', 'amount', 'currency', 'classification_version', 'period', 'geography', 'account_id', 'account_version', 'method_version', 'input_versions_and_reasons', 'mapping_lineage', 'limitations', 'quality_findings', 'status'], ',', '"', '');
            foreach (['hc' => 'HC', 'hf' => 'HF', 'hp' => 'HP'] as $key => $dimension) {
                $this->writeCsv($stream, $result, [$dimension, '', $result[$key]['status'].': '.$result[$key]['reason'], '', $result['currency'] ?? '', '']);
                foreach ($result[$key]['rows'] as $row) {
                    $this->writeCsv($stream, $result, [$dimension, $row['code'], $row['label'], $row['amount'], $result['currency'], $row['version']]);
                }
                if ($result[$key]['unclassified'] !== null) {
                    $this->writeCsv($stream, $result, [$dimension, '', 'Unclassified expenditure (not zero)', $result[$key]['unclassified'], $result['currency'], '']);
                }
            }
            foreach (['hf_hp' => 'HF x HP', 'hf_hc' => 'HF x HC'] as $crossKey => $section) {
                $cross = $result[$crossKey];
                $this->writeCsv($stream, $result, [$section, '', $cross['status'].': '.$cross['reason'], '', $result['currency'] ?? '', '']);
                foreach ($cross['findings'] as $finding) {
                    $this->writeCsv($stream, $result, [$section, '', $finding, '', $result['currency'] ?? '', '']);
                }
                foreach ($cross['details'] as $detail) {
                    $this->writeCsv($stream, $result, [$section.' source detail', $detail['code'], $detail['location'].'; source data: '.$detail['source'], $detail['amount'], $result['currency'] ?? '', $detail['version']]);
                }
                foreach ($cross['rows'] as $row) {
                    foreach ($row['cells'] as $key => $amount) {
                        $column = $cross['columns'][$key];
                        $this->writeCsv($stream, $result, [$section, $row['code'].' / '.$column['code'], $row['label'].' / '.$column['label'], $amount, $result['currency'] ?? '', $row['version'].' / '.$column['version']]);
                    }
                    $this->writeCsv($stream, $result, [$section.' row total', $row['code'], $row['label'], $row['total'], $result['currency'] ?? '', $row['version']]);
                }
                foreach ($cross['columns'] as $key => $column) {
                    $this->writeCsv($stream, $result, [$section.' column total', $column['code'], $column['label'], $cross['column_totals'][$key], $result['currency'] ?? '', $column['version']]);
                }
                if ($cross['total'] !== null) {
                    $this->writeCsv($stream, $result, [$section.' total', '', 'Jointly classified total', $cross['total'], $result['currency'] ?? '', '']);
                }
                if ($cross['unclassified'] !== null) {
                    $this->writeCsv($stream, $result, [$section, '', 'Unclassified joint expenditure', $cross['unclassified'], $result['currency'] ?? '', '']);
                }
            }
            foreach (['che' => 'CHE', 'capital' => 'CAPITAL'] as $key => $section) {
                if ($result[$key] !== null) {
                    $this->writeCsv($stream, $result, [$section, '', $section === 'CHE' ? 'Recorded current health expenditure' : 'Capital expenditure (excluded from CHE)', $result[$key], $result['currency'], '']);
                }
            }
            $revenue = $result['fs_hf'];
            $this->writeCsv($stream, $result, ['FS x HF revenue', '', $revenue['status'].': '.$revenue['reason'], '', $result['currency'] ?? '', '']);
            foreach ($revenue['findings'] as $finding) {
                $this->writeCsv($stream, $result, ['FS x HF revenue finding', '', $finding, '', $result['currency'] ?? '', '']);
            }
            foreach ($revenue['rows'] as $row) {
                foreach ($row['cells'] as $key => $amount) {
                    $column = $revenue['columns'][$key];
                    $this->writeCsv($stream, $result, ['FS x HF revenue', $row['code'].' / '.$column['code'], $row['label'].' / '.$column['label'], $amount, $result['currency'], $row['version'].' / '.$column['version']]);
                }
                $this->writeCsv($stream, $result, ['FS x HF revenue row total', $row['code'], $row['label'], $row['total'], $result['currency'], $row['version']]);
            }
            if ($revenue['total'] !== null) {
                $this->writeCsv($stream, $result, ['FS x HF revenue total', '', 'Financing revenue (not CHE)', $revenue['total'], $result['currency'], '']);
            }
            fclose($stream);
        }, "nha-account-{$account->id}-working.csv", ['Content-Type' => 'text/csv; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    /** @param resource $stream @param NhaResult $result @param list<string> $values */
    private function writeCsv($stream, array $result, array $values): void
    {
        $account = $result['account'];
        if (is_numeric($values[3] ?? null)) {
            $values[3] = $this->displaySettings->decimal((string) $values[3]);
        }
        $lineage = collect($account->source_lineage ?? [])->map(fn (array $source): string => ($source['exchange_version_id'] ?? 'source').':'.($source['version_number'] ?? '').' '.($source['role'] ?? '').' '.($source['coverage'] ?? '').' '.($source['selection_reason'] ?? ''))->implode('; ');
        $cells = [...$values, $account->period, $account->geography, $account->account_id, $account->version, $account->method_version, $lineage,
            json_encode($account->mapping_lineage ?? []), json_encode($account->limitations ?? []),
            $account->qualityFindings->pluck('message')->implode('; ').' Recorded expenditure may not represent national completeness.',
            $account->status->value.' account - not an approved statistical release'];
        fputcsv($stream, array_map(fn ($cell): string => preg_match('/^\s*[=+\-@]/u', (string) $cell) ? "'".$cell : (string) $cell, $cells), ',', '"', '');
    }

    public function pdf(Request $request, ShaAccount $account): BinaryFileResponse
    {
        $result = $this->exportResult($request, $account);
        $id = (string) Str::uuid();
        $path = 'reports/nha-account-'.$id.'.pdf';

        try {
            $this->renderer->render(view('pages.health-accounts.account-result-pdf', compact('result'))->render(), $id, $path);

            return response()->download(Storage::disk('local')->path($path), "nha-account-{$account->id}-working.pdf", [
                'Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
            ])->deleteFileAfterSend(true);
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);

            throw $exception;
        }
    }

    /** @return NhaResult */
    private function exportResult(Request $request, ShaAccount $account): array
    {
        $this->accounts->viewAccount($request->user(), $account);
        abort_unless($this->canExport($request, $account), 403);

        return $this->results->result($account);
    }

    private function canExport(Request $request, ShaAccount $account): bool
    {
        if (! $request->user()->can('export:exchange-datasets') || ! $this->accounts->canDisclose($account, 'export')) {
            return false;
        }
        foreach ($account->getAttribute('source_lineage') ?? [] as $source) {
            if (isset($source['exchange_version_id']) && ! $this->exchange->canExport($request->user(), ExchangeDataset::query()->findOrFail($source['exchange_version_id']))) {
                return false;
            }
        }

        return true;
    }
}
