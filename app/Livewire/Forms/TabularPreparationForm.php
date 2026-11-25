<?php

namespace App\Livewire\Forms;

use App\Models\TabularPreparationRevision;
use App\Services\Processing\TabularPreparationService;
use Livewire\Form;

class TabularPreparationForm extends Form
{
    public ?int $versionId = null;

    public string $name = '';

    public string $targetSeries = '';

    public string $description = '';

    /** @var list<string> */
    public array $headers = [''];

    public string $encoding = 'UTF-8';

    public string $delimiter = ',';

    public string $headerMode = 'row';

    public int $headerRecord = 1;

    public int $expectedWidth = 1;

    public bool $headerlessAcknowledged = false;

    public string $coverage = '';

    public bool $requiresReview = false;

    /** @var list<array{position: int, name: string, meaning: string, required: bool}> */
    public array $fields = [['position' => 1, 'name' => '', 'meaning' => '', 'required' => true]];

    public function addField(): void
    {
        if (count($this->fields) < 100) {
            $this->fields[] = ['position' => 1, 'name' => '', 'meaning' => '', 'required' => false];
        }
    }

    public function addHeader(): void
    {
        if (count($this->headers) < 1000) {
            $this->headers[] = '';
        }
    }

    public function removeHeader(): void
    {
        if (count($this->headers) > 1) {
            array_pop($this->headers);
        }
    }

    public function removeField(): void
    {
        if (count($this->fields) > 1) {
            array_pop($this->fields);
        }
    }

    public function loadRevision(TabularPreparationRevision $revision): void
    {
        $settings = $revision->configuration;
        $this->versionId = $revision->reference_version_id;
        $this->name = $settings['name'];
        $this->targetSeries = $settings['target_series'];
        $this->description = $settings['description'];
        $this->headers = $settings['expected_headers'] ?: [''];
        $this->encoding = $settings['parser']['encoding'];
        $this->delimiter = $settings['parser']['delimiter'] === "\t" ? 'tab' : $settings['parser']['delimiter'];
        $this->headerMode = $settings['parser']['header_record'] === null ? 'none' : 'row';
        $this->headerRecord = $settings['parser']['header_record'] ?? 1;
        $this->expectedWidth = $settings['expected_width'] ?? count($settings['expected_headers']);
        $this->headerlessAcknowledged = $settings['headerless_acknowledged'] ?? false;
        $this->coverage = $settings['coverage'] ?? '';
        $this->requiresReview = $settings['requires_review'];
        $this->fields = $settings['fields'];
    }

    public function save(?TabularPreparationRevision $draft = null): TabularPreparationRevision
    {
        $this->validate(['versionId' => ['required', 'integer'], 'headerMode' => ['required', 'in:row,none']]);

        return app(TabularPreparationService::class)->saveDraft(auth()->user(), $this->versionId, [
            'name' => $this->name, 'target_series' => $this->targetSeries, 'description' => $this->description,
            'parser' => ['format' => 'CSV', 'encoding' => $this->encoding, 'delimiter' => $this->delimiter === 'tab' ? "\t" : $this->delimiter,
                'header_record' => $this->headerMode === 'none' ? null : $this->headerRecord],
            'expected_headers' => $this->headerMode === 'none' ? [] : $this->headers,
            'expected_width' => $this->expectedWidth, 'headerless_acknowledged' => $this->headerlessAcknowledged,
            'coverage' => $this->coverage === '' ? null : $this->coverage, 'requires_review' => $this->requiresReview,
            'fields' => $this->fields,
        ], $draft);
    }
}
