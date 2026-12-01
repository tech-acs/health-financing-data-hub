@if ($findings !== [])
    <x-ui.panel title="Blocking findings">
        <ul class="space-y-3">
            @foreach ($findings as $finding)
                <li class="rounded-md border border-border p-3 text-sm">
                    <span class="font-semibold">{{ $finding['code'] }}</span>
                    @if (isset($finding['record'])) · source record {{ $finding['record'] }}@endif
                    @if (isset($finding['source_column'])) · source column {{ $finding['source_column'] }} → {{ $finding['output_column'] }}@endif
                    @if (isset($finding['output_columns']))<p>Key fields: {{ implode(', ', $finding['output_columns']) }}</p>@endif
                    @if (isset($finding['first_record']))<p>First conflicting source record: {{ $finding['first_record'] }}</p>@endif
                    <p>{{ $finding['code'] === 'preparation_failed' ? 'This earlier run failed during processing. Ask an administrator to inspect the system before starting a new run.' : $finding['message'] }}</p>
                    @if (isset($finding['rule']))<p class="text-xs text-muted">Rule: {{ $finding['rule'] }} · State: {{ $finding['state'] ?? 'structural' }}</p>@endif
                    @if (isset($finding['evidence']))<p class="whitespace-pre-wrap break-all">Source evidence (up to 200 characters): {{ $finding['evidence'] }}</p>@endif
                </li>
            @endforeach
        </ul>
    </x-ui.panel>
@endif
