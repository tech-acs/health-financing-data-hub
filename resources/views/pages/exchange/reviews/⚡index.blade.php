<?php

use App\Models\ExchangeAdmissionReview;
use App\Services\Exchange\ExchangeDatasetService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public ?int $reviewId = null;

    public string $decisionFinding = '';

    public string $correction = '';

    public ?string $message = null;

    public bool $showTechnicalDetails = false;

    public int $previewPage = 1;

    private ExchangeDatasetService $exchange;

    public function boot(ExchangeDatasetService $exchange): void
    {
        $this->exchange = $exchange;
    }

    public function mount(?int $review = null): void
    {
        $this->reviewId = $review;
    }

    #[Computed]
    public function reviews(): \Illuminate\Support\Collection
    {
        return $this->exchange->reviews(auth()->user());
    }

    #[Computed]
    public function selected(): ?ExchangeAdmissionReview
    {
        return $this->reviewId === null ? null : $this->exchange->inspectReview(auth()->user(), ExchangeAdmissionReview::findOrFail($this->reviewId));
    }

    #[Computed]
    public function canDecide(): bool
    {
        return $this->selected !== null && $this->exchange->canDecideReview(auth()->user(), $this->selected);
    }

    public function decide(string $decision): void
    {
        $review = $this->selected;
        abort_unless($review !== null, 404);
        $this->exchange->decide(auth()->user(), $review, $decision, $this->decisionFinding, $this->correction);
        $this->message = $decision === 'APPROVED' ? 'Output admitted to the data warehouse.' : 'Output rejected. The finding is available to the run owner.';
        $this->decisionFinding = '';
        $this->correction = '';
        unset($this->selected, $this->reviews);
    }

    public function openTechnicalDetails(): void
    {
        abort_unless($this->selected?->built_in_pipeline_run_id !== null, 404);
        $this->showTechnicalDetails = true;
    }

    public function closeTechnicalDetails(): void
    {
        $this->showTechnicalDetails = false;
        $this->dispatch('technical-details-closed', target: 'review-technical-details-trigger');
    }

    public function changePreviewPage(int $page): void
    {
        $review = $this->selected;
        abort_unless($review !== null, 404);
        $rows = $review->built_in_pipeline_run_id !== null
            ? $review->builtInRun->output
            : ($review->run->results[$review->output_name] ?? []);
        $this->previewPage = max(1, min($page, (int) max(1, ceil(count($rows) / 25))));
    }

    public function render(): mixed
    {
        return $this->view();
    }
};
?>

<div class="space-y-6" x-on:technical-details-closed.window="$nextTick(() => document.getElementById($event.detail.target)?.focus())">
    @php($breadcrumbs = auth()->user()->can('approve:review')
        ? [['label' => 'Data warehouse', 'url' => route('exchange.datasets.index')], ['label' => 'Admission reviews', 'url' => route('exchange.reviews.index')], ['label' => $this->selected ? 'Candidate' : 'Queue']]
        : [['label' => 'Tabular dataset preparation', 'url' => route('processing.tabular.index')], ['label' => 'Candidate inspection']])
    <x-layout.breadcrumbs :items="$breadcrumbs" />
    <x-layout.page-header eyebrow="Data warehouse" :title="$this->selected ? 'Candidate inspection and review' : 'Admission reviews'" description="Inspect the prepared output and its evidence before an authorized reviewer decides whether it enters the warehouse. Admission does not publish data publicly." />
    @if ($message)<x-ui.alert variant="success" title="Decision recorded">{{ $message }}</x-ui.alert>@endif
    @if ($errors->any())<x-ui.alert variant="danger" title="Decision needs attention">{{ implode(' ', $errors->all()) }}</x-ui.alert>@endif
    <div wire:loading><x-ui.skeleton class="h-24 w-full" /></div>
    @if ($this->selected)
        @php($review = $this->selected)
        @php($run = $review->builtInRun ?? $review->run)
        @if ($review->built_in_pipeline_run_id !== null)
        @if ($run->pipeline === 'standardize')
        <x-ui.panel :title="$run->configuration['name']" :description="'Prepared table · Run #'.$run->id.' · Lake version #'.$run->warehouse_dataset_version_id">
            <x-ui.badge :variant="match ($review->status) {'APPROVED' => 'success', 'REJECTED' => 'danger', default => 'warning'}">{{ str($review->status)->lower()->headline() }}</x-ui.badge>
            <p class="mt-3 text-sm text-muted">Target series: {{ $run->configuration['target_series'] }} · Coverage: {{ $run->configuration['coverage'] }} · {{ count($run->output) }} rows · Admission does not publish or select current.</p>
            @if (in_array($run->configuration['format'] ?? null, ['XLS', 'XLSX'], true))
                <p class="mt-2 text-sm text-muted">Worksheet rows used: Header {{ $run->configuration['header_row'] ?? 1 }} · Data {{ $run->configuration['first_row'] ?? 2 }}–{{ $run->configuration['last_row'] ?? 'end of sheet' }}@if (filled($run->configuration['excluded_rows'] ?? null)) · Excluded {{ $run->configuration['excluded_rows'] }}@endif</p>
            @endif
            @if (($run->statistics['rounded_cells'] ?? 0) > 0)
                <x-ui.alert variant="info" title="Decimal values rounded" class="mt-4">{{ $run->statistics['rounded_cells'] }} values were rounded half up to their selected decimal places. The preserved original was not changed.</x-ui.alert>
            @endif
            @if ($review->status === 'PENDING' && ! $this->canDecide)
                <x-ui.alert variant="warning" title="Awaiting independent approval" class="mt-4">You can inspect this candidate, but only an authorized reviewer with source access may approve or reject it. Run owners cannot decide their own runs.</x-ui.alert>
            @endif
            @if ($review->status === 'APPROVED')
                <p class="mt-3 text-sm text-muted">Approved and admitted to the warehouse; not published or selected as current.</p>
            @endif
            <section class="mt-5" aria-label="Output schema"><h2 class="font-semibold text-foreground">Schema and meaning</h2><dl class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">@foreach ($run->configuration['columns'] as $field)<div class="rounded border border-border bg-surface-muted p-3"><dt class="font-semibold">{{ $field['name'] }} ({{ $field['type'] }})</dt><dd class="text-sm text-muted">{{ $field['meaning'] }}</dd></div>@endforeach</dl></section>
            <section class="mt-5" aria-label="Provenance"><h2 class="font-semibold text-foreground">Input and interpretation</h2><p class="mt-2 text-sm text-muted">Lake version #{{ $run->warehouse_dataset_version_id }} · {{ $run->statistics['scanned'] ?? 0 }} source rows scanned · {{ $run->statistics['included'] ?? count($run->output) }} prepared rows</p>@foreach ($review->access_conditions as $condition)<p class="mt-2 text-sm text-muted">Source grant #{{ $condition['grant_id'] }} · {{ $condition['terms'] }}</p>@endforeach @foreach ($review->findings as $finding)<p class="mt-2 text-sm text-danger">{{ $finding }}</p>@endforeach<div class="mt-4"><x-ui.button id="review-technical-details-trigger" type="button" size="compact" variant="secondary" aria-haspopup="dialog" wire:click="openTechnicalDetails" wire:loading.attr="disabled" wire:target="openTechnicalDetails">View technical details</x-ui.button></div></section>
            <section class="mt-5" aria-label="Prepared rows"><h2 class="font-semibold text-foreground">Prepared rows</h2>
                <p class="mt-1 text-sm text-muted">Source order and configured field order are preserved. Scroll horizontally for wide tables. Missing values are labelled and are distinct from zero.</p>
                <div class="mt-3">@include('pages.processing.tabular._table', ['rows' => array_slice($run->output, ($previewPage - 1) * 25, 25), 'rowOffset' => ($previewPage - 1) * 25])</div>
                @if (count($run->output) > 25)<div class="mt-4 flex flex-wrap items-center gap-3 text-sm"><x-ui.button variant="secondary" wire:click="changePreviewPage({{ $previewPage - 1 }})" :disabled="$previewPage <= 1">Previous</x-ui.button><span>Page {{ $previewPage }} of {{ (int) ceil(count($run->output) / 25) }}</span><x-ui.button variant="secondary" wire:click="changePreviewPage({{ $previewPage + 1 }})" :disabled="$previewPage >= ceil(count($run->output) / 25)">Next</x-ui.button></div>@endif
            </section>
            @if ($review->status === 'PENDING' && $this->canDecide)<form class="mt-5 space-y-3" wire:submit.prevent="decide('APPROVED')">
                <x-ui.textarea id="review-finding" label="Decision note (optional when approving)" wire:model="decisionFinding" hint="A reason is required if rejecting." />
                <x-ui.textarea id="review-correction" label="Correction if rejecting" wire:model="correction" hint="Required for a rejection." />
                <div class="flex flex-wrap gap-3"><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="decide">Approve and admit</x-ui.button><x-ui.button type="button" variant="secondary" wire:click="decide('REJECTED')" wire:loading.attr="disabled" wire:target="decide">Reject</x-ui.button></div>
            </form>@endif
        </x-ui.panel>
        @if ($showTechnicalDetails)
            <x-ui.modal id="review-technical-details-title" title="Admission technical details" description="Read-only source identity, run configuration, and scan record." size="3xl" :focus-trap="true" close-action="closeTechnicalDetails">
                <div class="space-y-5">
                    <div><h3 class="text-sm font-semibold text-foreground">Source checksum (SHA-256)</h3><p class="mt-1 break-all font-mono text-xs text-muted">{{ $run->input_checksum }}</p></div>
                    <div><h3 class="text-sm font-semibold text-foreground">Run options</h3><pre class="mt-2 max-h-64 overflow-auto rounded-md border border-border bg-surface-muted p-3 text-xs text-foreground">{{ json_encode($run->configuration, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre></div>
                    <div><h3 class="text-sm font-semibold text-foreground">Runtime and scan</h3><pre class="mt-2 max-h-64 overflow-auto rounded-md border border-border bg-surface-muted p-3 text-xs text-foreground">{{ json_encode(['runtime' => $run->runtime, 'statistics' => $run->statistics], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre></div>
                </div>
            </x-ui.modal>
        @endif
        @else
        <x-ui.panel :title="$run->pipeline === 'pass-through' ? 'Pass-through candidate' : ($run->configuration['name'] ?? 'Tabular candidate')" :description="'Run #'.$run->id.' · Lake version #'.$run->warehouse_dataset_version_id">
            <x-ui.badge :variant="match ($review->status) {'APPROVED' => 'success', 'REJECTED' => 'danger', default => 'warning'}">{{ str($review->status)->lower()->headline() }}</x-ui.badge>
            <p class="mt-3 text-sm text-muted">Target: {{ $run->pipeline === 'pass-through' ? 'pass-through-'.$run->warehouse_dataset_version_id : $run->configuration['target_series'] }} · {{ count($run->output) }} rows · Admission does not publish the dataset.</p>
            <section class="mt-5" aria-label="Provenance"><h2 class="font-semibold text-foreground">Input and findings</h2>
                <p class="mt-2 text-sm text-muted">Data lake version #{{ $run->warehouse_dataset_version_id }} · SHA-256 {{ $run->input_checksum }}</p>
                @foreach ($review->access_conditions as $condition)<p class="mt-2 text-sm text-muted">Source grant #{{ $condition['grant_id'] }} · {{ $condition['terms'] }}</p>@endforeach
                @foreach ($review->findings as $finding)<p class="mt-2 text-sm text-danger">{{ $finding }}</p>@endforeach
            </section>
            <section class="mt-5" aria-label="Output preview"><h2 class="font-semibold text-foreground">Output preview</h2>
                @foreach (array_slice($run->output, ($previewPage - 1) * 25, 25) as $row)
                    <dl class="mt-3 grid gap-2 rounded border border-border p-3 text-sm sm:grid-cols-2 lg:grid-cols-3" wire:key="review-row-{{ $review->id }}-{{ $loop->index }}">
                        @foreach ($row['data'] as $name => $value)<div><dt class="text-xs font-semibold text-muted">{{ $name }}</dt><dd class="break-words text-foreground">{{ is_scalar($value) ? $value : json_encode($value) }}</dd></div>@endforeach
                    </dl>
                @endforeach
                @if (count($run->output) > 25)<div class="mt-4 flex flex-wrap items-center gap-3 text-sm"><x-ui.button variant="secondary" wire:click="changePreviewPage({{ $previewPage - 1 }})" :disabled="$previewPage <= 1">Previous</x-ui.button><span>Page {{ $previewPage }} of {{ (int) ceil(count($run->output) / 25) }}</span><x-ui.button variant="secondary" wire:click="changePreviewPage({{ $previewPage + 1 }})" :disabled="$previewPage >= ceil(count($run->output) / 25)">Next</x-ui.button></div>@endif
            </section>
            @if ($review->status === 'PENDING' && $this->canDecide)<form class="mt-5 space-y-3" wire:submit.prevent="decide('APPROVED')">
                <x-ui.textarea id="review-finding" label="Decision note (optional when approving)" wire:model="decisionFinding" hint="A reason is required if rejecting." />
                <x-ui.textarea id="review-correction" label="Correction if rejecting" wire:model="correction" hint="Required for a rejection." />
                <div class="flex flex-wrap gap-3"><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="decide">Approve and admit</x-ui.button><x-ui.button type="button" variant="secondary" wire:click="decide('REJECTED')" wire:loading.attr="disabled" wire:target="decide">Reject</x-ui.button></div>
            </form>@elseif ($review->status === 'PENDING')
                <x-ui.alert variant="warning" title="Awaiting approver" class="mt-5">Only an authorized approver with source access can admit this output.</x-ui.alert>
            @endif
        </x-ui.panel>
        @endif
        @else
        @php($contract = $run->configuration['exchange'][$review->output_name])
        <x-ui.panel :title="$contract['name']" :description="'Output '.$review->output_name.' · Run #'.$run->id.' · Workflow '.$run->configuration['name'].' v'.$run->configuration['version']">
            <x-ui.badge :variant="match ($review->status) {'APPROVED' => 'success', 'REJECTED' => 'danger', default => 'warning'}">{{ str($review->status)->lower()->headline() }}</x-ui.badge>
            <p class="mt-3 text-sm text-muted">@if (isset($contract['dataset_key'])) Dataset key: {{ $contract['dataset_key'] }} @else Legacy dataset key inferred from: {{ $contract['name'] }} @endif · Coverage: {{ $contract['coverage'] }} · Validation: passed · {{ count($run->results[$review->output_name] ?? []) }} output rows · Warehouse only, not publicly published</p>
            <section class="mt-5" aria-label="Output schema"><h2 class="font-semibold text-foreground">Schema and meaning</h2><dl class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">@foreach ($contract['fields'] as $field)<div class="rounded border border-border bg-surface-muted p-3"><dt class="font-semibold text-foreground">{{ $field['name'] }} ({{ $field['type'] }})</dt><dd class="text-sm text-muted">{{ $field['meaning'] }} @if (filled($field['unit'] ?? null)) · {{ $field['unit'] }} @endif</dd></div>@endforeach</dl></section>
            <section class="mt-5" aria-label="Provenance and validation"><h2 class="font-semibold text-foreground">Provenance and findings</h2>
                @foreach ($run->inputs as $name => $input)<p class="mt-2 break-all text-sm text-muted">{{ $name }} · {{ ($input['source'] ?? 'warehouse') === 'exchange' ? 'Data warehouse' : 'Data lake' }} version #{{ $input['version_id'] }} · SHA-256 {{ $input['checksum'] }}</p>@endforeach
                <p class="mt-2 text-sm text-muted">Processor versions: {{ json_encode($run->processor_versions) }}</p>
                <p class="mt-2 text-sm text-muted">Run parameters: {{ json_encode($run->parameters) }}</p>
                @foreach ($run->configuration['steps'] as $step)@if ($step['type'] === 'map')<p class="mt-2 text-sm text-muted">Mapping: {{ $step['mapping']['name'] }} v{{ $step['mapping']['version'] }} · Rules: {{ json_encode($step['mapping']['fields']) }}</p>@endif @endforeach
                @foreach ($run->configuration['steps'] as $step)@if ($step['type'] === 'check')<p class="mt-2 text-sm text-muted">Check {{ $step['output'] }} · {{ $step['severity'] }} · Required: {{ implode(', ', $step['required_fields']) ?: 'none' }} · Unique key: {{ implode(', ', $step['unique_by'] ?? []) ?: 'none' }} @if (isset($step['allowed_field'])) · Allowed {{ $step['allowed_field'] }}: {{ implode(', ', $step['allowed_values']) }} @endif</p>@endif @endforeach
                @foreach ($run->configuration['steps'] as $step)@if ($step['type'] === 'convert_unit')<p class="mt-2 text-sm text-muted">Unit conversion {{ $step['value_field'] }} ({{ $step['source_unit'] }}) × {{ $step['factor'] }} → {{ $step['target_field'] }} ({{ $step['target_unit'] }})</p>@endif @endforeach
                @foreach ($review->access_conditions as $condition)<p class="mt-2 text-sm text-muted">Source grant #{{ $condition['grant_id'] }} · {{ $condition['terms'] }}</p>@endforeach
                @foreach ($run->findings as $field => $messages)<p class="mt-2 text-sm text-muted">{{ match ($field) {'checks' => 'Check results', 'check_warnings' => 'Check findings', default => str($field)->headline()} }}: {{ implode(' ', $messages) }}</p>@endforeach
                @foreach ($review->findings as $finding)<p class="mt-2 text-sm text-danger">Decision finding: {{ $finding }}</p>@endforeach
                @if ($review->decided_at)<p class="mt-2 text-sm text-muted">{{ $review->status }} by user #{{ $review->reviewed_by_user_id }} on {{ $review->decided_at->format('Y-m-d H:i') }}</p>@endif
            </section>
            <section class="mt-5" aria-label="Output preview"><h2 class="font-semibold text-foreground">Output preview (first 25 rows)</h2>
                @foreach (array_slice($run->results[$review->output_name] ?? [], 0, 25) as $row)<dl class="mt-3 grid gap-2 rounded border border-border p-3 text-sm sm:grid-cols-2 lg:grid-cols-3" wire:key="review-row-{{ $review->id }}-{{ $loop->index }}">@foreach ($row['data'] as $name => $value)<div><dt class="text-xs font-semibold text-muted">{{ $name }}</dt><dd class="break-words text-foreground">{{ is_scalar($value) ? $value : json_encode($value) }}</dd></div>@endforeach<div><dt class="text-xs font-semibold text-muted">Row lineage</dt><dd class="break-all text-foreground">{{ json_encode($row['lineage']) }}</dd></div></dl>@endforeach
            </section>
            @if ($review->status === 'PENDING' && $this->canDecide)<form class="mt-5 space-y-3" wire:submit.prevent="decide('APPROVED')">
                <x-ui.textarea id="review-finding" label="Decision note (optional when approving)" wire:model="decisionFinding" hint="A reason is required if rejecting." />
                <x-ui.textarea id="review-correction" label="Correction required if rejecting" wire:model="correction" hint="State a concrete change the run owner can make before rerunning." />
                <div class="flex flex-wrap gap-3"><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="decide">Approve and admit</x-ui.button><x-ui.button type="button" variant="secondary" wire:click="decide('REJECTED')" wire:loading.attr="disabled" wire:target="decide">Reject output</x-ui.button></div>
            </form>@endif
        </x-ui.panel>
        @endif
    @else
        <x-ui.panel title="Reviewable outputs" description="Only outputs with source-use access and a separate-review requirement appear here.">
            @if ($this->reviews->isEmpty())<x-ui.empty-state title="No reviewable outputs" description="Eligible outputs appear after an explicitly started processing run." icon="sources" />
            @else <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">@foreach ($this->reviews as $review)<a href="{{ route('exchange.reviews.show', $review) }}" wire:navigate wire:key="review-{{ $review->id }}" class="block rounded border border-border bg-surface p-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"><span class="font-semibold text-foreground">{{ $review->built_in_pipeline_run_id !== null ? $review->builtInRun->configuration['name'] : $review->run->configuration['exchange'][$review->output_name]['name'] }}</span><span class="mt-2 block text-sm text-muted">Run #{{ $review->built_in_pipeline_run_id ?? $review->processing_run_id }} · {{ $review->output_name }} · {{ str($review->status)->lower()->headline() }}</span></a>@endforeach</div>@endif
        </x-ui.panel>
    @endif
</div>
