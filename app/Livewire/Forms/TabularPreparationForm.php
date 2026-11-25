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

    public string $headers = '';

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
        $this->headers = implode("\n", $settings['expected_headers']);
        $this->coverage = $settings['coverage'] ?? '';
        $this->requiresReview = $settings['requires_review'];
        $this->fields = $settings['fields'];
    }

    public function save(?TabularPreparationRevision $draft = null): TabularPreparationRevision
    {
        $this->validate(['versionId' => ['required', 'integer']]);

        return app(TabularPreparationService::class)->saveDraft(auth()->user(), $this->versionId, [
            'name' => $this->name, 'target_series' => $this->targetSeries, 'description' => $this->description,
            'expected_headers' => explode("\n", str_replace("\r\n", "\n", $this->headers)),
            'coverage' => $this->coverage === '' ? null : $this->coverage, 'requires_review' => $this->requiresReview,
            'fields' => $this->fields,
        ], $draft);
    }
}
