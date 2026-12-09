<?php

namespace App\Services\Processing;

use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;

class TextPdfTableExtractor
{
    public function __construct(private readonly WarehouseCollectionService $lake) {}

    /** @return list<string> */
    public function pageLines(User $actor, WarehouseDatasetVersion $version, int $page): array
    {
        $this->lake->authorizeProcessing($actor, $version);
        if ($version->format !== 'PDF' || ! in_array($version->status, ['PRESERVED', 'READY'], true)) {
            throw ValidationException::withMessages(['inputs' => 'Extract table requires a preserved PDF version.']);
        }
        $disk = Storage::disk($version->storageDisk());
        if (! $disk->exists($version->file_path) || $disk->size($version->file_path) > config('tabular.limits.bytes')) {
            throw ValidationException::withMessages(['inputs' => 'The preserved PDF is missing or exceeds the 10 MB extraction limit.']);
        }
        $bytes = $disk->get($version->file_path);
        if (! hash_equals($version->checksum, hash('sha256', $bytes))) {
            throw ValidationException::withMessages(['inputs' => 'The preserved PDF checksum no longer matches its recorded version.']);
        }
        try {
            $config = new Config;
            $config->setRetainImageContent(false);
            $config->setDecodeMemoryLimit(16 * 1024 * 1024);
            $config->setMaxNestingDepth(100);
            $pages = (new Parser([], $config))->parseContent($bytes)->getPages();
            if (count($pages) > 200 || $page < 1 || $page > count($pages)) {
                throw ValidationException::withMessages(['steps' => 'The selected PDF page is unavailable or the document exceeds 200 pages.']);
            }
            $text = $pages[$page - 1]->getText();
            if (strlen($text) > 2 * 1024 * 1024) {
                throw ValidationException::withMessages(['steps' => 'The PDF page exceeds the text extraction limit.']);
            }
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw ValidationException::withMessages(['steps' => 'The PDF could not be read as a bounded text document. Encrypted or malformed PDFs are unsupported.']);
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw ValidationException::withMessages(['steps' => 'The PDF page contains text that cannot be decoded as UTF-8.']);
        }
        if (trim($text) === '') {
            throw ValidationException::withMessages(['steps' => 'This PDF page has no selectable text. Image-only PDFs are unsupported; OCR is not enabled.']);
        }

        return preg_split('/\r\n|\r|\n/', $text) ?: [];
    }

    /** @return list<array{first_line: int, last_line: int, preview: list<string>}> */
    public function candidates(User $actor, WarehouseDatasetVersion $version, int $page, int $columns): array
    {
        if ($columns < 2 || $columns > 20) {
            throw ValidationException::withMessages(['steps' => 'Automatic PDF table detection needs between 2 and 20 declared columns.']);
        }
        $lines = $this->pageLines($actor, $version, $page);
        $candidates = [];
        $first = null;
        $preview = [];
        $last = 0;
        foreach (array_slice($lines, 0, 500) as $index => $line) {
            $cells = preg_split('/ {2,}|\t+/', trim($line)) ?: [];
            if (trim($line) === '' || count($cells) !== $columns || in_array('', $cells, true)) {
                if ($first !== null && $last > $first) {
                    $candidates[] = ['first_line' => $first, 'last_line' => $last, 'preview' => $preview];
                }
                $first = null;
                $preview = [];

                continue;
            }
            $first ??= $index + 1;
            $last = $index + 1;
            if (count($preview) < 4) {
                $preview[] = trim($line);
            }
        }
        if ($first !== null && $last > $first) {
            $candidates[] = ['first_line' => $first, 'last_line' => $last, 'preview' => $preview];
        }
        if (count($candidates) > 20) {
            throw ValidationException::withMessages(['steps' => 'Too many possible PDF tables on this page. Select a clearer source page.']);
        }

        return $candidates;
    }

    /** @param array<string, mixed> $step @return array<int, array<string, mixed>> */
    public function extract(User $actor, WarehouseDatasetVersion $version, array $step): array
    {
        $rows = [];
        $pageLines = array_column($step['page_lines'] ?? [], null, 'page');
        for ($page = $step['page']; $page <= ($step['last_page'] ?? $step['page']); $page++) {
            $lines = $this->pageLines($actor, $version, $page);
            $selection = $pageLines[$page] ?? $step;
            $pageRows = 0;
            for ($line = $selection['first_line']; $line <= $selection['last_line']; $line++) {
                $raw = $lines[$line - 1] ?? '';
                if (trim($raw) === '') {
                    continue;
                }
                $values = preg_split('/ {2,}|\t+/', trim($raw)) ?: [];
                if (count($values) !== count($step['columns'])) {
                    throw ValidationException::withMessages(['steps' => 'PDF page '.$page.' line '.$line.' has '.count($values).' cells; expected '.count($step['columns']).'. Select a rectangular text table or change the line range.']);
                }
                $rows[] = ['data' => array_combine($step['columns'], $values),
                    'lineage' => [['version_id' => $version->id, 'payload_locator' => 'pdf:page:'.$page.':line:'.$line]],
                    'source_text' => trim($raw)];
                $pageRows++;
                if (count($rows) > 200) {
                    throw ValidationException::withMessages(['steps' => 'Select at most 200 data rows for one extraction.']);
                }
            }
            if ($pageRows === 0) {
                throw ValidationException::withMessages(['steps' => 'No selectable text rows were found on PDF page '.$page.' in the selected range. Adjust the page or line range; OCR is not enabled.']);
            }
        }

        return $rows;
    }
}
