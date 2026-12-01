<?php

use App\Models\ExchangeAdmissionReview;
use App\Models\ExchangeDataset;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\Processing\StandardizationService;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpException;

new class extends Component
{
    public string $search = '';
    public string $sort = 'newest';

    #[Computed]
    public function datasets(): \Illuminate\Support\Collection
    {
        return app(ExchangeDatasetService::class)->catalogue(auth()->user())
            ->filter(fn (ExchangeDataset $dataset): bool => $this->search === '' || str_contains(mb_strtolower($dataset->metadata['name'].' '.$dataset->metadata['coverage']), mb_strtolower(trim($this->search))))
            ->when($this->sort === 'oldest', fn ($datasets) => $datasets->reverse())
            ->values();
    }

    #[Computed]
    public function pendingCandidates(): \Illuminate\Support\Collection
    {
        if (! auth()->user()->can('execute:tabular-preparation')) {
            return collect();
        }

        $service = app(StandardizationService::class);
        $runs = $service->runs(auth()->user());
        $reviews = ExchangeAdmissionReview::query()->whereIn('built_in_pipeline_run_id', $runs->pluck('id'))
            ->where('status', 'PENDING')->get()->keyBy('built_in_pipeline_run_id');

        return $runs->filter(function ($run) use ($service, $reviews): bool {
            if ($run->status !== 'SUCCEEDED' || ! $reviews->has($run->id)) {
                return false;
            }

            try {
                $service->view(auth()->user(), $run);

                return true;
            } catch (AuthorizationException|HttpException|\Illuminate\Validation\ValidationException) {
                return false;
            }
        })->values();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data warehouse'], ['label' => 'Catalogue']]" />
    <x-layout.page-header eyebrow="Data warehouse" title="Dataset catalogue" description="Discover governed admitted datasets. Pending candidates are not admitted or publicly published." />
    @can('approve:review')
        <x-ui.button variant="secondary" :href="route('exchange.reviews.index')">Admission review queue</x-ui.button>
    @endcan
    @can('manage:ingestion-pipelines')
        <x-ui.button variant="secondary" :href="route('exchange.datasets.requirements.index')">Admission requirements</x-ui.button>
    @endcan
    @if ($this->pendingCandidates->isNotEmpty())
        <x-ui.panel title="Your candidates awaiting independent review" description="Prepared outputs appear in the admitted catalogue only after a separate authorized reviewer approves them.">
            <div class="space-y-3">
                @foreach ($this->pendingCandidates as $run)
                    <div wire:key="pending-{{ $run->id }}" class="flex flex-wrap items-center justify-between gap-3 border-b border-border py-2 text-sm">
                        <span>{{ $run->configuration['description'] }} · Run #{{ $run->id }} · Awaiting independent review</span>
                        <x-ui.button variant="secondary" :href="route('processing.tabular.show', $run)">Inspect candidate</x-ui.button>
                    </div>
                @endforeach
            </div>
        </x-ui.panel>
    @endif
    <x-ui.panel title="Admitted datasets" description="Only datasets allowed by your current permissions and source-use grants appear here.">
        <div wire:loading><x-ui.skeleton class="h-24 w-full" /></div>
        <div class="mb-4 flex flex-wrap items-end gap-3"><x-data.search-input placeholder="Search accessible datasets" wire:model.live.debounce.300ms="search" /><x-ui.select id="exchange-sort" label="Order" wire:model.live="sort"><option value="newest">Newest first</option><option value="oldest">Oldest first</option></x-ui.select></div>
        @if ($this->datasets->isEmpty())
            <x-ui.empty-state title="No admitted datasets" description="No admitted datasets match your search and current source-use access. Pending candidates require independent approval." icon="sources" />
        @else
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">@foreach ($this->datasets as $dataset)<a href="{{ route('exchange.datasets.show', $dataset) }}" wire:navigate wire:key="exchange-{{ $dataset->id }}" class="block rounded border border-border bg-surface p-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"><span class="font-semibold text-foreground">{{ $dataset->metadata['name'] }}</span><span class="mt-2 block text-sm text-muted">{{ $dataset->metadata['coverage'] }} · Version {{ $dataset->version_number ?? '#'.$dataset->id }} · Admitted @if ($dataset->is_current) · Current @endif</span></a>@endforeach</div>
        @endif
    </x-ui.panel>
</div>
