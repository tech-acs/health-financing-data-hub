@if ($rows !== [])
    <x-ui.panel title="Prepared values" description="Source order and configured field order are preserved. Scroll horizontally for wide tables. Missing values are labelled and are distinct from zero.">
        <x-data.table>
            <table class="min-w-full divide-y divide-border text-left text-sm">
                <caption class="sr-only">Prepared values and original source record coordinates</caption>
                <thead class="bg-surface-muted"><tr>
                    <th scope="col" class="px-4 py-3">Source record</th>
                    @foreach (array_keys($rows[0]['data']) as $name)<th scope="col" class="px-4 py-3">{{ $name }}</th>@endforeach
                    @if (isset($rows[0]['source']))<th scope="col" class="px-4 py-3">Source values (positional)</th>@endif
                </tr></thead>
                <tbody class="divide-y divide-border">
                    @foreach ($rows as $row)
                         <tr><th scope="row" class="px-4 py-3">{{ $row['lineage']['source'] ?? $row['lineage']['record'] ?? 'Unknown' }}<span class="block text-xs font-normal text-muted">@if (isset($row['lineage']['offset'])) Byte {{ $row['lineage']['offset'] }}@endif @if (isset($row['lineage']['line'])) · Line {{ $row['lineage']['line'] }}@endif</span></th>
                            @foreach ($row['data'] as $name => $value)
                                <td class="whitespace-pre-wrap px-4 py-3">{{ $value === null ? (($row['source_states'][$name] ?? '') === 'invalid' ? 'Invalid' : 'Missing ('.($row['source_states'][$name] ?? 'unknown').')') : (is_bool($value) ? ($value ? 'true' : 'false') : $value) }}</td>
                            @endforeach
                            @if (isset($row['source']))<td class="px-4 py-3">{{ json_encode($row['source'], JSON_UNESCAPED_UNICODE) }}</td>@endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-data.table>
    </x-ui.panel>
@else
    <x-ui.empty-state title="No prepared values to display" description="Inspect the scan status and findings; a bounded or interrupted scan does not establish an empty source." icon="sources" />
@endif
