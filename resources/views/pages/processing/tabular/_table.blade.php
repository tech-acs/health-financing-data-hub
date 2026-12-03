@if ($rows !== [])
    <x-data.table>
            <table class="min-w-full divide-y divide-border text-left text-sm">
                <caption class="sr-only">Prepared values and original source record coordinates</caption>
                <thead class="bg-surface-muted"><tr>
                    <th scope="col" class="px-4 py-3">Source record</th>
                    @foreach ($columns ?? array_keys($rows[0]['data']) as $name)<th scope="col" class="px-4 py-3">{{ $name }}</th>@endforeach
                    @if (isset($rows[0]['source']))<th scope="col" class="px-4 py-3">Source values (positional)</th>@endif
                </tr></thead>
                <tbody class="divide-y divide-border">
                    @foreach ($rows as $row)
                         <tr wire:key="prepared-row-{{ ($rowOffset ?? 0) + $loop->index }}"><th scope="row" class="px-4 py-3">{{ $row['lineage']['source'] ?? $row['lineage']['record'] ?? 'Source details' }}<span class="block text-xs font-normal text-muted">@if (isset($row['lineage']['offset'])) Byte {{ $row['lineage']['offset'] }}@endif @if (isset($row['lineage']['line'])) · Line {{ $row['lineage']['line'] }}@endif</span>@if (! isset($row['lineage']['source']) && ! isset($row['lineage']['record']) && filled($row['lineage'] ?? []))<details class="mt-1 text-xs font-normal text-muted"><summary class="cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Show lineage</summary><dl class="mt-1 space-y-1">@foreach ($row['lineage'] as $key => $value)<div><dt class="inline font-semibold">{{ str($key)->headline() }}:</dt> <dd class="inline break-all">{{ is_scalar($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE) }}</dd></div>@endforeach</dl></details>@endif</th>
                            @foreach ($columns ?? array_keys($rows[0]['data']) as $name)
                                @php($value = $row['data'][$name] ?? null)
                                <td class="whitespace-pre-wrap px-4 py-3">{{ $value === null ? (($row['source_states'][$name] ?? '') === 'invalid' ? 'Invalid' : 'Missing ('.($row['source_states'][$name] ?? 'unknown').')') : (is_bool($value) ? ($value ? 'true' : 'false') : $value) }}</td>
                            @endforeach
                            @if (isset($row['source']))<td class="px-4 py-3">{{ json_encode($row['source'], JSON_UNESCAPED_UNICODE) }}</td>@endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
    </x-data.table>
@else
    <x-ui.empty-state title="No prepared values to display" description="Inspect the scan status and findings; a bounded or interrupted scan does not establish an empty source." icon="sources" />
@endif
