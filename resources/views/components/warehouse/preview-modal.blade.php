@props(['version', 'sample'])

<x-ui.modal id="warehouse-preview-title" size="3xl" :focus-trap="true"
    :title="'Preview: '.$version->edition->series->name"
    :description="$version->edition->coverage.' · Version '.$version->version_number.' · Read-only sample of up to 10 parsed rows, not the full dataset or a processing result.'"
    close-action="closePreview">
    @if ($sample['rows'] !== [])
        @php($columns = array_values(array_unique(array_merge(...array_map('array_keys', $sample['rows'])))))
        <x-data.table class="hidden sm:block">
            <table class="min-w-full divide-y divide-border text-left">
                <caption class="sr-only">First {{ count($sample['rows']) }} parsed rows of {{ $version->edition->series->name }}</caption>
                <thead class="bg-surface-muted"><tr><th scope="col" class="px-4 py-3 text-xs font-semibold uppercase text-muted">Row</th>@foreach ($columns as $column)<th scope="col" class="px-4 py-3 text-xs font-semibold uppercase text-muted">{{ $column }}</th>@endforeach</tr></thead>
                <tbody class="divide-y divide-border">
                    @foreach ($sample['rows'] as $row)
                        <tr wire:key="lake-sample-table-{{ $version->id }}-{{ $loop->index }}">
                            <th scope="row" class="px-4 py-3 text-xs font-semibold text-muted">{{ $loop->iteration }}</th>
                            @foreach ($columns as $column)
                                @php($value = $row[$column] ?? null)
                                <td class="max-w-xs px-4 py-3 text-sm text-foreground"><span class="block whitespace-pre-wrap break-words">{{ $value === null ? 'Missing' : (is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? $value : json_encode($value))) }}</span></td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-data.table>
        <div class="space-y-3 sm:hidden">
            @foreach ($sample['rows'] as $row)
                <div class="rounded border border-border bg-surface-muted p-3" wire:key="lake-sample-card-{{ $version->id }}-{{ $loop->index }}">
                    <h3 class="text-xs font-semibold text-muted">Row {{ $loop->iteration }}</h3>
                    <dl>
                        @foreach ($row as $field => $value)
                            <div class="mt-2 min-w-0"><dt class="text-xs font-semibold text-muted">{{ $field }}</dt><dd class="whitespace-pre-wrap break-words text-sm text-foreground">{{ $value === null ? 'Missing' : (is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? $value : json_encode($value))) }}</dd></div>
                        @endforeach
                    </dl>
                </div>
            @endforeach
        </div>
    @else
        <x-ui.empty-state title="Preview unavailable" :description="$sample['reason'] ?? 'No preview rows are available.'" icon="sources" />
    @endif
</x-ui.modal>
