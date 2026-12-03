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
        $reviews = ExchangeAdmissionReview::query()->with('builtInRun')->whereIn('built_in_pipeline_run_id', $runs->pluck('id'))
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
        })->map(fn ($run): ExchangeAdmissionReview => $reviews->get($run->id))->values();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data warehouse'], ['label' => 'Catalogue']]" />
    <x-layout.page-header eyebrow="Data warehouse" title="Dataset catalogue" description="Browse admitted dataset versions available under your current source-use permissions. Admission does not publish a dataset.">
        <x-slot:actions>
            <div class="flex flex-wrap gap-2">
                @can('approve:review')
                    <x-ui.button variant="secondary" :href="route('exchange.reviews.index')">Admission review queue</x-ui.button>
                @endcan
                @can('manage:ingestion-pipelines')
                    <x-ui.button variant="secondary" :href="route('exchange.datasets.requirements.index')">Admission requirements</x-ui.button>
                @endcan
            </div>
        </x-slot:actions>
    </x-layout.page-header>
    @if ($this->pendingCandidates->isNotEmpty())
        <x-ui.panel title="Your candidates awaiting review" description="Prepared outputs appear in the admitted catalogue only after an authorized reviewer approves them.">
            <div class="divide-y divide-border">
                @foreach ($this->pendingCandidates as $review)
                    @php($run = $review->builtInRun)
                    <div wire:key="pending-{{ $run->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0">
                        <div>
                            <p class="text-sm font-semibold text-foreground">{{ $run->configuration['description'] }}</p>
                            <p class="mt-1 text-xs text-muted">Tabular preparation · Run #{{ $run->id }} · Awaiting approval</p>
                        </div>
                        <x-ui.button size="sm" variant="secondary" :href="route('exchange.reviews.show', $review)">Inspect candidate</x-ui.button>
                    </div>
                @endforeach
            </div>
        </x-ui.panel>
    @endif
    <x-ui.panel title="Admitted datasets" description="Explore accessible versions, their coverage, and the output produced by processing.">
        <div wire:loading><x-ui.skeleton class="h-24 w-full" /></div>
        <div class="mb-4 flex flex-wrap items-end gap-3">
            <x-data.search-input placeholder="Search accessible datasets" wire:model.live.debounce.300ms="search" />
            <x-ui.select id="exchange-sort" label="Order" wire:model.live="sort"><option value="newest">Newest first</option><option value="oldest">Oldest first</option></x-ui.select>
        </div>
        @if ($this->datasets->isEmpty())
            @if (filled(trim($search)))
                <x-ui.empty-state title="No matching datasets" description="Try a different name or coverage. Only versions you can access are shown." icon="sources" />
            @else
                <x-ui.empty-state title="No admitted datasets" description="No admitted datasets are available under your current permissions and source-use grants. Pending candidates require independent approval." icon="sources" />
            @endif
        @else
            <x-data.table class="hidden md:block">
                <table class="min-w-full divide-y divide-border text-left">
                    <caption class="sr-only">Admitted dataset versions available to you</caption>
                    <thead class="bg-surface-muted">
                        <tr>
                            <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Dataset / coverage</th>
                            <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Output</th>
                            <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Version</th>
                            <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Admitted</th>
                            <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @foreach ($this->datasets as $dataset)
                            <tr wire:key="exchange-row-{{ $dataset->id }}">
                                <td class="px-5 py-4 text-sm">
                                    <a href="{{ route('exchange.datasets.show', $dataset) }}" wire:navigate class="font-semibold text-primary underline-offset-2 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">{{ $dataset->metadata['name'] }}</a>
                                    <span class="mt-1 block text-muted">{{ $dataset->metadata['coverage'] }}</span>
                                </td>
                                <td class="px-5 py-4 text-sm text-muted">{{ $dataset->output_name }}</td>
                                <td class="px-5 py-4 text-sm text-foreground">{{ $dataset->version_number === null ? '#'.$dataset->id : 'v'.$dataset->version_number }} @if ($dataset->is_current)<x-ui.badge variant="info">Current</x-ui.badge>@endif</td>
                                <td class="px-5 py-4 text-sm text-muted">{{ $dataset->created_at->format('j M Y') }}</td>
                                <td class="px-5 py-4"><x-ui.button size="compact" variant="secondary" :href="route('exchange.datasets.show', $dataset)">View details</x-ui.button></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-data.table>
            <div class="grid gap-3 md:hidden">
                @foreach ($this->datasets as $dataset)
                    <article wire:key="exchange-card-{{ $dataset->id }}" class="rounded border border-border bg-surface p-4">
                        <h3 class="text-sm font-semibold text-foreground">{{ $dataset->metadata['name'] }}</h3>
                        <p class="mt-1 text-sm text-muted">{{ $dataset->metadata['coverage'] }} · {{ $dataset->output_name }}</p>
                        <div class="mt-3 flex flex-wrap items-center gap-2 text-sm">
                            <span class="text-foreground">{{ $dataset->version_number === null ? '#'.$dataset->id : 'v'.$dataset->version_number }}</span>
                            @if ($dataset->is_current)<x-ui.badge variant="info">Current</x-ui.badge>@endif
                        </div>
                        <p class="mt-2 text-xs text-muted">Admitted {{ $dataset->created_at->format('j M Y') }}</p>
                        <div class="mt-3"><x-ui.button variant="secondary" :href="route('exchange.datasets.show', $dataset)">View details</x-ui.button></div>
                    </article>
                @endforeach
            </div>
        @endif
    </x-ui.panel>
</div>
