<?php

use App\Models\ProcessingRun;
use App\Services\Exchange\ExchangeDatasetService;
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
        app(ProcessingWorkflowService::class)->viewRun(auth()->user(), ProcessingRun::findOrFail($run));
    }

    #[Computed]
    public function selectedRun(): ProcessingRun
    {
        return app(ProcessingWorkflowService::class)->viewRun(auth()->user(), ProcessingRun::findOrFail($this->runId));
    }

    #[Computed]
    public function reviews(): \Illuminate\Support\Collection
    {
        return app(ExchangeDatasetService::class)->runReviews(auth()->user(), $this->selectedRun);
    }

};
?>
<div class="space-y-6">
    @php($run = $this->selectedRun)
    <x-layout.breadcrumbs :items="[['label' => 'Custom workflows', 'url' => route('processing.workflows.index')], ['label' => 'Run #'.$run->id]]" />
    <x-layout.page-header eyebrow="Data processing" :title="'Run #'.$run->id" description="Inspect pinned inputs, findings and results without changing the saved workflow." />
    <x-ui.panel :title="'Run #'.$run->id" description="Processor versions, findings, intermediate and selected results remain inspectable here.">
        @if ($run->audit_redacted)<x-ui.alert variant="warning" title="Source access changed">Run metadata is retained for audit. Result rows are hidden because current source access is restricted.</x-ui.alert>@endif
        <x-ui.badge :variant="match ($run->status) {'SUCCEEDED' => 'success', 'AWAITING_VERIFICATION' => 'warning', default => 'danger'}">{{ str($run->status)->lower()->headline() }}</x-ui.badge>
        <p class="mt-3 text-sm text-muted">Workflow: {{ $run->configuration['name'] }} · v{{ $run->configuration['version'] }} · Started {{ $run->created_at->format('Y-m-d H:i') }}</p>
        @foreach ($run->inputs as $name => $input)
            <p class="mt-2 break-all text-xs text-muted">{{ $name }}: {{ ($input['source'] ?? 'warehouse') === 'warehouse' ? 'Data lake' : 'Data warehouse' }} version #{{ $input['version_id'] }} · SHA-256 {{ $input['checksum'] }}</p>
        @endforeach
        <p class="mt-2 text-xs text-muted">Processor versions: {{ json_encode($run->processor_versions) }} · Parameters: {{ json_encode($run->parameters) }}</p>
        @foreach ($run->configuration['steps'] as $step)
            @if ($step['type'] === 'map')<p class="mt-2 break-words text-xs text-muted">Mapping: {{ $step['mapping']['name'] }} · v{{ $step['mapping']['version'] }} · #{{ $step['mapping']['id'] }} · Rules: {{ json_encode($step['mapping']['fields']) }}</p>@endif
            @if ($step['type'] === 'check')<p class="mt-2 break-words text-xs text-muted">Check {{ $step['output'] }} · {{ $step['severity'] }} · Required: {{ implode(', ', $step['required_fields']) ?: 'none' }} · Unique key: {{ implode(', ', $step['unique_by'] ?? []) ?: 'none' }} @if (isset($step['allowed_field'])) · Allowed {{ $step['allowed_field'] }}: {{ implode(', ', $step['allowed_values']) }} @endif</p>@endif
            @if ($step['type'] === 'convert_unit')<p class="mt-2 break-words text-xs text-muted">Unit conversion {{ $step['value_field'] }} ({{ $step['source_unit'] }}) × {{ $step['factor'] }} → {{ $step['target_field'] }} ({{ $step['target_unit'] }})</p>@endif
            @if ($step['type'] === 'extract_pdf')
                <p class="mt-2 text-xs text-muted">Text PDF table · Pages {{ $step['page'] }}–{{ $step['last_page'] ?? $step['page'] }} · Default data lines {{ $step['first_line'] }}–{{ $step['last_line'] }} · Columns: {{ implode(', ', $step['columns']) }}</p>
                @foreach ($step['page_lines'] ?? [] as $selection)<p class="mt-1 text-xs text-muted">Page {{ $selection['page'] }}: lines {{ $selection['first_line'] }}–{{ $selection['last_line'] }}</p>@endforeach
            @endif
        @endforeach
        @if ($run->status === 'AWAITING_VERIFICATION' && ! $run->audit_redacted && $run->executed_by_user_id === auth()->id())
            <div class="mt-5"><x-ui.alert variant="warning" title="Candidate rows require verification">These results are not verified or eligible for warehouse review. Compare them against the preserved PDF before continuing.</x-ui.alert></div>
            <div class="mt-3"><x-ui.button :href="route('processing.runs.verify', $run)">Review extracted rows</x-ui.button></div>
        @endif
        @if ($run->status === 'SUCCEEDED' && auth()->user()->can('view:exchange-datasets'))<x-ui.button variant="secondary" :href="route('exchange.datasets.index')">Browse data warehouse</x-ui.button>@endif
        @foreach ($run->findings as $field => $messages)
            <x-ui.alert :variant="in_array($field, ['checks', 'check_warnings', 'admission'], true) && $run->status === 'SUCCEEDED' ? 'warning' : 'danger'" :title="match ($field) {'checks' => 'Check results', 'check_warnings' => 'Check findings', default => str($field)->headline()}">{{ implode(' ', $messages) }}</x-ui.alert>
        @endforeach
        @if ($run->executed_by_user_id === auth()->id())
            @foreach ($this->reviews as $review)
                <div class="mt-3" wire:key="run-review-{{ $review->id }}"><x-ui.badge :variant="match ($review->status) {'APPROVED' => 'success', 'REJECTED' => 'danger', default => 'warning'}">{{ $review->output_name }} · {{ str($review->status)->lower()->headline() }} review</x-ui.badge>
                    @foreach ($review->findings as $finding)<p class="mt-2 text-sm text-danger">{{ $finding }}</p>@endforeach
                    @if ($review->status === 'REJECTED')<p class="text-sm text-muted">Correct the configuration or source and start a new run for review.</p>@endif
                </div>
            @endforeach
        @endif
        @foreach ($run->results as $name => $rows)
            <section class="mt-5 space-y-3" aria-label="{{ $name }} results">
                <h2 class="text-sm font-semibold text-foreground">{{ $name }} @if (in_array($name, $run->configuration['outputs'], true)) · Selected output @else · Intermediate/input @endif</h2>
                @foreach ($rows as $row)
                    <dl class="grid gap-2 rounded border border-border bg-surface-muted p-3 text-sm sm:grid-cols-2 lg:grid-cols-3" wire:key="result-{{ $run->id }}-{{ $name }}-{{ $loop->index }}">
                        @foreach ($row['data'] as $field => $value)<div class="min-w-0"><dt class="text-xs font-semibold text-muted">{{ $field }}</dt><dd class="break-words text-foreground">{{ is_scalar($value) ? $value : json_encode($value) }}</dd></div>@endforeach
                        @if (isset($row['source_text']))<div class="min-w-0 sm:col-span-2 lg:col-span-3"><dt class="text-xs font-semibold text-muted">Original PDF line</dt><dd class="break-words text-foreground">{{ $row['source_text'] }}</dd></div>@endif
                        <div class="min-w-0"><dt class="text-xs font-semibold text-muted">Source lineage</dt><dd class="break-words text-foreground">{{ json_encode($row['lineage']) }}</dd></div>
                    </dl>
                @endforeach
            </section>
        @endforeach
    </x-ui.panel>
</div>
