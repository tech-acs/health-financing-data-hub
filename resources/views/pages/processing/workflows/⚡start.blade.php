<?php

use App\Models\ProcessingWorkflow;
use App\Services\Processing\ProcessingWorkflowService;
use App\Services\Processing\TextPdfTableExtractor;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpException;

new class extends Component
{
    #[Locked]
    public int $workflowId;

    public array $bindings = [];
    public ?int $pdfPage = null;
    public ?int $pdfLastPage = null;
    public array $pdfCandidates = [];
    public array $pdfChoices = [];
    public array $pdfSkipHeaders = [];
    public ?int $inspectedVersionId = null;

    public function mount(ProcessingWorkflow $workflow): void
    {
        abort_unless($workflow->country_code === auth()->user()->country_code, 403);
        $this->workflowId = $workflow->id;
        foreach ($workflow->inputs as $input) {
            $this->bindings[$input['name']] = $input['default_version_id'] ?? '';
        }
    }

    #[Computed]
    public function workflow(): ProcessingWorkflow
    {
        return ProcessingWorkflow::query()->where('country_code', auth()->user()->country_code)->findOrFail($this->workflowId);
    }

    #[Computed]
    public function inputVersions(): \Illuminate\Support\Collection
    {
        $lake = app(WarehouseCollectionService::class);

        $pdf = $this->workflow->steps[0]['type'] === 'extract_pdf';

        return $lake->catalogue(auth()->user())->filter(function ($version) use ($lake, $pdf): bool {
            if (! in_array($version->format, $pdf ? ['PDF'] : ['CSV', 'JSON', 'XLSX'], true)
                || ! in_array($version->status, ['READY', 'PRESERVED'], true)
                || $version->source_authorization_grant_id === null) {
                return false;
            }

            try {
                $lake->authorizeProcessing(auth()->user(), $version);

                return true;
            } catch (AuthorizationException|HttpException|ValidationException) {
                return false;
            }
        })->values();
    }

    #[Computed]
    public function resolvedInputs(): array
    {
        $bindings = array_filter(array_intersect_key($this->bindings, array_flip(array_column($this->workflow->inputs, 'name'))), fn ($id) => $id !== '' && $id !== null);

        return app(ProcessingWorkflowService::class)->resolveInputs(auth()->user(), $this->workflow, $bindings);
    }

    public function updatedBindings(): void
    {
        $this->pdfCandidates = [];
        $this->pdfChoices = [];
        $this->pdfSkipHeaders = [];
        $this->inspectedVersionId = null;
    }

    public function updatedPdfPage(): void
    {
        $this->pdfCandidates = [];
    }

    public function updatedPdfLastPage(): void
    {
        $this->pdfCandidates = [];
    }

    public function inspectPdfTables(TextPdfTableExtractor $extractor): void
    {
        abort_unless(($this->workflow->steps[0]['detection'] ?? null) === 'auto', 403);
        $this->validate(['pdfPage' => ['required', 'integer', 'min:1', 'max:200'],
            'pdfLastPage' => ['nullable', 'integer', 'gte:pdfPage', 'max:200']]);
        $last = $this->pdfLastPage ?? $this->pdfPage;
        if ($last - $this->pdfPage >= 10) {
            throw ValidationException::withMessages(['pdfLastPage' => 'Inspect at most 10 consecutive PDF pages.']);
        }
        $input = $this->workflow->steps[0]['input'];
        $version = app(WarehouseCollectionService::class)->processingVersion(auth()->user(), (int) ($this->bindings[$input] ?? 0));
        $columns = count($this->workflow->steps[0]['columns']);
        $this->pdfCandidates = [];
        $this->pdfChoices = [];
        $this->pdfSkipHeaders = [];
        $this->inspectedVersionId = $version->id;
        for ($page = $this->pdfPage; $page <= $last; $page++) {
            $this->pdfCandidates[$page] = $extractor->candidates(auth()->user(), $version, $page, $columns);
            if (count($this->pdfCandidates[$page]) === 1) {
                $this->pdfChoices[$page] = 0;
            }
        }
    }

    public function execute(ProcessingWorkflowService $processing): void
    {
        $parameters = [];
        if (($this->workflow->steps[0]['detection'] ?? null) === 'auto') {
            $input = $this->workflow->steps[0]['input'];
            if ($this->inspectedVersionId === null || (int) ($this->bindings[$input] ?? 0) !== $this->inspectedVersionId || $this->pdfCandidates === []) {
                throw ValidationException::withMessages(['pdfPage' => 'Inspect tables in the selected PDF before running.']);
            }
            $parameters['pdf_selection'] = ['page' => $this->pdfPage, 'last_page' => $this->pdfLastPage ?? $this->pdfPage,
                'choices' => $this->pdfChoices, 'skip_headers' => $this->pdfSkipHeaders];
        }
        $run = $processing->execute(auth()->user(), $this->workflow, $this->bindings, $parameters);
        $this->redirectRoute('processing.runs.show', ['run' => $run->id]);
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Custom workflows', 'url' => route('processing.workflows.index')], ['label' => $this->workflow->name], ['label' => 'Start run']]" />
    <x-layout.page-header eyebrow="Data processing" :title="'Run '.$this->workflow->name" :description="'Workflow version '.$this->workflow->version.' · Choose authorized Data lake versions. Starting a run does not publish data.'" />
    @if ($errors->any())<x-ui.alert variant="danger" title="Run needs attention"><ul class="list-disc pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>@endif
    <x-ui.panel title="Bind inputs and run" description="Your lake versions and workflow steps are pinned to this run. Only selected outputs with an admission contract enter warehouse admission.">
        <form wire:submit="execute" class="space-y-4">
            @foreach ($this->workflow->inputs as $input)
                <x-ui.select id="binding-{{ $input['name'] }}" label="{{ $input['name'] }} Data lake version" wire:model.live="bindings.{{ $input['name'] }}" required>
                    <option value="">Select a version</option>
                    @foreach ($this->inputVersions as $version)
                        <option value="{{ $version->id }}">#{{ $version->id }} · {{ $version->edition->series->name }} · {{ $version->edition->coverage }} · v{{ $version->version_number }} · {{ $version->original_filename ?? $version->format }}</option>
                    @endforeach
                </x-ui.select>
            @endforeach
            @if (($this->workflow->steps[0]['detection'] ?? null) === 'auto')
                <section class="space-y-4" aria-label="PDF table selection">
                    <p class="text-sm text-muted">Select up to 10 consecutive pages from the bound PDF. Inspect possible tables, choose one per page if needed, and mark any printed header row. This does not infer values or publish results.</p>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-ui.input id="pdf-first-page" type="number" min="1" max="200" label="First PDF page" wire:model.live="pdfPage" required />
                        <x-ui.input id="pdf-last-page" type="number" min="1" max="200" label="Last PDF page (optional)" wire:model.live="pdfLastPage" hint="Leave blank to inspect one page." />
                    </div>
                    <x-ui.button type="button" variant="secondary" wire:click="inspectPdfTables" wire:loading.attr="disabled" wire:target="inspectPdfTables">Find tables on these pages</x-ui.button>
                    <div wire:loading wire:target="inspectPdfTables"><x-ui.skeleton class="h-12 w-full" /></div>
                    @foreach ($pdfCandidates as $page => $candidates)
                        <x-ui.panel :title="'Page '.$page" :description="count($candidates).' possible tables found'" wire:key="pdf-candidates-{{ $page }}">
                            @if ($candidates === [])
                                <x-ui.alert variant="warning" title="No table found">No matching selectable-text table was found on this page. Choose another page or source PDF; OCR is not available.</x-ui.alert>
                            @else
                                <x-ui.select :id="'pdf-choice-'.$page" :label="'Table on page '.$page" wire:model="pdfChoices.{{ $page }}" required>
                                    @if (count($candidates) > 1)<option value="">Choose a table</option>@endif
                                    @foreach ($candidates as $index => $candidate)
                                        <option value="{{ $index }}">Table {{ $index + 1 }} · lines {{ $candidate['first_line'] }}–{{ $candidate['last_line'] }}</option>
                                    @endforeach
                                </x-ui.select>
                                <div class="mt-3 space-y-3">
                                    @foreach ($candidates as $index => $candidate)
                                        <div class="rounded border border-border bg-surface-muted p-3 text-sm" wire:key="pdf-preview-{{ $page }}-{{ $index }}">
                                            <p class="font-semibold text-foreground">Table {{ $index + 1 }} · lines {{ $candidate['first_line'] }}–{{ $candidate['last_line'] }}</p>
                                            @foreach ($candidate['preview'] as $line)
                                                <p class="mt-1 break-words font-mono text-xs text-muted">{{ $line }}</p>
                                            @endforeach
                                        </div>
                                    @endforeach
                                </div>
                                <div class="mt-3"><x-ui.checkbox :id="'pdf-header-'.$page" :label="'First row of the chosen table on page '.$page.' is a header (do not extract it)'" wire:model="pdfSkipHeaders.{{ $page }}" /></div>
                            @endif
                        </x-ui.panel>
                    @endforeach
                </section>
            @endif
            <section aria-label="Resolved inputs" class="space-y-2">
                <h2 class="text-sm font-semibold text-foreground">Resolved inputs before execution</h2>
                <div wire:loading wire:target="bindings"><x-ui.skeleton class="h-12 w-full" /></div>
                @foreach ($this->resolvedInputs as $name => $input)
                    <p class="text-sm text-muted" wire:key="resolved-{{ $name }}">{{ $name }}: Data lake version {{ $input['version_id'] ? '#'.$input['version_id'] : 'not bound' }} · {{ $input['status'] }} · {{ $input['message'] }} @if (isset($input['checksum'])) · SHA-256 {{ $input['checksum'] }} @endif</p>
                @endforeach
            </section>
            <p class="text-sm text-muted">Selected outputs: {{ implode(', ', $this->workflow->outputs) }}. @if ($this->workflow->steps[0]['type'] === 'extract_pdf') You must verify extracted rows before processing continues. @endif Contracted outputs queue for warehouse approver review; saving a run never publishes them.</p>
            <x-ui.button type="submit" :disabled="collect($this->resolvedInputs)->contains(fn ($input) => $input['status'] !== 'available')" wire:loading.attr="disabled" wire:target="execute"><span wire:loading.remove wire:target="execute">Run processing</span><span wire:loading wire:target="execute">Processing...</span></x-ui.button>
        </form>
    </x-ui.panel>
</div>
