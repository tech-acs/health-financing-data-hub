<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Applications'], ['label' => 'NHA'], ['label' => $tab === 'dashboard' ? 'Dashboard' : 'Tables']]" />
    <x-layout.page-header eyebrow="Applications / NHA" :title="$tab === 'dashboard' ? 'Dashboard' : 'Tables'" description="Versioned SHA accounts assembled from selected warehouse evidence; these working views are not statistical releases.">
        @if (auth()->user()->can('create', \App\Models\ShaAccount::class))
            <x-slot name="actions"><x-ui.button :href="route('workspace.sha.accounts.create')">Assemble account</x-ui.button></x-slot>
        @endif
    </x-layout.page-header>

    <div class="mt-8 space-y-6">
        @if (auth()->user()->can('view:exchange-datasets'))
            <x-ui.card>
                <h2 class="font-semibold text-foreground">Input evidence and table readiness</h2>
                <p class="mt-1 text-sm text-muted">Review the country-year inventory before selecting source evidence. Inventory does not imply national completeness.</p>
                <form method="GET" action="{{ route('applications.nha.inventory') }}" class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
                    <x-ui.input id="nha-inventory-year" name="year" type="number" min="1900" max="2100" required label="Reporting year" :value="is_numeric($result['account']->period ?? null) ? $result['account']->period : date('Y')" />
                    <x-ui.button type="submit" variant="secondary">Assess inputs</x-ui.button>
                </form>
            </x-ui.card>
        @endif
        @if ($available->isEmpty())
            <x-ui.empty-state title="No accessible SHA accounts" description="Assemble an account from an eligible warehouse version to see scoped NHA results. Restricted accounts are not shown." icon="accounts" />
        @else
            <x-ui.card>
                <form method="GET" action="{{ route('applications.nha.'.$tab) }}" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <x-ui.select id="nha-account" name="account" label="Accounting result version" class="min-w-0 flex-1">
                        @foreach ($available as $option)
                            <option value="{{ $option->id }}" @selected($result['account']->id === $option->id)>{{ $option->accountingRound?->name ?? 'Accounting round' }} · {{ $option->period }} · {{ $option->geography }} · {{ $option->version }} ({{ $option->status->value }})</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.button type="submit" variant="secondary">View account</x-ui.button>
                </form>
            </x-ui.card>
            @php $account = $result['account']; @endphp
            <x-ui.alert variant="warning" title="Working account, not an approved statistical release">Account status: {{ $account->status->value }}. Even an approved account requires separate release governance before publication. Recorded expenditure may not represent national completeness.</x-ui.alert>
            @if ($inputFinding)
                <x-ui.alert variant="warning" title="Input version updated">{{ $inputFinding }}</x-ui.alert>
            @endif
            <x-ui.card>
                <h2 class="text-lg font-semibold text-foreground">{{ $account->period }} · {{ $account->geography }} · {{ $account->version }}</h2>
                <p class="mt-2 text-sm text-muted">Round: {{ $account->accountingRound?->name ?? 'Not recorded' }} · Currency: {{ $result['currency'] ?? 'Unavailable' }} · Method: {{ $account->method_version }} · Account ID: {{ $account->account_id }}</p>
                @foreach ($account->source_lineage ?? [] as $source)
                    <p class="mt-2 text-sm text-muted">Pinned warehouse input #{{ $source['exchange_version_id'] ?? 'Unavailable' }} · version {{ $source['version_number'] ?? 'Unavailable' }} · {{ $source['dataset_key'] ?? 'Prepared evidence' }} · Role: {{ $source['role'] ?? 'Not recorded' }} · Coverage: {{ $source['coverage'] ?? 'Not recorded' }} · Selection: {{ $source['selection_reason'] ?? 'Not recorded' }}</p>
                @endforeach
                <details class="mt-3 border-t border-border pt-3 text-sm">
                    <summary class="cursor-pointer font-semibold text-foreground">Mapping and processing provenance</summary>
                    @forelse ($account->mapping_lineage ?? [] as $key => $mapping)
                        <p class="mt-2 text-muted">{{ is_string($key) ? str($key)->headline() : 'Mapping '.($key + 1) }}: {{ is_scalar($mapping) ? $mapping : json_encode($mapping, JSON_UNESCAPED_UNICODE) }}</p>
                    @empty
                        <p class="mt-2 text-muted">No separate mapping versions were recorded for this prepared input.</p>
                    @endforelse
                    @foreach ($account->source_lineage ?? [] as $source)
                        @if (! empty($source['processing_provenance']))
                            <p class="mt-2 text-muted">Input #{{ $source['exchange_version_id'] ?? 'Unavailable' }} processing: {{ json_encode($source['processing_provenance'], JSON_UNESCAPED_UNICODE) }}</p>
                        @endif
                    @endforeach
                </details>
                @if ($account->qualityFindings->isNotEmpty())
                    <ul class="mt-3 list-disc pl-5 text-sm text-warning">@foreach ($account->qualityFindings as $finding)<li>{{ $finding->message }}</li>@endforeach</ul>
                @endif
                @if ($canExport && $tab === 'tables')
                    <div class="mt-4 flex flex-wrap gap-2">
                        <x-ui.button variant="secondary" :navigate="false" :href="route('applications.nha.account.csv', $account)">Download working CSV</x-ui.button>
                        <x-ui.button variant="secondary" :navigate="false" :href="route('applications.nha.account.pdf', $account)">Download working PDF</x-ui.button>
                    </div>
                @endif
            </x-ui.card>
            <div class="grid gap-4 sm:grid-cols-2">
                <x-data.metric-card label="Recorded current health expenditure (CHE)" :value="$result['che'] === null ? 'Unavailable' : $result['che'].' '.$result['currency']" />
                <x-data.metric-card label="Capital expenditure (excluded from CHE)" :value="$result['capital'] === null ? 'Unavailable' : $result['capital'].' '.$result['currency']" />
            </div>
            @if ($tab === 'dashboard')
                <x-ui.card>
                    <h2 class="font-semibold text-foreground">Account overview</h2>
                    <p class="mt-2 text-sm text-muted">These figures and table readiness come from the selected account version, not a separate warehouse calculation. Open Tables for SHA breakdowns.</p>
                    <p class="mt-3 text-sm text-muted">HC: {{ $result['hc']['status'] }} · HF: {{ $result['hf']['status'] }} · HP: {{ $result['hp']['status'] }}</p>
                    <x-ui.button class="mt-4" variant="secondary" :href="route('applications.nha.tables', ['account' => $account->id])">View tables</x-ui.button>
                </x-ui.card>
            @else
                @foreach (['hc' => 'Health-care function (HC)', 'hf' => 'Financing scheme (HF)', 'hp' => 'Health-care provider (HP)'] as $key => $title)
                    @php $table = $result[$key]; @endphp
                    <section aria-labelledby="{{ $key }}-heading" class="space-y-3">
                        <h2 id="{{ $key }}-heading" class="text-lg font-semibold text-foreground">Current expenditure by {{ $title }}</h2>
                        <p class="text-sm text-muted">{{ $table['status'] }} · {{ $table['reason'] }}</p>
                        @if ($table['unclassified'] !== null)
                            <p class="text-sm font-medium text-warning">Unclassified {{ strtoupper($key) }} expenditure: {{ $table['unclassified'] }} {{ $result['currency'] }} (not zero or an assigned SHA code).</p>
                        @endif
                        @if ($table['rows'] !== [])
                            <x-data.table>
                                <table class="min-w-full divide-y divide-border text-left text-sm">
                                    <caption class="sr-only">{{ $title }} for account {{ $account->version }}</caption>
                                    <thead class="bg-surface-muted"><tr><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase text-muted">Code</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase text-muted">Label</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase text-muted">Version</th><th scope="col" class="px-5 py-3 text-right text-xs font-semibold uppercase text-muted">Amount ({{ $result['currency'] }})</th></tr></thead>
                                    <tbody class="divide-y divide-border">@foreach ($table['rows'] as $row)<tr><th scope="row" class="px-5 py-3 font-medium text-foreground">{{ $row['code'] }}</th><td class="px-5 py-3 text-foreground">{{ $row['label'] }}</td><td class="px-5 py-3 text-muted">{{ $row['version'] }}</td><td class="px-5 py-3 text-right tabular-nums text-foreground">{{ $row['amount'] }}</td></tr>@endforeach</tbody>
                                </table>
                            </x-data.table>
                        @endif
                    </section>
                @endforeach
                @foreach (['hf_hc' => ['Financing scheme', 'function', 'HF', 'HC'], 'hf_hp' => ['Financing scheme', 'provider', 'HF', 'HP'], 'hc_hp' => ['Health-care function', 'provider', 'HC', 'HP']] as $crossKey => [$rowLabel, $crossLabel, $rowDimension, $crossDimension])
                @php $cross = $result[$crossKey]; @endphp
                <section aria-labelledby="{{ $crossKey }}-heading" class="space-y-3">
                    <h2 id="{{ $crossKey }}-heading" class="text-lg font-semibold text-foreground">{{ $rowLabel }} by {{ $crossLabel }} ({{ $rowDimension }} × {{ $crossDimension }})</h2>
                    <p class="text-sm text-muted">{{ $cross['status'] }} · {{ $cross['reason'] }}</p>
                    @if ($cross['unclassified'] !== null)<p class="text-sm font-medium text-warning">Unclassified joint expenditure: {{ $cross['unclassified'] }} {{ $result['currency'] }}.</p>@endif
                    @if ($cross['findings'] !== [])<ul class="list-disc pl-5 text-sm text-warning">@foreach ($cross['findings'] as $finding)<li>{{ $finding }}</li>@endforeach</ul>@endif
                    @if ($cross['total'] !== null)
                        <p class="text-sm text-muted">Jointly classified total: {{ $cross['total'] }} {{ $result['currency'] }}. Row and column totals cover jointly classified evidence only. Unavailable cells indicate no jointly classified evidence, not zero. Scroll horizontally to view all columns.</p>
                        <x-data.table>
                            <table class="min-w-full divide-y divide-border text-left text-sm">
                                <caption class="sr-only">{{ $rowDimension }} by {{ $crossDimension }} current expenditure for account {{ $account->version }}</caption>
                                <thead class="bg-surface-muted"><tr><th scope="col" class="px-5 py-3">{{ $rowLabel }}</th>@foreach ($cross['columns'] as $column)<th scope="col" class="px-5 py-3">{{ $column['code'] }} · {{ $column['label'] }} ({{ $column['version'] }})</th>@endforeach<th scope="col" class="px-5 py-3">Total</th></tr></thead>
                                <tbody class="divide-y divide-border">
                                    @foreach ($cross['rows'] as $row)
                                        <tr><th scope="row" class="px-5 py-3">{{ $row['code'] }} · {{ $row['label'] }} ({{ $row['version'] }})</th>@foreach ($cross['columns'] as $key => $column)<td class="px-5 py-3 text-right tabular-nums">{{ $row['cells'][$key] ?? 'Unavailable' }}</td>@endforeach<td class="px-5 py-3 text-right tabular-nums">{{ $row['total'] }}</td></tr>
                                    @endforeach
                                    <tr><th scope="row" class="px-5 py-3">Total</th>@foreach ($cross['columns'] as $key => $column)<td class="px-5 py-3 text-right tabular-nums">{{ $cross['column_totals'][$key] }}</td>@endforeach<td class="px-5 py-3 text-right tabular-nums">{{ $cross['total'] }}</td></tr>
                                </tbody>
                            </table>
                        </x-data.table>
                    @endif
                        @if ($cross['details'] !== [])
                            <details class="rounded-md border border-border bg-surface p-4 text-sm">
                                <summary class="cursor-pointer font-semibold text-foreground">Current expenditure source details</summary>
                                <p class="mt-2 text-muted">Rows with an unclassified dimension or unavailable amount do not contribute to the cross-table. Account-row amounts may differ from source values where an allocation or evidence decision was applied.</p>
                                <ul class="mt-3 space-y-3">
                                    @foreach ($cross['details'] as $detail)
                                        <li class="border-t border-border pt-3">
                                            <p class="font-medium text-foreground">{{ $detail['code'] }} ({{ $detail['version'] }}) · {{ $detail['location'] }} · {{ $detail['amount'] }} {{ $result['currency'] }}</p>
                                            <p class="mt-1 break-words text-muted">{{ $detail['source'] }}</p>
                                        </li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                </section>
                @endforeach
            @endif
        @endif
    </div>
</x-app-layout>
