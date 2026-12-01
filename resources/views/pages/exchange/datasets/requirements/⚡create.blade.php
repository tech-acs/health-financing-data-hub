<?php

use App\Models\ExchangeAdmissionPolicy;
use App\Services\Exchange\ExchangeDatasetService;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

new class extends Component
{
    public string $reviewDatasetKey = '';
    public bool $requiresReview = true;

    public function save(ExchangeDatasetService $service): void
    {
        abort_unless(auth()->user()->can('manage:ingestion-pipelines'), 403);
        if (ExchangeAdmissionPolicy::query()->where('country_code', auth()->user()->country_code)
            ->where('dataset_key', mb_strtolower($this->reviewDatasetKey))->exists()) {
            throw ValidationException::withMessages(['reviewDatasetKey' => 'This dataset key already has a requirement. Edit the existing rule instead.']);
        }
        $service->requireReview(auth()->user(), $this->reviewDatasetKey, $this->requiresReview);
        $this->redirectRoute('exchange.datasets.requirements.index');
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data warehouse', 'url' => route('exchange.datasets.index')], ['label' => 'Admission requirements', 'url' => route('exchange.datasets.requirements.index')], ['label' => 'New requirement']]" />
    <x-layout.page-header eyebrow="Data warehouse" title="New admission requirement" description="This rule applies to future outputs using the stable dataset key." />
    <x-ui.panel title="Review policy">
        @if ($errors->any())<x-ui.alert variant="danger" title="Requirement needs attention">{{ implode(' ', $errors->all()) }}</x-ui.alert>@endif
        <form wire:submit="save" class="mt-4 grid items-end gap-4 sm:grid-cols-2">
            <x-ui.input id="exchange-review-key" label="Dataset key in the admission contract" wire:model="reviewDatasetKey" required hint="Letters, numbers, dashes or underscores." />
            <x-ui.checkbox id="exchange-review-required" label="Require separate admission review" wire:model="requiresReview" />
            <div class="sm:col-span-2"><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">Save admission requirement</x-ui.button></div>
        </form>
    </x-ui.panel>
</div>
