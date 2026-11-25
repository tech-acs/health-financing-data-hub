@if ($findings !== [])
    <x-ui.panel title="Blocking findings">
        <ul class="space-y-3">
            @foreach ($findings as $finding)
                <li class="rounded-md border border-border p-3 text-sm">
                    <span class="font-semibold">{{ $finding['code'] }}</span>
                    @if (isset($finding['record'])) · source record {{ $finding['record'] }}@endif
                    @if (isset($finding['source_column'])) · source column {{ $finding['source_column'] }} → {{ $finding['output_column'] }}@endif
                    <p>{{ $finding['message'] }}</p>
                </li>
            @endforeach
        </ul>
    </x-ui.panel>
@endif
