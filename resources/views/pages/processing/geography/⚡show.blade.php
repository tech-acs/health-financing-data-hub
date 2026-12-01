<?php

use App\Models\ExchangeAdmissionReview;
use App\Models\ExchangeDataset;
use App\Models\ProcessingRun;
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
        abort_unless(count($run->configuration['inputs'] ?? []) === 1
            && collect($run->configuration['steps'] ?? [])->isNotEmpty()
            && collect($run->configuration['steps'])->every(fn (array $step): bool => $step['type'] === 'aggregate'
                && isset($step['geography_field'], $step['target_level'])), 404);

        return $run;
    }

    #[Computed]
    public function reviews(): \Illuminate\Support\Collection
    {
        return ExchangeAdmissionReview::query()->where('processing_run_id', $this->run->id)->get()->keyBy('output_name');
    }

    #[Computed]
    public function admitted(): \Illuminate\Support\Collection
    {
        return ExchangeDataset::query()->where('processing_run_id', $this->run->id)->get()->keyBy('output_name');
    }
};
?>
<div class="space-y-6">
    @php($run = $this->run)
    <x-layout.breadcrumbs :items="[['label' => 'Geographic roll-up', 'url' => route('processing.geography.index')], ['label' => 'Run #'.$run->id]]" />
    <x-layout.page-header eyebrow="Data processing" :title="'Geographic roll-up run #'.$run->id" :description="'Status: '.str($run->status)->lower()->headline()" />
    @if ($run->audit_redacted)
        <x-ui.alert variant="warning" title="Source access changed">Run metadata is retained, but input and output rows are hidden because access to the original lake version is restricted.</x-ui.alert>
    @elseif ($run->status === 'FAILED')
        <x-ui.alert variant="danger" title="Run failed">No output was submitted for warehouse admission. Correct the input or recipe and start a new run.</x-ui.alert>
    @endif
    @foreach ($run->findings as $field => $messages)
        <x-ui.alert variant="{{ $run->status === 'FAILED' ? 'danger' : 'info' }}" :title="str($field)->headline()">{{ implode(' ', $messages) }}</x-ui.alert>
    @endforeach
    <x-ui.panel title="Pinned lake input">
        @foreach ($run->inputs as $name => $input)
            <p class="break-all text-sm text-muted">{{ $name }} · Lake version #{{ $input['version_id'] }} · SHA-256 {{ $input['checksum'] }}</p>
        @endforeach
        <p class="mt-2 text-sm text-muted">{{ $run->configuration['name'] }} · recipe v{{ $run->configuration['version'] }} · {{ $run->created_at }}</p>
    </x-ui.panel>
    @foreach ($run->configuration['outputs'] as $output)
        @php($rows = $run->results[$output] ?? [])
        @php($review = $this->reviews->get($output))
        @php($dataset = $this->admitted->get($output))
        <x-ui.panel :title="str($output)->replace('_', ' ')->headline()" :description="$run->audit_redacted ? 'Results hidden · '.$output : count($rows).' result '.(count($rows) === 1 ? 'row' : 'rows').' · '.$output">
            @if ($dataset)
                <x-ui.badge variant="success">Admitted to warehouse</x-ui.badge>
                <div class="mt-3"><x-ui.button variant="secondary" :href="route('exchange.datasets.show', $dataset)">Inspect warehouse dataset</x-ui.button></div>
            @elseif ($review)
                <x-ui.badge :variant="$review->status === 'REJECTED' ? 'danger' : 'warning'">{{ str($review->status)->lower()->headline() }} admission review</x-ui.badge>
            @elseif ($run->status === 'SUCCEEDED')
                <x-ui.badge variant="info">Not submitted · no warehouse contract</x-ui.badge>
            @endif
            @if (! $run->audit_redacted)
                @foreach (array_slice($rows, 0, 10) as $row)
                    <dl class="mt-3 grid gap-2 rounded border border-border bg-surface-muted p-3 text-sm sm:grid-cols-2 lg:grid-cols-3" wire:key="rollup-{{ $run->id }}-{{ $output }}-{{ $loop->index }}">
                        @foreach ($row['data'] as $field => $value)
                            <div class="min-w-0"><dt class="text-xs font-semibold text-muted">{{ $field }}</dt><dd class="break-words text-foreground">{{ is_scalar($value) ? $value : json_encode($value) }}</dd></div>
                        @endforeach
                        <div class="min-w-0"><dt class="text-xs font-semibold text-muted">Source lineage</dt><dd class="break-words text-foreground">{{ json_encode($row['lineage']) }}</dd></div>
                    </dl>
                @endforeach
                @if (count($rows) > 10)<p class="mt-3 text-sm text-muted">Showing 10 of {{ count($rows) }} result rows.</p>@endif
            @endif
        </x-ui.panel>
    @endforeach
</div>
