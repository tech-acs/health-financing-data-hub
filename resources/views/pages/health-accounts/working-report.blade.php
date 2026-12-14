<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Applications'], ['label' => 'NHA working report']]" />
    <x-layout.page-header eyebrow="Applications · NHA" title="NHA working report" description="Inspect a classified, admitted warehouse dataset without changing its source or creating an approved account." />

    <div class="mt-8 space-y-6">
        <x-ui.card>
            <h2 class="font-semibold text-foreground">Country-year input inventory</h2>
            <p class="mt-1 text-sm text-muted">Inspect available and missing source evidence before choosing a dataset. No accounting round is required.</p>
            <form method="GET" action="{{ route('applications.nha.inventory') }}" class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
                <x-ui.input id="inventory-year" name="year" type="number" min="1900" max="2100" required label="Reporting year" :value="date('Y')" />
                <x-ui.button type="submit" variant="secondary">Assess inputs</x-ui.button>
            </form>
        </x-ui.card>
        <x-ui.card>
            <form method="GET" action="{{ route('applications.nha.report') }}" class="flex flex-col gap-4 sm:flex-row sm:items-end">
                <x-ui.select id="dataset" name="dataset" label="Warehouse dataset version" class="min-w-0 flex-1">
                    <option value="">Select a dataset</option>
                    @foreach ($datasets as $dataset)
                        <option value="{{ $dataset->id }}" @selected((string) $selected === (string) $dataset->id)>{{ $dataset->metadata['name'] ?? $dataset->metadata['dataset_key'] ?? 'Dataset' }} · v{{ $dataset->version_number ?? $dataset->id }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.button type="submit">Show report</x-ui.button>
            </form>
            <p class="mt-3 text-xs text-muted">Only accessible datasets with the required SHA fields are listed.</p>
        </x-ui.card>

        @if ($error)
            <x-ui.alert variant="danger" title="Report unavailable">{{ $error }}</x-ui.alert>
        @elseif ($report)
            <x-ui.card>
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider text-primary">Working report · not an approved statistical release</p>
                        <h2 class="mt-2 text-xl font-semibold text-foreground">Health expenditure · {{ $report['period'] }}</h2>
                        <p class="mt-2 text-sm text-muted">{{ $report['geography'] }} · {{ $report['currency'] }} · HC {{ $report['hc_version'] }}@if ($report['hf_version']) · HF {{ $report['hf_version'] }}@endif</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <x-ui.badge variant="info">Working report</x-ui.badge>
                        @if ($canExport)
                            <x-ui.button variant="secondary" :navigate="false" :href="route('applications.nha.report.csv', $report['dataset'])">Download CSV</x-ui.button>
                            <x-ui.button variant="secondary" :navigate="false" :href="route('applications.nha.report.pdf', $report['dataset'])">Download PDF</x-ui.button>
                        @endif
                    </div>
                </div>
                <p class="mt-5 border-t border-border pt-4 text-sm text-muted">
                    Source: {{ $report['dataset']->metadata['name'] ?? $report['dataset']->metadata['dataset_key'] ?? 'Warehouse dataset' }}
                    · version {{ $report['dataset']->version_number ?? $report['dataset']->id }}
                    · warehouse ID {{ $report['dataset']->id }}.
                    Values are calculated from this exact admitted dataset version.
                </p>
            </x-ui.card>

            <section aria-labelledby="hc-heading" class="space-y-3">
                <div>
                    <h2 id="hc-heading" class="text-lg font-semibold text-foreground">Current expenditure by health-care function</h2>
                    <p class="text-sm text-muted">Amounts in {{ $report['currency'] }}. Labels come from the verified built-in HC classification.</p>
                </div>
                <x-data.table>
                    <table class="min-w-full divide-y divide-border text-left text-sm">
                        <thead class="bg-surface-muted"><tr>
                            <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">HC code</th>
                            <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Function</th>
                            <th scope="col" class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Amount ({{ $report['currency'] }})</th>
                        </tr></thead>
                        <tbody class="divide-y divide-border">
                            @foreach ($report['functions'] as $row)
                                <tr><th scope="row" class="px-5 py-3 font-medium text-foreground">{{ $row['code'] }}</th><td class="px-5 py-3 text-foreground">{{ $row['label'] }}</td><td class="px-5 py-3 text-right tabular-nums text-foreground">{{ $row['value'] }}</td></tr>
                            @endforeach
                        </tbody>
                        <tfoot class="bg-surface-muted"><tr><th colspan="2" scope="row" class="px-5 py-3 text-left font-semibold text-foreground">Total current expenditure</th><td class="px-5 py-3 text-right font-semibold tabular-nums text-foreground">{{ $report['current_total'] }}</td></tr></tfoot>
                    </table>
                </x-data.table>
            </section>

            @if ($report['schemes'] !== null)
                <section aria-labelledby="hf-heading" class="space-y-3">
                    <div>
                        <h2 id="hf-heading" class="text-lg font-semibold text-foreground">Current expenditure by financing scheme</h2>
                        <p class="text-sm text-muted">The same current expenditure, viewed by HF code. Do not add the HC and HF totals together.</p>
                    </div>
                    <x-data.table>
                        <table class="min-w-full divide-y divide-border text-left text-sm">
                            <thead class="bg-surface-muted"><tr>
                                <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">HF code</th>
                                <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Scheme</th>
                                <th scope="col" class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Amount ({{ $report['currency'] }})</th>
                            </tr></thead>
                            <tbody class="divide-y divide-border">
                                @foreach ($report['schemes'] as $row)
                                    <tr><th scope="row" class="px-5 py-3 font-medium text-foreground">{{ $row['code'] }}</th><td class="px-5 py-3 text-foreground">{{ $row['label'] }}</td><td class="px-5 py-3 text-right tabular-nums text-foreground">{{ $row['value'] }}</td></tr>
                                @endforeach
                            </tbody>
                            <tfoot class="bg-surface-muted"><tr><th colspan="2" scope="row" class="px-5 py-3 text-left font-semibold text-foreground">Total current expenditure</th><td class="px-5 py-3 text-right font-semibold tabular-nums text-foreground">{{ $report['current_total'] }}</td></tr></tfoot>
                        </table>
                    </x-data.table>
                </section>
            @endif

            @if ($report['capital_total'] !== null)
                <x-ui.card>
                    <h2 class="text-lg font-semibold text-foreground">Capital expenditure</h2>
                    <p class="mt-2 text-sm text-muted">Reported separately; not included in current expenditure.</p>
                    <p class="mt-3 text-xl font-semibold tabular-nums text-foreground">{{ $report['capital_total'] }} {{ $report['currency'] }}</p>
                </x-ui.card>
            @endif
        @elseif ($datasets->isEmpty())
            <x-ui.empty-state title="No report-ready datasets" description="Import and admit a SHA-classified table with period, geography, expenditure type, value, currency and HC codes before viewing a working report." icon="accounts" />
        @else
            <x-ui.empty-state title="Select a classified dataset" description="Choose an admitted warehouse version to view its current health expenditure tables." icon="accounts" />
        @endif
    </div>
</x-app-layout>
