<?php

use App\Models\ExchangeAdmissionReview;
use App\Models\ExchangeDataset;
use App\Models\ProcessingRun;
use App\Services\Processing\HaptHandoffService;
use App\Services\Processing\ProcessingWorkflowService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public int $runId;

    public function mount(int $run): void
    {
        $this->runId = $run;
    }

    #[Computed]
    public function run(): ProcessingRun
    {
        $run = app(ProcessingWorkflowService::class)->viewRun(auth()->user(), ProcessingRun::findOrFail($this->runId));
        abort_unless(($run->configuration['exchange'][HaptHandoffService::OUTPUT]['handoff']['kind'] ?? null) === 'hapt', 404);

        return $run;
    }

    #[Computed]
    public function review(): ?ExchangeAdmissionReview
    {
        return ExchangeAdmissionReview::query()->where('processing_run_id', $this->run->id)->where('output_name', HaptHandoffService::OUTPUT)->first();
    }

    #[Computed]
    public function admitted(): ?ExchangeDataset
    {
        return ExchangeDataset::query()->where('processing_run_id', $this->run->id)->where('output_name', HaptHandoffService::OUTPUT)->first();
    }
};
?>
<div class="space-y-6">
    @php($run = $this->run)
    <x-layout.breadcrumbs :items="[['label' => 'HAPT handoff', 'url' => route('processing.hapt.index')], ['label' => 'Run #'.$run->id]]" />
    <x-layout.page-header eyebrow="Data processing" :title="'HAPT handoff run #'.$run->id" :description="'Status: '.str($run->status)->lower()->headline()" />
    @if ($run->audit_redacted)<x-ui.alert variant="warning" title="Source access changed">The pinned original is no longer available to you. Results are hidden.</x-ui.alert>
    @elseif ($run->status === 'FAILED')<x-ui.alert variant="danger" title="Run failed">No handoff dataset was submitted for admission.</x-ui.alert>@endif
    @foreach ($run->findings as $field => $messages)<x-ui.alert variant="warning" :title="str($field)->headline()">{{ implode(' ', $messages) }}</x-ui.alert>@endforeach
    <x-ui.panel title="Pinned source and admission">
        <p class="text-sm text-muted">Lake #{{ $run->inputs['source']['version_id'] }} · SHA-256 {{ $run->inputs['source']['checksum'] }} · Recipe v{{ $run->configuration['version'] }}</p>
        @if ($this->admitted)
            <x-ui.badge variant="success">Admitted to warehouse</x-ui.badge>
            <div class="mt-3"><x-ui.button :href="route('exchange.datasets.show', $this->admitted)" variant="secondary">Inspect dataset and export handoff</x-ui.button></div>
        @elseif ($this->review)<x-ui.badge variant="warning">{{ str($this->review->status)->lower()->headline() }} admission review</x-ui.badge>
        @endif
        @if (! $run->audit_redacted)<p class="mt-3 text-sm text-muted">{{ count($run->results[HaptHandoffService::OUTPUT] ?? []) }} prepared expenditure rows. Nothing has been sent to HAPT.</p>@endif
    </x-ui.panel>
</div>
