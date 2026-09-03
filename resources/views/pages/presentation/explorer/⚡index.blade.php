<?php

use App\Services\IndicatorExplorerResult;
use App\Services\IndicatorExplorerService;
use App\Services\SavedIndicatorExplorerQueryService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Layout('layouts.public')] class extends Component
{
    #[Url(as: 'period')]
    public string $period = '';

    #[Url(as: 'geography')]
    public string $geography = '';

    #[Url(as: 'domain')]
    public string $domain = '';

    #[Url(as: 'disease')]
    public string $disease = '';

    #[Url(as: 'indicators')]
    public array $indicators = [];

    public string $queryName = '';

    public ?int $editingQueryId = null;

    public string $editingQueryName = '';

    public ?string $savedQueryMessage = null;

    public array $unavailableSavedIndicators = [];

    private IndicatorExplorerService $explorer;

    private SavedIndicatorExplorerQueryService $savedQueries;

    public function boot(IndicatorExplorerService $explorer, SavedIndicatorExplorerQueryService $savedQueries): void
    {
        $this->explorer = $explorer;
        $this->savedQueries = $savedQueries;
    }

    public function updated(): void
    {
        unset($this->result);
    }

    #[Computed]
    public function savedQueryList(): \Illuminate\Support\Collection
    {
        $user = auth()->user();

        return $this->canSaveQueries()
            ? $this->savedQueries->list($user)
            : collect();
    }

    public function saveQuery(): void
    {
        $user = auth()->user();
        abort_unless($user !== null, 403);
        $this->validate(['queryName' => ['required', 'string', 'max:100']]);
        $this->savedQueries->save($user, $this->queryName, $this->activeFilters());
        $this->queryName = '';
        $this->savedQueryMessage = 'Query saved.';
        unset($this->savedQueryList);
    }

    public function restoreQuery(int $queryId): void
    {
        $user = auth()->user();
        abort_unless($user !== null, 403);
        $restored = $this->savedQueries->restore($user, $queryId);
        $filters = $restored['filters'];
        $this->period = (string) ($filters['period'] ?? '');
        $this->geography = (string) ($filters['geography'] ?? '');
        $this->domain = (string) ($filters['domain'] ?? '');
        $this->disease = (string) ($filters['disease'] ?? '');
        $this->indicators = $filters['indicators'] ?? [];
        $this->unavailableSavedIndicators = $restored['unavailable_indicators'];
        $this->savedQueryMessage = $this->unavailableSavedIndicators === []
            ? 'Query reopened.'
            : 'Query reopened. Some saved indicators are no longer available.';
        unset($this->result);
    }

    public function beginRename(int $queryId, string $name): void
    {
        $this->editingQueryId = $queryId;
        $this->editingQueryName = $name;
    }

    public function renameQuery(): void
    {
        $user = auth()->user();
        abort_unless($user !== null && $this->editingQueryId !== null, 403);
        $this->validate(['editingQueryName' => ['required', 'string', 'max:100']]);
        $this->savedQueries->update($user, $this->editingQueryId, $this->editingQueryName);
        $this->editingQueryId = null;
        $this->editingQueryName = '';
        $this->savedQueryMessage = 'Query renamed.';
        unset($this->savedQueryList);
    }

    public function deleteQuery(int $queryId): void
    {
        $user = auth()->user();
        abort_unless($user !== null, 403);
        $this->savedQueries->delete($user, $queryId);
        $this->savedQueryMessage = 'Query removed.';
        unset($this->savedQueryList);
    }

    /** @return array<string, mixed> */
    private function activeFilters(): array
    {
        return array_filter([
            'period' => $this->period,
            'geography' => $this->geography,
            'domain' => $this->domain,
            'disease' => $this->disease,
            'indicators' => $this->indicators,
        ], fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }

    private function canSaveQueries(): bool
    {
        $user = auth()->user();

        return $user !== null
            && $user->country_code === config('health_financing.instance.country_code')
            && Gate::forUser($user)->allows('save indicator explorer queries');
    }

    #[Computed]
    public function result(): IndicatorExplorerResult
    {
        return $this->explorer->query(auth()->user(), ['period' => $this->period, 'geography' => $this->geography, 'domain' => $this->domain, 'disease' => $this->disease, 'indicators' => $this->indicators]);
    }

    public function render(): mixed
    {
        return $this->view();
    }
};
?>

<div>
    <section class="mx-auto max-w-7xl space-y-8 px-5 py-12 sm:px-8 lg:px-10 lg:py-16">
        <x-layout.breadcrumbs :items="[['label' => 'Analytics & Publication'], ['label' => 'Indicator Data Explorer']]" />
        <x-layout.page-header eyebrow="Analytics & Publication" title="Indicator Data Explorer" description="Compare governed indicators across the periods and geographies available in the current release.">
            <x-slot name="actions">@if ($this->result->available)<div class="flex flex-wrap gap-2"><x-ui.button variant="secondary" :href="route('presentation.explorer.export', array_merge(['format' => 'xlsx'], array_filter(['period' => $period, 'geography' => $geography, 'domain' => $domain, 'disease' => $disease, 'indicators' => $indicators])))"><x-ui.icon name="download" size="4" /> Excel</x-ui.button><x-ui.button variant="secondary" :href="route('presentation.explorer.export', array_filter(['period' => $period, 'geography' => $geography, 'domain' => $domain, 'disease' => $disease, 'indicators' => $indicators]))">CSV</x-ui.button><x-ui.button variant="secondary" :href="route('presentation.explorer.export', array_merge(['format' => 'json'], array_filter(['period' => $period, 'geography' => $geography, 'domain' => $domain, 'disease' => $disease, 'indicators' => $indicators])))">JSON</x-ui.button></div>@endif</x-slot>
        </x-layout.page-header>
        @php($explorerReason = $this->result->reason ?? 'No discoverable indicators are available for this audience.')
        <x-ui.panel title="Choose a view" description="Filters are encoded in the URL and can be shared with another analyst.">
            <div class="grid gap-4 md:grid-cols-4">
                <x-ui.select label="Period" wire:model.live="period"><option value="">All available periods</option>@foreach ($this->result->periods as $option)<option value="{{ $option }}">{{ $option }}</option>@endforeach</x-ui.select>
                <x-ui.select label="Geography" wire:model.live="geography"><option value="">All available geographies</option>@foreach ($this->result->geographies as $option)<option value="{{ $option }}">{{ $option }}</option>@endforeach</x-ui.select>
                <x-ui.select label="Indicator domain" wire:model.live="domain"><option value="">All available domains</option>@foreach ($this->result->domains as $option)<option value="{{ $option }}">{{ str($option)->headline() }}</option>@endforeach</x-ui.select>
                @if ($this->result->diseases !== [])<x-ui.select label="Disease" wire:model.live="disease"><option value="">All available diseases</option>@foreach ($this->result->diseases as $option)<option value="{{ $option }}">{{ $option }}</option>@endforeach</x-ui.select>@endif
            </div>
            <div class="mt-5"><p class="text-sm font-medium text-foreground">Indicators</p><div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">@foreach ($this->result->indicators as $code)<x-ui.checkbox label="{{ $code }}" value="{{ $code }}" wire:model.live="indicators" />@endforeach</div></div>
        </x-ui.panel>
        @if ($this->canSaveQueries())
            <x-ui.panel title="Saved queries" description="Save this URL-backed view for your account without copying indicator values.">
                @if ($savedQueryMessage)<x-ui.alert variant="success" title="Saved query">{{ $savedQueryMessage }}</x-ui.alert>@endif
                @if ($unavailableSavedIndicators !== [])<x-ui.alert variant="warning" title="Some saved indicators are unavailable">{{ implode(', ', $unavailableSavedIndicators) }}</x-ui.alert>@endif
                <form wire:submit="saveQuery" class="mt-4 flex flex-wrap items-end gap-3">
                    <x-ui.input label="Query name" wire:model="queryName" placeholder="My annual view" />
                    <x-ui.button type="submit">Save current view</x-ui.button>
                </form>
                @if ($this->savedQueryList->isNotEmpty())
                    <ul class="mt-5 divide-y divide-border rounded-md border border-border">
                        @foreach ($this->savedQueryList as $savedQuery)
                            <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                                @if ($editingQueryId === $savedQuery->id)
                                    <form wire:submit="renameQuery" class="flex flex-wrap items-end gap-2">
                                        <x-ui.input label="Rename query" wire:model="editingQueryName" />
                                        <x-ui.button type="submit" size="sm">Rename</x-ui.button>
                                        <x-ui.button type="button" size="sm" variant="secondary" wire:click="$set('editingQueryId', null)">Cancel</x-ui.button>
                                    </form>
                                @else
                                    <div><p class="font-medium text-foreground">{{ $savedQuery->name }}</p><p class="text-xs text-muted">{{ count($savedQuery->filters) }} active filter(s)</p></div>
                                    <div class="flex flex-wrap gap-2">
                                        <x-ui.button type="button" size="sm" wire:click="restoreQuery({{ $savedQuery->id }})">Open</x-ui.button>
                                        <x-ui.button type="button" size="sm" variant="secondary" wire:click="beginRename({{ $savedQuery->id }}, @js($savedQuery->name))">Rename</x-ui.button>
                                        <x-ui.button type="button" size="sm" variant="secondary" wire:click="deleteQuery({{ $savedQuery->id }})">Remove</x-ui.button>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-ui.panel>
        @endif
        @if (! $this->result->available)
            <x-ui.empty-state title="Indicator evidence is unavailable" :description="$explorerReason" icon="chart" />
        @elseif ($this->result->rows === [])
            <x-ui.empty-state title="No indicators match these filters" description="Choose another period, geography, domain, or indicator." icon="search" />
        @else
            <x-ui.panel title="Results" :description="'Release '.$this->result->package?->version.' · '.$this->result->package?->reference_period">
                <div class="space-y-8">
                    @if ($this->result->unavailableReasons !== [])<x-ui.alert variant="warning" title="Some evidence is unavailable">{{ implode(' ', $this->result->unavailableReasons) }}</x-ui.alert>@endif
                    <div class="space-y-3" aria-describedby="indicator-chart-description"><p id="indicator-chart-description" class="text-sm text-muted">Bar lengths provide a visual comparison; the synchronized table below contains the exact values.</p>@foreach ($this->result->rows as $row)<div class="grid gap-2 sm:grid-cols-[minmax(10rem,16rem)_1fr] sm:items-center"><div class="text-sm text-foreground">{{ $row['title'] }} <span class="text-xs text-muted">({{ $row['period'] }})</span></div><div class="h-8 rounded-sm bg-surface-muted"><div class="flex h-full min-w-[2rem] items-center rounded-sm bg-primary px-2 text-xs font-semibold text-primary-foreground" style="width: {{ min(100, max(4, abs((float) $row['value']))) }}%">{{ $row['value'] }} {{ $row['unit'] }}</div></div></div>@endforeach</div>
            <div class="overflow-x-auto rounded-md border border-border"><table id="indicator-results" class="min-w-[60rem] divide-y divide-border text-left"><caption class="sr-only">Indicator explorer results</caption><thead class="bg-surface-muted"><tr>@foreach (['Indicator', 'Domain', 'Period', 'Geography', 'Disease', 'Value', 'Quality', 'Release'] as $heading)<th scope="col" class="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-muted">{{ $heading }}</th>@endforeach</tr></thead><tbody class="divide-y divide-border">@foreach ($this->result->rows as $row)<tr><th scope="row" class="px-4 py-3 text-sm font-medium text-foreground">{{ $row['title'] }}<span class="block font-mono text-xs text-muted">{{ $row['code'] }}</span></th><td class="px-4 py-3 text-sm text-muted">{{ $row['domain'] ?? 'Not classified' }}</td><td class="px-4 py-3 text-sm text-muted">{{ $row['period'] }}</td><td class="px-4 py-3 text-sm text-muted">{{ $row['geography'] }}</td><td class="px-4 py-3 text-sm text-muted">{{ $row['disease_code'] ?? 'Not disease-scoped' }}</td><td class="px-4 py-3 text-sm font-semibold text-foreground">{{ $row['value'] }} {{ $row['unit'] }}</td><td class="px-4 py-3 text-sm text-muted">{{ $row['quality'] ?? 'Not assessed' }}</td><td class="px-4 py-3 text-sm text-muted">{{ $row['release'] }}</td></tr>@endforeach</tbody></table></div>
                </div>
            </x-ui.panel>
        @endif
        <x-ui.alert variant="info" title="Available dimensions">Region and other analytical dimensions will appear here as governed evidence becomes eligible for this release.</x-ui.alert>
    </section>
</div>
