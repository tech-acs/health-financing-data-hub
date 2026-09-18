<?php

declare(strict_types=1);

use App\Models\IchaClassification;
use App\Models\IchaCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

new class extends Component
{
    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: 'all')]
    public string $dimension = 'all';

    public function mount(): void
    {
        $dimensions = IchaClassification::query()->where('verification_status', 'VERIFIED')->pluck('dimension')->all();
        if ($this->dimension !== 'all' && ! in_array($this->dimension, $dimensions, true)) {
            $this->dimension = 'all';
        }
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->dimension = 'all';
    }

    #[Computed]
    public function classifications(): Collection
    {
        return IchaClassification::query()
            ->select(['id', 'dimension', 'version', 'title', 'source_name', 'source_uri', 'verification_status', 'notes'])
            ->withCount('codes')
            ->where('verification_status', 'VERIFIED')
            ->orderBy('sort_order')
            ->orderBy('dimension')
            ->get();
    }

    #[Computed]
    public function codes(): Collection
    {
        $search = trim($this->search);
        $dimension = $this->dimension !== 'all' ? $this->dimension : null;

        return IchaCode::query()
            ->select(['id', 'icha_classification_id', 'code', 'title', 'level', 'parent_code', 'is_selectable', 'source_reference'])
            ->with(['classification:id,dimension,version,title,source_name,source_uri,verification_status,notes'])
            ->whereHas('classification', function (Builder $query) use ($dimension): void {
                $query->where('verification_status', 'VERIFIED')
                    ->when($dimension !== null, fn (Builder $query): Builder => $query->where('dimension', $dimension));
            })
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.$search.'%';
                $query->where(fn (Builder $query): Builder => $query->where('code', 'like', $term)->orWhere('title', 'like', $term));
            })
            ->orderBy('code')
            ->get();
    }
};
?>

<div class="space-y-8">
    <x-layout.breadcrumbs :items="[['label' => 'Guidance & Reference'], ['label' => 'ICHA Codes']]" />
    <x-layout.page-header eyebrow="Classification reference" title="ICHA Codes" description="Search the verified SHA 2011 classifications currently supported by this application." />

    <x-ui.alert variant="info" title="Supported catalogue">
        Every round uses the core HC, HP, and HF classifications. Verified extended classifications can be selected when the account's evidence supports them.
    </x-ui.alert>

    <section aria-labelledby="classification-overview">
        <h2 id="classification-overview" class="sr-only">Classification overview</h2>
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            @foreach ($this->classifications as $classification)
                @php
                    $description = match ($classification->dimension) {
                        'HC' => 'What health care goods and services are consumed.',
                        'HP' => 'Who delivers the health care goods and services.',
                        'HF' => 'Through which scheme the care is financed.',
                        'FS' => 'Where financing schemes receive their revenues.',
                        'FA' => 'Which institutional units manage financing schemes.',
                        'FP' => 'Which production inputs providers use.',
                        'AGE', 'SEX' => 'Which demographic groups benefit from spending.',
                        'SES' => 'Which socioeconomic groups benefit from spending.',
                        'DIS' => 'For which disease or condition resources are used.',
                        'HK' => 'Which capital assets and investments are acquired.',
                        default => 'An extended health-account classification.',
                    };
                @endphp
                <button type="button" wire:click="$set('dimension', '{{ $classification->dimension }}')" @class([
                    'rounded-panel border bg-surface p-5 text-left transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary',
                    'border-primary ring-1 ring-primary' => $dimension === $classification->dimension,
                    'border-border hover:border-primary/50' => $dimension !== $classification->dimension,
                ]) aria-pressed="{{ $dimension === $classification->dimension ? 'true' : 'false' }}">
                    <span class="flex items-center justify-between gap-3">
                        <span class="font-mono text-lg font-bold text-primary-strong">{{ $classification->dimension }}</span>
                        <x-ui.badge variant="neutral">{{ $classification->codes_count }} codes</x-ui.badge>
                    </span>
                    <span class="mt-3 block text-sm font-semibold text-foreground">{{ $classification->title }}</span>
                    <span class="mt-1 block text-xs leading-5 text-muted">{{ $description }}</span>
                </button>
            @endforeach
        </div>
    </section>

    <section aria-labelledby="code-directory">
        <div class="flex flex-col gap-4 border-b border-border pb-5 lg:flex-row lg:items-end lg:justify-between">
            <div>
                <h2 id="code-directory" class="text-xl font-semibold text-foreground">Code directory</h2>
                <p class="mt-1 text-sm text-muted">Hierarchy is shown by indentation. More dots indicate a more specific category.</p>
            </div>
            <p class="text-sm font-medium text-foreground" aria-live="polite">{{ $this->codes->count() }} {{ str('code')->plural($this->codes->count()) }}</p>
        </div>

        <x-data.filter-bar class="mt-5">
            <x-data.search-input id="icha-code-search" wire:model.live.debounce.250ms="search" placeholder="Search by code or description" />
            <x-ui.select id="icha-classification-filter" wire:model.live="dimension" aria-label="Filter by classification" class="sm:w-64">
                <option value="all">All classifications</option>
                @foreach ($this->classifications as $classification)
                    <option value="{{ $classification->dimension }}">{{ $classification->dimension }} - {{ $classification->title }}</option>
                @endforeach
            </x-ui.select>
            @if ($search !== '' || $dimension !== 'all')
                <x-ui.button wire:click="clearFilters" variant="quiet" class="sm:self-end">Clear filters</x-ui.button>
            @endif
        </x-data.filter-bar>

        <p wire:loading wire:target="search,dimension" class="mt-3 text-xs font-medium text-primary" role="status">Updating codes...</p>

        <div class="mt-5 space-y-5 transition-opacity data-loading:opacity-60" wire:target="search,dimension">
            @forelse ($this->codes->groupBy(fn (IchaCode $code): string => $code->classification->dimension) as $dimensionKey => $codes)
                @php
                    $classification = $codes->first()->classification;
                @endphp
                <article class="overflow-hidden rounded-panel border border-border bg-surface" wire:key="classification-{{ $dimensionKey }}">
                    <header class="flex flex-col justify-between gap-3 border-b border-border bg-surface-muted px-5 py-4 sm:flex-row sm:items-center">
                        <div>
                            <h3 class="font-semibold text-foreground"><span class="mr-2 font-mono text-primary-strong">{{ $dimensionKey }}</span>{{ $classification->title }}</h3>
                            <p class="mt-1 text-xs text-muted">{{ $classification->version }} | {{ $classification->source_name }} | Verified</p>
                        </div>
                        <x-ui.badge variant="success">{{ $codes->count() }} shown</x-ui.badge>
                    </header>
                    <ul class="divide-y divide-border" role="list">
                        @foreach ($codes as $code)
                            @php
                                $indent = match (min($code->level, 5)) {
                                    2 => 'sm:pl-10',
                                    3 => 'sm:pl-16',
                                    4 => 'sm:pl-24',
                                    5 => 'sm:pl-32',
                                    default => '',
                                };
                            @endphp
                            <li class="grid gap-2 px-5 py-3.5 sm:grid-cols-[8rem_minmax(0,1fr)] sm:items-center {{ $indent }}" wire:key="icha-code-{{ $code->id }}">
                                <code class="w-fit rounded bg-primary-soft px-2 py-1 text-xs font-bold text-primary-strong">{{ $code->code }}</code>
                                <span class="text-sm font-medium text-foreground">{{ $code->title }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <footer class="border-t border-border px-5 py-3 text-xs text-muted">
                        Source: <a href="{{ $classification->source_uri }}" target="_blank" rel="noopener noreferrer" class="font-medium text-primary underline-offset-2 hover:underline">{{ $classification->source_name }}</a>
                    </footer>
                </article>
            @empty
                <x-ui.empty-state title="No matching ICHA codes" description="Try a broader search or select a different classification." icon="crosswalks">
                    <x-slot:action><x-ui.button wire:click="clearFilters" variant="secondary">Clear filters</x-ui.button></x-slot:action>
                </x-ui.empty-state>
            @endforelse
        </div>
    </section>

    <section class="flex flex-col justify-between gap-4 border-t border-border pt-6 sm:flex-row sm:items-center" aria-label="Related help">
        <div><h2 class="font-semibold text-foreground">New to these classifications?</h2><p class="mt-1 text-sm text-muted">Start with the framework and see how the dimensions work together.</p></div>
        <x-ui.button :href="route('help.sha-2011-primer')" variant="secondary">Read the SHA 2011 Primer</x-ui.button>
    </section>
</div>
