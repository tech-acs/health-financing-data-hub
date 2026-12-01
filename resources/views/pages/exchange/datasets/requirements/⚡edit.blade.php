<?php

use App\Models\ExchangeAdmissionPolicy;
use App\Services\Exchange\ExchangeDatasetService;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public int $requirementId;
    public bool $requiresReview = true;

    public function mount(int $requirement): void
    {
        abort_unless(auth()->user()->can('manage:ingestion-pipelines'), 403);
        $policy = ExchangeAdmissionPolicy::query()->where('country_code', auth()->user()->country_code)->findOrFail($requirement);
        $this->requirementId = $policy->id;
        $this->requiresReview = $policy->requires_review;
    }

    public function save(ExchangeDatasetService $service): void
    {
        $policy = ExchangeAdmissionPolicy::query()->where('country_code', auth()->user()->country_code)->findOrFail($this->requirementId);
        $service->requireReview(auth()->user(), $policy->dataset_key, $this->requiresReview);
        $this->redirectRoute('exchange.datasets.requirements.index');
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data warehouse', 'url' => route('exchange.datasets.index')], ['label' => 'Admission requirements', 'url' => route('exchange.datasets.requirements.index')], ['label' => 'Edit requirement']]" />
    <x-layout.page-header eyebrow="Data warehouse" title="Edit admission requirement" description="Changes apply to future outputs; earlier decisions remain associated with their runs." />
    <x-ui.panel title="Review policy">
        <form wire:submit="save" class="space-y-4">
            <x-ui.checkbox id="exchange-review-required" label="Require separate admission review" wire:model="requiresReview" />
            <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">Save requirement</x-ui.button>
        </form>
    </x-ui.panel>
</div>
