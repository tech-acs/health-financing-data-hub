<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Applications'], ['label' => 'NHA', 'url' => route('applications.nha.tables')], ['label' => 'Input inventory']]" />
    <x-layout.page-header eyebrow="Applications · NHA" title="NHA input inventory" description="Candidate evidence and SHA 2011 table readiness for the selected country and year. This is not an assembled or approved account." />

    <div class="mt-8 space-y-6">
        <x-ui.card>
            @php $selectedYear = in_array($year, $reportingYears, true) ? $year : 'other'; @endphp
            <form method="GET" action="{{ route('applications.nha.inventory') }}" x-data="{ yearSelection: @js($selectedYear) }" class="flex flex-col gap-4 sm:flex-row sm:items-end">
                <x-ui.select id="year" label="Reporting year" x-model="yearSelection" x-bind:name="yearSelection === 'other' ? null : 'year'" required>
                    @foreach ($reportingYears as $reportingYear)
                        <option value="{{ $reportingYear }}" @selected($selectedYear === $reportingYear)>{{ $reportingYear }}</option>
                    @endforeach
                    <option value="other" @selected($selectedYear === 'other')>Other year…</option>
                </x-ui.select>
                <div x-show="yearSelection === 'other'" x-cloak>
                    <x-ui.input id="other-year" label="Other reporting year" type="number" min="1900" max="2100" x-bind:name="yearSelection === 'other' ? 'year' : null" x-bind:required="yearSelection === 'other'" :value="$selectedYear === 'other' ? $year : ''" />
                </div>
                <x-ui.button type="submit">Assess evidence</x-ui.button>
            </form>
            <p class="mt-3 text-sm text-muted">Country: {{ config('health_financing.instance.country_code') }} · Year: {{ $year }}. Only versions you may currently inspect are included. Unknown coverage is not a zero.</p>
        </x-ui.card>

        @if ($assessment['lake']->isEmpty() && $assessment['warehouse']->isEmpty())
            <x-ui.empty-state title="No accessible evidence for {{ $year }}" description="No permitted preserved lake versions or admitted warehouse versions match this year. Check source permissions and available reporting periods." icon="sources" />
        @endif

        <section aria-labelledby="readiness-heading" class="space-y-3">
            <h2 id="readiness-heading" class="text-lg font-semibold text-foreground">Seven proposed SHA 2011 tables</h2>
            <p class="text-sm text-muted">Candidate readiness only. Joint dimensions must occur on the same year rows in one version; no amounts are added across versions. A declared complete coverage is not proof of national CHE or reconciliation.</p>
            <div class="grid gap-3 md:grid-cols-2">
                @foreach ($assessment['tables'] as $table)
                    <x-ui.card>
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <h3 class="font-semibold text-foreground">{{ $table['name'] }}</h3>
                            <x-ui.badge :variant="match ($table['status']) { 'Ready' => 'success', 'Partial' => 'warning', default => 'info' }">{{ $table['status'] }}</x-ui.badge>
                        </div>
                        <p class="mt-2 text-sm text-muted">{{ $table['reason'] }}</p>
                    </x-ui.card>
                @endforeach
            </div>
        </section>

        <section aria-labelledby="lake-heading" class="space-y-3">
            <h2 id="lake-heading" class="text-lg font-semibold text-foreground">Preserved Data lake versions</h2>
            <p class="text-sm text-muted">Source systems and owners are provenance, not proof of expenditure. A register or allocation cannot establish CHE.</p>
            @forelse ($assessment['lake'] as $version)
                <x-ui.card>
                    <h3 class="font-semibold text-foreground">{{ $version->edition->series->name }} · lake #{{ $version->id }} · v{{ $version->version_number }}</h3>
                    <p class="mt-2 text-sm text-muted">Source system: {{ $version->edition->series->dataSource?->name ?? 'Not recorded' }} · Owner: {{ $version->edition->series->dataSource?->provider?->name ?? 'Not recorded' }} · Coverage: {{ $version->edition->coverage }} · Status: {{ $version->status }}</p>
                    @if ($version->getAttribute('audit_redacted'))
                        <p class="mt-2 text-sm text-warning">Source-use authorization is no longer available; preview and restricted details are withheld.</p>
                    @else
                        <p class="mt-1 text-sm text-muted">Original: {{ $version->original_filename ?? 'Not recorded' }} · Provenance: {{ $version->provenance_uri ?? 'Not recorded' }}</p>
                        <p class="mt-2 text-sm text-muted">Authorized scope: {{ implode(' · ', array_filter($version->authorized_scope ?? [])) }}. Field meanings are not verified until a dataset contract is admitted.</p>
                    @endif
                </x-ui.card>
            @empty
                <x-ui.empty-state title="No accessible lake versions" description="No preserved versions with evidence for this year are available to you." icon="sources" />
            @endforelse
        </section>

        <section aria-labelledby="warehouse-heading" class="space-y-3">
            <h2 id="warehouse-heading" class="text-lg font-semibold text-foreground">Admitted Data warehouse versions</h2>
            @forelse ($assessment['warehouse'] as $dataset)
                <x-ui.card>
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <h3 class="font-semibold text-foreground">{{ $dataset['name'] }} · warehouse #{{ $dataset['id'] }} · v{{ $dataset['version'] ?? 'unknown' }}</h3>
                        <x-ui.badge variant="info">{{ $dataset['type'] }}</x-ui.badge>
                    </div>
                    <p class="mt-2 text-sm text-muted">Source family: {{ $dataset['family'] }} · Coverage: {{ $dataset['coverage'] }} · Admission quality: {{ $dataset['quality'] }} · Workflow: {{ $dataset['provenance'] }}</p>
                    <p class="mt-2 text-sm text-muted">Lake lineage: @forelse ($dataset['source_ids'] as $id) lake #{{ $id }}@if (! $loop->last), @endif @empty not recorded or not accessible @endforelse</p>
                    @if ($dataset['sources']->isNotEmpty())
                        <p class="mt-1 text-sm text-muted">Original source systems: {{ $dataset['sources']->unique()->implode(', ') }}</p>
                    @endif
                    <p class="mt-2 text-sm text-muted">Access conditions: {{ $dataset['terms']->isEmpty() ? 'No additional terms recorded' : $dataset['terms']->implode('; ') }}</p>
                    <div class="mt-4 grid gap-4 lg:grid-cols-2">
                        <div>
                            <h4 class="text-sm font-semibold text-foreground">Field meanings</h4>
                            <ul class="mt-2 space-y-1 text-sm text-muted">
                                @forelse ($dataset['fields'] as $field)
                                    <li>{{ $field['name'] ?? 'Unnamed' }} · {{ $field['meaning'] ?? 'Meaning not recorded' }} · {{ $field['type'] ?? 'Type unknown' }}</li>
                                @empty
                                    <li>No field contract recorded.</li>
                                @endforelse
                            </ul>
                        </div>
                        <div>
                            <h4 class="text-sm font-semibold text-foreground">Classification coverage in {{ $year }}</h4>
                            <ul class="mt-2 space-y-1 text-sm text-muted">
                                @foreach ($dataset['readiness'] as $dimension => $coverage)
                                    <li>{{ $dimension }} · {{ $coverage['reason'] }}</li>
                                @endforeach
                            </ul>
                        </div>
                    </div>
                </x-ui.card>
            @empty
                <x-ui.empty-state title="No accessible admitted versions" description="No admitted warehouse datasets match this country and year. Preserved source files are not themselves NHA-ready." icon="accounts" />
            @endforelse
        </section>

        <x-ui.panel title="Source family gaps" description="These candidate families have no explicitly identified accessible version for this year. This does not assert that the source does not exist.">
            @if ($assessment['gaps'] === [])
                <p class="text-sm text-muted">All candidate families have at least one identified accessible version; coverage and suitability still need assessment.</p>
            @else
                <ul class="list-disc space-y-1 pl-5 text-sm text-muted">
                    @foreach ($assessment['gaps'] as $gap)
                        <li>{{ $gap }} — no identified accessible evidence</li>
                    @endforeach
                </ul>
            @endif
        </x-ui.panel>
    </div>
</x-app-layout>
