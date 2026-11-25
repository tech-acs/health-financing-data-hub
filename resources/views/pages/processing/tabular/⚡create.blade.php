<?php
use App\Livewire\Forms\TabularPreparationForm;
use App\Models\TabularPreparationRevision;
use App\Services\Processing\BuiltInPipelineService;
use App\Services\Processing\TabularPreparationService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    public TabularPreparationForm $form;
    public function mount(): void {
        $this->authorize('manage:ingestion-pipelines');
        if (request()->integer('copy') > 0) {
            $origin = app(TabularPreparationService::class)->revision(auth()->user(), TabularPreparationRevision::findOrFail(request()->integer('copy')));
            abort_unless($origin->status === 'AVAILABLE', 403);
            $this->form->loadRevision($origin);
            $this->form->copiedFromRevisionId = $origin->id;
            $this->form->compatibilityBaselineId = null;
            $this->form->compatibilityReason = '';
        }
    }
    #[Computed]
    public function inputs(): \Illuminate\Support\Collection { return app(BuiltInPipelineService::class)->inputs(auth()->user()); }
    public function addField(): void { $this->form->addField(); }
    public function removeField(): void { $this->form->removeField(); }
    public function addHeader(): void { $this->form->addHeader(); }
    public function removeHeader(): void { $this->form->removeHeader(); }
    public function addExclusion(): void { $this->form->addExclusion(); }
    public function removeExclusion(): void { $this->form->removeExclusion(); }
    public function save(): void {
        $revision = $this->form->save();
        $this->redirectRoute('processing.tabular.edit', ['revision' => $revision->id]);
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Tabular dataset preparation', 'url' => route('processing.tabular.index')], ['label' => 'New draft']]" />
    <x-layout.page-header eyebrow="Data processing" title="New preparation draft" description="Declare the interpretation for one lake series. Saving a draft does not execute preparation." />
    <x-ui.panel title="CSV table configuration">@include('pages.processing.tabular._form')</x-ui.panel>
</div>
