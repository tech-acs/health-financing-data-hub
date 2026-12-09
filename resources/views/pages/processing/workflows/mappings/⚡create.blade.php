<?php

use App\Services\Processing\ProcessingMappingService;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

new class extends Component
{
    public string $mappingName = '';

    public string $mappingFields = '';

    public function saveMapping(ProcessingMappingService $mappings): void
    {
        abort_unless(auth()->user()->can('manage:ingestion-pipelines'), 403);
        $fields = json_decode($this->mappingFields, true);
        if (! is_array($fields) || ! array_is_list($fields)) {
            throw ValidationException::withMessages(['mappingFields' => 'Enter a JSON list of mapped fields.']);
        }
        $mappings->configure(auth()->user(), ['name' => $this->mappingName, 'fields' => $fields]);
        $this->redirectRoute('processing.workflows.mappings.index');
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Custom workflows', 'url' => route('processing.workflows.index')], ['label' => 'Field mappings', 'url' => route('processing.workflows.mappings.index')], ['label' => 'New mapping']]" />
    <x-layout.page-header eyebrow="Data processing" title="New field mapping" description="Map source columns to dataset fields with optional value replacements. Saving a mapping does not run a workflow." />
    <x-ui.panel title="Field rules">
        @if ($errors->any())<x-ui.alert variant="danger" title="Mapping needs attention">{{ implode(' ', $errors->all()) }}</x-ui.alert>@endif
        <form wire:submit="saveMapping" class="grid gap-4 sm:grid-cols-2">
            <x-ui.input id="mapping-name" label="Mapping name" wire:model="mappingName" required />
            <div class="sm:col-span-2"><x-ui.textarea id="mapping-fields" label="Field rules (JSON list)" wire:model="mappingFields" required hint='Example: [{"source":"Org ID","target":"organization_id","required":true},{"source":"Kind","target":"category","required":true,"replacements":{"HC":"Health centre"}}]. To change a field meaning, declare source_meaning, target_meaning and a meaning_resolution rationale on its mapping rule.' /></div>
            <div class="sm:col-span-2"><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="saveMapping">Save mapping version</x-ui.button></div>
        </form>
    </x-ui.panel>
</div>
