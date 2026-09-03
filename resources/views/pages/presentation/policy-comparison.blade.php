<x-public-layout>
    <section class="mx-auto max-w-7xl space-y-8 px-5 py-12 sm:px-8 lg:px-10 lg:py-16">
        <x-layout.breadcrumbs :items="[['label' => 'Analytics & Publication', 'url' => route('presentation.dashboard')], ['label' => 'Policy Comparison']]" />
        <x-layout.page-header eyebrow="Analytics & Publication" title="Policy Comparison" description="Compare eligible dashboard indicators across the periods and geographies exposed by featured releases." />
        @if (! $comparison->available)
            <x-ui.empty-state title="Policy comparison is unavailable" description="No eligible comparison evidence is available for this presentation." icon="dashboard" />
        @else
            <x-ui.panel title="Comparison context" description="Selections are encoded in the URL and can be shared. Empty selections show all available observations.">
                <form method="get" action="{{ route('presentation.policy-comparison') }}" class="grid gap-4 md:grid-cols-[1fr_1fr_auto] md:items-end">
                    <x-ui.select label="Periods" name="periods[]" multiple><option value="">All available periods</option>@foreach ($comparison->periods as $period)<option value="{{ $period }}" @selected(in_array($period, (array) request('periods', []), true))>{{ $period }}</option>@endforeach</x-ui.select>
                    <x-ui.select label="Geographies" name="geographies[]" multiple><option value="">All available geographies</option>@foreach ($comparison->geographies as $geography)<option value="{{ $geography }}" @selected(in_array($geography, (array) request('geographies', []), true))>{{ $geography }}</option>@endforeach</x-ui.select>
                    <x-ui.button type="submit">Compare</x-ui.button>
                </form>
                <div class="mt-4 flex flex-wrap gap-3"><x-ui.button :href="route('presentation.policy-briefing', request()->query())" variant="secondary">Download policy briefing</x-ui.button><a href="{{ route('presentation.policy-comparison') }}" class="inline-flex min-h-10 items-center rounded-md px-3 text-sm font-semibold text-muted hover:bg-surface-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Clear comparison</a></div>
            </x-ui.panel>
            <x-ui.panel title="Comparable evidence" description="Unavailable and non-comparable observations are not converted to zero.">
                <div class="overflow-x-auto" tabindex="0"><table class="min-w-[64rem] text-left text-sm"><caption class="sr-only">Policy indicator comparison across periods and geographies</caption><thead class="bg-surface-muted"><tr>@foreach (['Indicator', 'Period', 'Geography', 'Value', 'Unit', 'Release', 'Quality', 'Limitations'] as $heading)<th scope="col" class="px-3 py-3 text-xs font-semibold uppercase tracking-wider text-muted">{{ $heading }}</th>@endforeach</tr></thead><tbody class="divide-y divide-border">@forelse ($comparison->rows as $row)<tr><th scope="row" class="px-3 py-3 font-medium text-foreground">{{ $row['title'] }} <span class="block font-mono text-xs text-muted">{{ $row['code'] }}</span></th><td class="px-3 py-3 text-muted">{{ $row['period'] }}</td><td class="px-3 py-3 text-muted">{{ $row['geography'] }}</td><td class="px-3 py-3 font-semibold text-foreground">{{ $row['value'] ?? 'Unavailable' }}</td><td class="px-3 py-3 text-muted">{{ $row['unit'] }}</td><td class="px-3 py-3 text-muted">{{ $row['release'] }}</td><td class="px-3 py-3 text-muted">{{ $row['quality'] }}</td><td class="px-3 py-3 text-muted">{{ $row['limitations'] === [] ? 'None recorded' : json_encode($row['limitations']) }}</td></tr>@empty<tr><td colspan="8" class="px-3 py-8 text-center text-muted">No comparable observations match the selected context.</td></tr>@endforelse</tbody></table></div>
                <p class="mt-5 text-sm text-muted" role="status">{{ count($comparison->rows) }} observation(s) shown from {{ count($comparison->periods) }} period(s) and {{ count($comparison->geographies) }} geography/ies. Release: {{ $comparison->package?->version }}</p>
            </x-ui.panel>
        @endif
    </section>
</x-public-layout>
