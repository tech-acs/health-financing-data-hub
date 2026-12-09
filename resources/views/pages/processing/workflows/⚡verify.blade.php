<?php

use App\Models\ProcessingRun;
use App\Services\Processing\ProcessingWorkflowService;
use Illuminate\Validation\ValidationException;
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
        $selected = app(ProcessingWorkflowService::class)->viewRun(auth()->user(), ProcessingRun::findOrFail($run));
        abort_unless($selected->status === 'AWAITING_VERIFICATION'
            && $selected->executed_by_user_id === auth()->id()
            && ! $selected->audit_redacted
            && $selected->configuration['steps'][0]['type'] === 'extract_pdf', 403);
    }

    #[Computed]
    public function selectedRun(): ProcessingRun
    {
        $run = app(ProcessingWorkflowService::class)->viewRun(auth()->user(), ProcessingRun::findOrFail($this->runId));
        abort_unless($run->status === 'AWAITING_VERIFICATION'
            && $run->executed_by_user_id === auth()->id()
            && ! $run->audit_redacted, 403);

        return $run;
    }

    public function verify(ProcessingWorkflowService $processing): void
    {
        try {
            $processing->verifyPdfExtraction(auth()->user(), $this->selectedRun);
            $this->redirectRoute('processing.runs.show', ['run' => $this->runId]);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->addError('verification', $message);
                }
            }
        }
    }
};
?>
<div class="space-y-6">
    @php($run = $this->selectedRun)
    @php($step = $run->configuration['steps'][0])
    <x-layout.breadcrumbs :items="[['label' => 'Custom workflows', 'url' => route('processing.workflows.index')], ['label' => 'Run #'.$run->id, 'url' => route('processing.runs.show', $run)], ['label' => 'Verify PDF table']]" />
    <x-layout.page-header eyebrow="Data processing" :title="'Verify PDF table · run #'.$run->id" description="Compare the candidate rows with the preserved original before continuing the workflow." />
    @error('verification')<x-ui.alert variant="danger" title="Verification needs attention">{{ $message }}</x-ui.alert>@enderror
    <x-ui.panel title="Source and selection">
        <p class="text-sm text-muted">Pages {{ $step['page'] }}–{{ $step['last_page'] ?? $step['page'] }} · Default lines {{ $step['first_line'] }}–{{ $step['last_line'] }} · {{ count($run->results[$step['output']] ?? []) }} candidate rows · Workflow v{{ $run->configuration['version'] }}</p>
        @foreach ($step['page_lines'] ?? [] as $selection)
            <p class="mt-1 text-xs text-muted">Page {{ $selection['page'] }}: lines {{ $selection['first_line'] }}–{{ $selection['last_line'] }}</p>
        @endforeach
        <p class="mt-2 break-all text-xs text-muted">Pinned PDF version #{{ $run->inputs[$step['input']]['version_id'] }} · SHA-256 {{ $run->inputs[$step['input']]['checksum'] }}</p>
        <div class="mt-4"><x-ui.button variant="secondary" :href="route('warehouse.datasets.download', $run->inputs[$step['input']]['version_id'])">Download source PDF</x-ui.button></div>
    </x-ui.panel>
    <x-ui.panel title="Candidate table" description="Each row retains its original PDF line and page locator. These are working results, not admitted data.">
        <div class="space-y-3">
            @foreach ($run->results[$step['output']] ?? [] as $row)
                <dl class="grid gap-3 rounded border border-border bg-surface-muted p-3 text-sm sm:grid-cols-2 lg:grid-cols-3" wire:key="candidate-{{ $loop->index }}">
                    @foreach ($row['data'] as $name => $value)
                        <div class="min-w-0"><dt class="text-xs font-semibold text-muted">{{ $name }}</dt><dd class="break-words text-foreground">{{ $value }}</dd></div>
                    @endforeach
                    <div class="min-w-0 sm:col-span-2 lg:col-span-3"><dt class="text-xs font-semibold text-muted">Source line · {{ $row['lineage'][0]['payload_locator'] }}</dt><dd class="break-words font-mono text-foreground">{{ $row['source_text'] }}</dd></div>
                </dl>
            @endforeach
        </div>
        <x-ui.alert variant="warning" title="Check before continuing">Verify every row against the PDF. Cell corrections are not supported in this first release; if a value is wrong, do not confirm. Configure a new workflow version with a corrected selection.</x-ui.alert>
        <div class="mt-4"><x-ui.button type="button" wire:click="verify" wire:confirm="I checked every extracted row against the preserved PDF and accept the values shown." wire:loading.attr="disabled" wire:target="verify">Verify rows and continue</x-ui.button></div>
    </x-ui.panel>
</div>
