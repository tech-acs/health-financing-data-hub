<?php

namespace App\Livewire\Forms;

use App\Models\TabularPreparationRevision;
use App\Services\Processing\TabularPreparationService;
use Livewire\Attributes\Locked;
use Livewire\Form;

class TabularPreparationForm extends Form
{
    public ?int $versionId = null;

    #[Locked]
    public ?int $copiedFromRevisionId = null;

    public string $name = '';

    public string $targetSeries = '';

    public string $description = '';

    public string $grain = '';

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

    public ?int $compatibilityBaselineId = null;

    public string $compatibilityReason = '';

    public bool $compatibilityAcknowledged = false;

    public bool $excludeBlankRows = false;

    public string $uniqueKey = '';

    /** @var list<array{from: int, to: int, reason: string}> */
    public array $exclusions = [];

    /** @var array<int, string> */
    public array $missingTokens = [];

    /** @var array<int, string> */
    public array $trueTokens = [];

    /** @var array<int, string> */
    public array $falseTokens = [];

    /** @var list<array<string, mixed>> */
    public array $fields = [['position' => 1, 'name' => '', 'meaning' => '', 'required' => true, 'type' => 'text', 'group_separator' => '']];

    public function addExclusion(): void
    {
        if (count($this->exclusions) < 1000) {
            $this->exclusions[] = ['from' => 1, 'to' => 1, 'reason' => ''];
        }
    }

    public function removeExclusion(): void
    {
        array_pop($this->exclusions);
    }

    public function addField(): void
    {
        if (count($this->fields) < 100) {
            $this->fields[] = ['position' => 1, 'name' => '', 'meaning' => '', 'required' => false, 'type' => 'text', 'group_separator' => ''];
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
            $index = array_key_last($this->fields);
            unset($this->missingTokens[$index], $this->trueTokens[$index], $this->falseTokens[$index]);
            array_pop($this->fields);
        }
    }

    public function loadRevision(TabularPreparationRevision $revision): void
    {
        $settings = $revision->configuration;
        $this->versionId = $revision->reference_version_id;
        $this->copiedFromRevisionId = $settings['copied_from_revision_id'] ?? null;
        $this->name = $settings['name'];
        $this->targetSeries = $settings['target_series'];
        $this->description = $settings['description'];
        $this->grain = $settings['grain'] ?? '';
        $this->headers = $settings['expected_headers'] ?: [''];
        $this->encoding = $settings['parser']['encoding'];
        $this->delimiter = $settings['parser']['delimiter'] === "\t" ? 'tab' : $settings['parser']['delimiter'];
        $this->headerMode = $settings['parser']['header_record'] === null ? 'none' : 'row';
        $this->headerRecord = $settings['parser']['header_record'] ?? 1;
        $this->expectedWidth = $settings['expected_width'] ?? count($settings['expected_headers']);
        $this->headerlessAcknowledged = $settings['headerless_acknowledged'] ?? false;
        $this->coverage = $settings['coverage'] ?? '';
        $this->requiresReview = $settings['requires_review'];
        $this->compatibilityBaselineId = $settings['compatibility_baseline_id'] ?? null;
        $this->compatibilityReason = $settings['compatibility_reason'] ?? '';
        $this->compatibilityAcknowledged = false;
        $this->fields = $settings['fields'];
        $this->excludeBlankRows = $settings['exclude_blank_rows'] ?? false;
        $this->uniqueKey = implode("\n", $settings['unique_key'] ?? []);
        $this->exclusions = $settings['exclusions'] ?? [];
        foreach ($this->fields as $index => $field) {
            $this->missingTokens[$index] = implode("\n", $field['missing_tokens'] ?? []);
            $this->trueTokens[$index] = implode("\n", $field['true_tokens'] ?? []);
            $this->falseTokens[$index] = implode("\n", $field['false_tokens'] ?? []);
        }
    }

    public function save(?TabularPreparationRevision $draft = null): TabularPreparationRevision
    {
        $this->validate(['versionId' => ['required', 'integer'], 'headerMode' => ['required', 'in:row,none']]);
        $fields = $this->fields;
        foreach ($fields as $index => &$field) {
            $field['missing_tokens'] = $this->tokens($this->missingTokens[$index] ?? '');
            if (($field['type'] ?? 'text') === 'boolean') {
                $field['true_tokens'] = $this->tokens($this->trueTokens[$index] ?? '');
                $field['false_tokens'] = $this->tokens($this->falseTokens[$index] ?? '');
            }
        }
        unset($field);

        $revision = app(TabularPreparationService::class)->saveDraft(auth()->user(), $this->versionId, [
            'name' => $this->name, 'target_series' => $this->targetSeries, 'description' => $this->description,
            'grain' => $this->grain === '' ? null : $this->grain,
            'copied_from_revision_id' => $this->copiedFromRevisionId,
            'parser' => ['format' => 'CSV', 'encoding' => $this->encoding, 'delimiter' => $this->delimiter === 'tab' ? "\t" : $this->delimiter,
                'header_record' => $this->headerMode === 'none' ? null : $this->headerRecord],
            'expected_headers' => $this->headerMode === 'none' ? [] : $this->headers,
            'expected_width' => $this->expectedWidth, 'headerless_acknowledged' => $this->headerlessAcknowledged,
            'coverage' => $this->coverage === '' ? null : $this->coverage, 'requires_review' => $this->requiresReview,
            'compatibility_baseline_id' => $this->compatibilityBaselineId,
            'compatibility_reason' => $this->compatibilityReason === '' ? null : $this->compatibilityReason,
            'compatibility_acknowledged' => $this->compatibilityAcknowledged,
            'fields' => $fields, 'exclusions' => $this->exclusions, 'exclude_blank_rows' => $this->excludeBlankRows,
            'unique_key' => $this->tokens($this->uniqueKey),
        ], $draft);

        $this->compatibilityAcknowledged = false;

        return $revision;
    }

    /** @return list<string> */
    private function tokens(string $text): array
    {
        return $text === '' ? [] : explode("\n", str_replace("\r\n", "\n", $text));
    }
}
