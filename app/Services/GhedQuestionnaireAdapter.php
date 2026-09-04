<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use ZipArchive;

class GhedQuestionnaireAdapter
{
    /** @param array<string, string|null> $values @param list<string> $requiredCells */
    public function populate(string $contents, array $values, array $requiredCells, string $extension): string
    {
        return strtolower($extension) === 'xlsx'
            ? $this->populateXlsx($contents, $values, $requiredCells)
            : $this->populateCsv($contents, $values, $requiredCells);
    }

    /** @param array<string, string|null> $values @param list<string> $requiredCells */
    private function populateCsv(string $contents, array $values, array $requiredCells): string
    {
        $lines = preg_split('/\r?\n/', trim($contents));
        if ($lines === false || $lines === []) {
            throw new \RuntimeException('The GHED questionnaire CSV is empty.');
        }
        $found = [];
        foreach ($lines as $index => $line) {
            $columns = str_getcsv($line);
            $cell = trim((string) ($columns[0] ?? ''));
            if (isset($values[$cell])) {
                if (isset($found[$cell])) {
                    throw new \RuntimeException("The GHED questionnaire contains duplicate cell {$cell}.");
                }
                $columns[1] = (string) $values[$cell];
                $lines[$index] = implode(',', array_map(fn (string $column): string => str_contains($column, ',') ? '"'.str_replace('"', '""', $column).'"' : $column, $columns));
                $found[$cell] = true;
            }
        }
        $missing = array_values(array_diff($requiredCells, array_keys($found)));
        if ($missing !== []) {
            throw new \RuntimeException('The GHED questionnaire is missing required CSV cells: '.implode(', ', $missing).'.');
        }

        return implode("\n", $lines)."\n";
    }

    /** @param array<string, string|null> $values @param list<string> $requiredCells */
    private function populateXlsx(string $contents, array $values, array $requiredCells): string
    {
        $source = tempnam(sys_get_temp_dir(), 'ghed-source-');
        $output = sys_get_temp_dir().'/ghed-output-'.str()->uuid();
        if ($source === false || ! mkdir($output)) {
            throw new \RuntimeException('Temporary GHED workbook storage could not be created.');
        }
        file_put_contents($source, $contents);
        $zip = new ZipArchive;
        if ($zip->open($source) !== true || $zip->extractTo($output) !== true) {
            throw new \RuntimeException('The GHED questionnaire workbook is not a valid XLSX file.');
        }
        foreach ($requiredCells as $cell) {
            $sheet = null;
            $document = null;
            foreach (glob($output.'/xl/worksheets/sheet*.xml') ?: [] as $candidate) {
                $candidateDocument = new \DOMDocument;
                if (! $candidateDocument->load($candidate)) {
                    continue;
                }
                $candidateXPath = new \DOMXPath($candidateDocument);
                $candidateXPath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $nodes = $candidateXPath->query("//x:c[@r='{$cell}']");
                if ($nodes !== false && $nodes->length > 0) {
                    $sheet = $candidate;
                    $document = $candidateDocument;
                    break;
                }
            }
            if ($sheet === null || ! $document instanceof \DOMDocument) {
                throw new \RuntimeException("The GHED questionnaire is missing required cell {$cell}.");
            }
            $xpath = new \DOMXPath($document);
            $xpath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $node = $xpath->query("//x:c[@r='{$cell}']")->item(0);
            if (! $node instanceof \DOMElement) {
                throw new \RuntimeException("The GHED questionnaire cell {$cell} is malformed.");
            }
            $node->setAttribute('t', 'inlineStr');
            while ($node->firstChild !== null) {
                $node->removeChild($node->firstChild);
            }
            $inline = $document->createElement('is');
            $inline->appendChild($document->createElement('t', (string) ($values[$cell] ?? '')));
            $node->appendChild($inline);
            $document->save($sheet);
        }
        $zip->close();
        $result = tempnam(sys_get_temp_dir(), 'ghed-result-');
        $resultZip = new ZipArchive;
        if ($result === false || $resultZip->open($result, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('The populated GHED workbook could not be created.');
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($output, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $name = ltrim(str_replace($output, '', $file->getPathname()), '/');
            $resultZip->addFile($file->getPathname(), $name);
            $resultZip->setMtimeName($name, 0);
        }
        $resultZip->close();
        $populated = file_get_contents($result);
        unlink($source);
        unlink($result);
        File::deleteDirectory($output);

        return $populated;
    }
}
