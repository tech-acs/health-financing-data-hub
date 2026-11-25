<?php
use App\Livewire\Forms\TabularPreparationForm;
use App\Models\TabularPreparationRevision;
use App\Services\Processing\BuiltInPipelineService;
use App\Services\Processing\TabularPreparationService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    public TabularPreparationForm $form;
    #[Locked] public int $revisionId;
    public function mount(int $revision): void {
        $this->revisionId = $revision;
        $this->form->loadRevision($this->revision);
    }
    #[Computed]
    public function revision(): TabularPreparationRevision { return app(TabularPreparationService::class)->revision(auth()->user(), TabularPreparationRevision::findOrFail($this->revisionId)); }
    #[Computed]
    public function inputs(): \Illuminate\Support\Collection { return app(BuiltInPipelineService::class)->inputs(auth()->user()); }
    public function addField(): void { $this->form->addField(); }
    public function removeField(): void { $this->form->removeField(); }
    public function addHeader(): void { $this->form->addHeader(); }
    public function removeHeader(): void { $this->form->removeHeader(); }
    public function addExclusion(): void { $this->form->addExclusion(); }
    public function removeExclusion(): void { $this->form->removeExclusion(); }
    public function save(): void { $this->form->save($this->revision); unset($this->revision); }
    public function makeAvailable(TabularPreparationService $service): void {
        $service->makeAvailable(auth()->user(), $this->revision);
        unset($this->revision);
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Tabular dataset preparation', 'url' => route('processing.tabular.index')], ['label' => 'Configuration revision']]" />
    <x-layout.page-header eyebrow="Data processing" :title="$this->revision->name" :description="'Revision #'.$revisionId.' · '.$this->revision->status" />
    @if ($this->revision->status === 'DRAFT')
        <x-ui.panel title="Edit saved draft">@include('pages.processing.tabular._form')</x-ui.panel>
        <x-ui.button type="button" wire:click="makeAvailable" wire:loading.attr="disabled">Make saved draft available</x-ui.button>
    @else
        <x-ui.alert variant="info" title="Immutable available revision">Changes require an explicit new draft. Execution always pins this exact revision.</x-ui.alert>
        <x-ui.panel title="Pinned interpretation">
            <pre class="overflow-x-auto whitespace-pre-wrap break-all text-sm">{{ json_encode($this->revision->configuration, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
            <p class="mt-4 break-all text-sm text-muted">SHA-256: {{ $this->revision->content_hash }}</p>
        </x-ui.panel>
        @can('manage:ingestion-pipelines')<x-ui.button variant="secondary" :href="route('processing.tabular.create', ['copy' => $revisionId])">Copy to a new draft</x-ui.button>@endcan
    @endif
    @if (auth()->user()->can('execute:tabular-preparation') || auth()->user()->can('manage:ingestion-pipelines'))<x-ui.button variant="secondary" :href="route('processing.tabular.start')">Preview or start a run</x-ui.button>@endif
</div>
