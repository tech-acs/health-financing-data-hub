<?php

declare(strict_types=1);

use App\Enums\DisclosureClearanceDecision;
use App\Models\DisclosureClearance;
use App\Services\DisclosureClearanceService;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'decision', except: 'all')]
    public string $decisionFilter = 'all';

    public string $audience = 'private';

    public string $reReviewAt = '';

    public ?string $message = null;

    public ?string $selectedOutputType = null;

    public ?int $selectedOutputId = null;

    public ?int $selectedPackageId = null;

    public ?int $reviewClearanceId = null;

    public string $reviewDecision = 'CLEARED';

    public bool $sourceTermsAllowed = false;

    public array $assessment = ['re_identification' => '', 'small_cell' => '', 'geography' => '', 'uniqueness' => '', 'sensitive_group' => '', 'differencing' => '', 'package_combination' => '', 'audience' => '', 'source_terms' => ''];

    private DisclosureClearanceService $clearanceService;

    public function boot(DisclosureClearanceService $clearanceService): void
    {
        $this->clearanceService = $clearanceService;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedDecisionFilter(): void
    {
        $this->resetPage();
    }

    public function selectOutput(string $outputType, int $outputId, ?int $packageId = null): void
    {
        $output = $this->reviewableOutputs()->first(fn (array $candidate): bool => $candidate['output_type'] === $outputType
            && $candidate['output_id'] === $outputId
            && $candidate['package_id'] === $packageId);
        abort_unless($output !== null, 404);

        $this->selectedOutputType = $outputType;
        $this->selectedOutputId = $outputId;
        $this->selectedPackageId = $packageId;
        $this->resetValidation();
        $this->message = null;
        $this->assessment = array_fill_keys(array_keys($this->assessment), '');
    }

    public function create(): void
    {
        if ($this->selectedOutputType === null || $this->selectedOutputId === null) {
            throw ValidationException::withMessages(['selectedOutputId' => 'Select an output before starting a review.']);
        }

        $output = $this->selectedOutput();
        abort_unless($output !== null, 404);
        $this->clearanceService->create(auth()->user(), ['artifact_type' => $output['artifact_type'], 'artifact_id' => $output['artifact_id'], 'output_type' => $output['output_type'], 'output_id' => $output['output_id'], 'statistical_release_package_id' => $output['package_id'], 'audience' => $this->audience, 'assessment' => $this->assessment, 'source_terms' => ['publication_allowed' => $this->sourceTermsAllowed], 'manifest_linkage' => ['output' => $output['code'], 'version' => $output['version']]]);
        $this->selectedOutputType = null;
        $this->selectedOutputId = null;
        $this->selectedPackageId = null;
        $this->assessment = array_fill_keys(array_keys($this->assessment), '');
        $this->message = 'Disclosure clearance review created.';
    }

    public function decide(int $clearanceId, string $decision): void
    {
        if (! in_array($decision, array_column(DisclosureClearanceDecision::cases(), 'value'), true)) {
            throw ValidationException::withMessages(['decision' => 'The disclosure decision is invalid.']);
        }

        $clearance = DisclosureClearance::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($clearanceId);
        $this->clearanceService->decide($clearance, auth()->user(), DisclosureClearanceDecision::from($decision), ['method' => $decision === 'GENERALIZED' ? 'Aggregate to national geography.' : null], ['statement' => $decision === 'CLEARED' ? null : 'Output transformed or withheld pending safe disclosure.'], $this->reReviewAt ?: null);
        $this->message = 'Disclosure clearance decision recorded.';
    }

    public function openReview(int $clearanceId): void
    {
        DisclosureClearance::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('decision', 'PENDING')
            ->findOrFail($clearanceId);

        $this->reviewClearanceId = $clearanceId;
        $this->reviewDecision = 'CLEARED';
        $this->resetValidation();
    }

    public function closeReview(): void
    {
        $this->reviewClearanceId = null;
        $this->reviewDecision = 'CLEARED';
        $this->resetValidation();
    }

    public function submitReview(): void
    {
        if ($this->reviewClearanceId === null) {
            return;
        }

        $this->decide($this->reviewClearanceId, $this->reviewDecision);
        $this->closeReview();
    }

    #[Computed]
    public function clearances()
    {
        return DisclosureClearance::query()
            ->with('reviewer')
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('output_type', 'like', $search)
                        ->orWhere('output_id', 'like', $search)
                        ->orWhere('audience', 'like', $search);
                });
            })
            ->when($this->decisionFilter !== 'all', fn ($query) => $query->where('decision', $this->decisionFilter))
            ->latest()
            ->paginate(15);
    }

    #[Computed]
    public function decisionCounts(): array
    {
        $query = DisclosureClearance::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('output_type', 'like', $search)
                        ->orWhere('output_id', 'like', $search)
                        ->orWhere('audience', 'like', $search);
                });
            });

        return ['all' => (clone $query)->count(), ...collect(DisclosureClearanceDecision::cases())->mapWithKeys(fn (DisclosureClearanceDecision $decision): array => [$decision->value => (clone $query)->where('decision', $decision)->count()])->all()];
    }

    #[Computed]
    public function reviewableOutputs()
    {
        return $this->clearanceService->reviewableOutputs();
    }

    /** @return array{output_type: string, output_id: int, artifact_type: string, artifact_id: int, code: string, version: string, period: string, geography: string, package_id: ?int, package_version: ?string}|null */
    private function selectedOutput(): ?array
    {
        return $this->reviewableOutputs()->first(fn (array $output): bool => $output['output_type'] === $this->selectedOutputType
            && $output['output_id'] === $this->selectedOutputId
            && $output['package_id'] === $this->selectedPackageId);
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', DisclosureClearance::class);

        return $this->view();
    }
};
?>

<div class="disclosure-clearances-page space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Analytics & Publication'], ['label' => 'Publication'], ['label' => 'Disclosure clearances']]" />
    <x-layout.page-header eyebrow="Analytics & Publication" title="Disclosure clearances" description="Review restricted outputs for re-identification, statistical, and source-term risk before package inclusion or export.">
        <x-slot name="actions"><x-ui.input wire:model="reReviewAt" label="Re-review date" type="date" /></x-slot>
    </x-layout.page-header>
    @if ($message)<x-ui.alert variant="success">{{ $message }}</x-ui.alert>@endif
    <x-ui.validation-summary />
    <x-ui.panel title="Outputs awaiting review" description="Source terms override statistical risk. Public audience clearance requires low risk across every dimension.">
        @if ($selectedOutputId)
            @php($selectedOutput = $this->selectedOutput())
            <div class="rounded-md border border-primary/40 bg-primary-soft p-4"><p class="text-xs font-bold uppercase tracking-wider text-primary">Selected output</p><p class="mt-1 font-semibold text-foreground">{{ $selectedOutput['code'] ?? 'Unknown output' }} · {{ $selectedOutput['version'] ?? 'Unknown version' }}</p><p class="mt-1 text-xs text-muted">The assessment below applies to this entire {{ $selectedOutputType === 'sha_account' ? 'SHA account' : 'derived indicator' }} for the selected audience.</p></div>
            <div class="mt-4 grid gap-4 md:grid-cols-2"><x-ui.select wire:model="audience" label="Audience"><option value="private">Private</option><option value="public">Public</option></x-ui.select><x-ui.checkbox wire:model="sourceTermsAllowed" label="Source terms permit this audience" /></div>
            <div class="mt-4 grid gap-3 md:grid-cols-3">@foreach (['re_identification' => 'Re-identification', 'small_cell' => 'Small-cell', 'geography' => 'Geography', 'uniqueness' => 'Uniqueness', 'sensitive_group' => 'Sensitive group', 'differencing' => 'Differencing / mosaic', 'package_combination' => 'Package combination', 'audience' => 'Audience risk', 'source_terms' => 'Source terms'] as $dimension => $label)<x-ui.select wire:model="assessment.{{ $dimension }}" :label="$label" required><option value="">Assess</option><option value="LOW">Low</option><option value="MEDIUM">Medium</option><option value="HIGH">High</option></x-ui.select>@endforeach</div>
            <div class="mt-4 flex justify-end gap-2"><x-ui.button type="button" variant="quiet" wire:click="$set('selectedOutputId', null)">Cancel</x-ui.button><x-ui.button type="button" wire:click="create" wire:loading.attr="disabled" wire:target="create"><span wire:loading.remove wire:target="create">Create clearance review</span><span wire:loading wire:target="create">Creating review...</span></x-ui.button></div>
        @endif
        <x-data.table><table class="mt-5 min-w-full text-left text-sm"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Output</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Type</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Release / scope</th><th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Action</th></tr></thead><tbody class="divide-y divide-border">@if ($this->reviewableOutputs->isEmpty())<x-data.empty-row :colspan="4" title="No outputs require review" description="Restricted indicators and released SHA accounts will appear here when a disclosure decision is needed." icon="review" />@else @foreach ($this->reviewableOutputs as $output)<tr wire:key="reviewable-output-{{ $output['output_type'] }}-{{ $output['output_id'] }}-{{ $output['package_id'] ?? 'none' }}"><td class="px-5 py-4"><span class="font-medium text-foreground">{{ $output['code'] }}</span><span class="block text-xs text-muted">{{ $output['version'] }}</span></td><td class="px-5 py-4 text-muted">{{ $output['output_type'] === 'sha_account' ? 'SHA account' : 'Derived indicator' }}</td><td class="px-5 py-4 text-muted">{{ $output['package_version'] ?? 'Not package-linked' }} · {{ $output['period'] }} / {{ $output['geography'] }}</td><td class="whitespace-nowrap px-5 py-4 text-right"><x-ui.button wire:click="selectOutput('{{ $output['output_type'] }}', {{ $output['output_id'] }}, {{ $output['package_id'] ?? 'null' }})" wire:loading.attr="disabled" wire:target="selectOutput('{{ $output['output_type'] }}', {{ $output['output_id'] }}, {{ $output['package_id'] ?? 'null' }})" variant="primary" size="compact"><span wire:loading.remove wire:target="selectOutput('{{ $output['output_type'] }}', {{ $output['output_id'] }}, {{ $output['package_id'] ?? 'null' }})">Select output</span><span wire:loading wire:target="selectOutput('{{ $output['output_type'] }}', {{ $output['output_id'] }}, {{ $output['package_id'] ?? 'null' }})">Loading...</span></x-ui.button></td></tr>@endforeach @endif</tbody></table></x-data.table>
    </x-ui.panel>
    <div class="max-w-md"><x-data.search-input id="clearance-search" wire:model.live.debounce.300ms="search" placeholder="Output type, ID, or audience" /></div>
    <x-ui.panel title="Clearance history" description="Final decisions remain immutable and linked to their output manifest."><div class="px-5 pt-5 sm:px-6"><x-ui.tabs aria-label="Disclosure clearance decision tabs"><x-ui.tab :href="route('workspace.governance.disclosure-clearances', ['decision' => 'all'])" wire:navigate :active="$this->decisionFilter === 'all'">All <span class="text-xs font-normal text-muted">({{ $this->decisionCounts['all'] }})</span></x-ui.tab>@foreach (DisclosureClearanceDecision::cases() as $decision)<x-ui.tab :href="route('workspace.governance.disclosure-clearances', ['decision' => $decision->value])" wire:navigate :active="$this->decisionFilter === $decision->value">{{ str($decision->value)->lower()->headline() }} <span class="text-xs font-normal text-muted">({{ $this->decisionCounts[$decision->value] }})</span></x-ui.tab>@endforeach</x-ui.tabs></div><x-data.table><table class="min-w-full text-left text-sm"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Output</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Audience</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Decision</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Reviewer</th><th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Action</th></tr></thead><tbody class="divide-y divide-border">@if ($this->clearances->isEmpty())<x-data.empty-row :colspan="5" title="No disclosure clearance records match these filters" description="Broaden the decision filter to see other clearance records." icon="review" />@else @foreach ($this->clearances as $clearance)<tr wire:key="clearance-{{ $clearance->id }}"><td class="px-5 py-4 font-medium text-foreground">{{ $clearance->output_type }} #{{ $clearance->output_id }}</td><td class="px-5 py-4 text-muted">{{ $clearance->audience }}</td><td class="px-5 py-4"><x-ui.badge :variant="$clearance->decision->value === 'CLEARED' || $clearance->decision->value === 'GENERALIZED' ? 'success' : ($clearance->decision->value === 'PENDING' ? 'warning' : 'danger')">{{ $clearance->decision->value }}</x-ui.badge></td><td class="px-5 py-4 text-muted">{{ $clearance->reviewer?->name ?? 'N/A' }}</td><td class="whitespace-nowrap px-5 py-4 text-right">@if ($clearance->decision->value === 'PENDING')<x-ui.button wire:click="openReview({{ $clearance->id }})" variant="primary" size="compact">Review</x-ui.button>@else<span class="text-xs text-muted">No action</span>@endif</td></tr>@endforeach @endif</tbody></table></x-data.table>@if ($this->clearances->hasPages())<nav aria-label="Disclosure clearance pagination" class="mt-4 flex items-center justify-between gap-4 border-t border-border pt-4 text-sm"><p class="text-muted">Showing {{ $this->clearances->firstItem() }}–{{ $this->clearances->lastItem() }} of {{ $this->clearances->total() }} clearances</p><div class="flex items-center gap-2"><x-ui.button type="button" size="sm" variant="secondary" wire:click="previousPage" wire:loading.attr="disabled" :disabled="$this->clearances->onFirstPage()">Previous</x-ui.button><span class="text-xs text-muted" aria-current="page">Page {{ $this->clearances->currentPage() }} of {{ $this->clearances->lastPage() }}</span><x-ui.button type="button" size="sm" variant="secondary" wire:click="nextPage" wire:loading.attr="disabled" :disabled="! $this->clearances->hasMorePages()">Next</x-ui.button></div></nav>@endif</x-ui.panel>

    @if ($reviewClearanceId)
        <x-ui.modal id="review-disclosure-clearance" title="Review disclosure clearance" description="Choose one decision. The decision and its context are retained in the clearance audit record." :close-url="route('workspace.governance.disclosure-clearances')">
            <form wire:submit="submitReview" class="space-y-4">
                <x-ui.select label="Decision" wire:model="reviewDecision" required><option value="CLEARED">Clear</option><option value="GENERALIZED">Generalize</option><option value="SUPPRESSED">Suppress</option></x-ui.select>
                <x-ui.input wire:model="reReviewAt" label="Re-review date" type="date" />
                <div class="flex flex-wrap justify-end gap-2"><x-ui.button type="button" variant="secondary" wire:click="closeReview">Cancel</x-ui.button><x-ui.button type="submit" variant="{{ $reviewDecision === 'SUPPRESSED' ? 'danger' : 'primary' }}" wire:confirm="Record this disclosure decision?">Confirm decision</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>
