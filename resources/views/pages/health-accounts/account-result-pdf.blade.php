<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>NHA working account {{ $result['account']->version }}</title></head>
<body>
    @php $money = app(\App\Services\DisplaySettings::class); @endphp
    <h1>NHA working account — not an approved statistical release</h1>
    <p>Account status: {{ $result['account']->status->value }} · {{ $result['account']->account_id }} · {{ $result['account']->version }}</p>
    <p>Period: {{ $result['account']->period }} · Geography: {{ $result['account']->geography }} · Currency: {{ $result['currency'] }} · Method: {{ $result['account']->method_version }}</p>
    @foreach ($result['account']->source_lineage ?? [] as $source)
        <p>Input: warehouse #{{ $source['exchange_version_id'] ?? 'Unavailable' }} version {{ $source['version_number'] ?? 'Unavailable' }} · Selection: {{ $source['selection_reason'] ?? 'Not recorded' }}</p>
    @endforeach
    @php $revenue = $result['fs_hf']; @endphp
    <h2>Financing revenues (FS × HF) — {{ $revenue['status'] }}</h2>
    <p>{{ $revenue['reason'] }} Revenue is not CHE; timing, reserves and accounting adjustments can differ.</p>
    @foreach ($revenue['findings'] as $finding)<p>{{ $finding }}</p>@endforeach
    @foreach ($revenue['inputs'] as $input)<p>Revenue version #{{ $input['exchange_version_id'] }} · {{ $input['coverage'] }} · {{ $input['selection_reason'] }} · {{ $input['accounting_basis'] }}</p>@endforeach
    @if ($revenue['total'] !== null)
        <table><thead><tr><th>Financing source (FS)</th>@foreach ($revenue['columns'] as $column)<th>{{ $column['code'] }} {{ $column['label'] }} ({{ $column['version'] }})</th>@endforeach<th>Revenue total</th></tr></thead><tbody>
             @foreach ($revenue['rows'] as $row)<tr><th>{{ $row['code'] }} {{ $row['label'] }} ({{ $row['version'] }})</th>@foreach ($revenue['columns'] as $key => $column)<td>{{ isset($row['cells'][$key]) ? $money->currency($row['cells'][$key]) : 'Unavailable' }}</td>@endforeach<td>{{ $money->currency($row['total']) }}</td></tr>@endforeach
             <tr><th>Revenue total</th>@foreach ($revenue['columns'] as $key => $column)<td>{{ $money->currency($revenue['column_totals'][$key]) }}</td>@endforeach<td>{{ $money->currency($revenue['total']) }}</td></tr>
        </tbody></table>
    @endif
    <p>Mapping lineage: {{ json_encode($result['account']->mapping_lineage ?? []) }}</p>
    <p>Limitations: {{ json_encode($result['account']->limitations ?? []) }}. Recorded expenditure may not represent national completeness.</p>
     <p>Recorded CHE: {{ $result['che'] === null ? 'Unavailable' : $money->currency($result['che']) }} · Capital (separate): {{ $result['capital'] === null ? 'Unavailable' : $money->currency($result['capital']) }} {{ $result['currency'] }}</p>
    @foreach (['hc' => 'HC', 'hf' => 'HF', 'hp' => 'HP'] as $key => $dimension)
        <h2>{{ $dimension }} — {{ $result[$key]['status'] }}</h2>
        <p>{{ $result[$key]['reason'] }}</p>
         @if ($result[$key]['unclassified'] !== null)<p>Unclassified {{ strtoupper($key) }} expenditure: {{ $money->currency($result[$key]['unclassified']) }} (not zero).</p>@endif
        <table><thead><tr><th>Code</th><th>Label</th><th>Version</th><th>Amount</th></tr></thead><tbody>
            @foreach ($result[$key]['rows'] as $row)
                 <tr><td>{{ $row['code'] }}</td><td>{{ $row['label'] }}</td><td>{{ $row['version'] }}</td><td>{{ $money->currency($row['amount']) }}</td></tr>
            @endforeach
        </tbody></table>
    @endforeach
    @foreach (['hf_hc' => ['function', 'HC'], 'hf_hp' => ['provider', 'HP']] as $crossKey => [$crossLabel, $crossDimension])
    @php $cross = $result[$crossKey]; @endphp
    <h2>Financing scheme by {{ $crossLabel }} (HF × {{ $crossDimension }}) — {{ $cross['status'] }}</h2>
    <p>{{ $cross['reason'] }}</p>
    @foreach ($cross['findings'] as $finding)<p>{{ $finding }}</p>@endforeach
     @if ($cross['unclassified'] !== null)<p>Unclassified joint expenditure: {{ $money->currency($cross['unclassified']) }} {{ $result['currency'] }}</p>@endif
    @if ($cross['total'] !== null)
         <p>Jointly classified total: {{ is_numeric($cross['total']) ? $money->currency($cross['total']) : 'Not calculable' }} {{ $result['currency'] }}. Row and column totals cover jointly classified evidence only. Unavailable cells are not zero.</p>
        <table><thead><tr><th>Financing scheme</th>@foreach ($cross['columns'] as $column)<th>{{ $column['code'] }} {{ $column['label'] }} ({{ $column['version'] }})</th>@endforeach<th>Total</th></tr></thead><tbody>
             @foreach ($cross['rows'] as $row)<tr><th>{{ $row['code'] }} {{ $row['label'] }} ({{ $row['version'] }})</th>@foreach ($cross['columns'] as $key => $column)<td>{{ isset($row['cells'][$key]) ? $money->currency($row['cells'][$key]) : 'Unavailable' }}</td>@endforeach<td>{{ is_numeric($row['total']) ? $money->currency($row['total']) : 'Unavailable' }}</td></tr>@endforeach
             <tr><th>Total</th>@foreach ($cross['columns'] as $key => $column)<td>{{ is_numeric($cross['column_totals'][$key]) ? $money->currency($cross['column_totals'][$key]) : 'Unavailable' }}</td>@endforeach<td>{{ is_numeric($cross['total']) ? $money->currency($cross['total']) : 'Unavailable' }}</td></tr>
        </tbody></table>
    @endif
        @if ($cross['details'] !== [])
            <h3>Current expenditure source details</h3>
            <p>Rows with an unclassified dimension or unavailable amount do not contribute to the cross-table. Account-row amounts may differ from source values where an allocation or evidence decision was applied.</p>
            @foreach ($cross['details'] as $detail)
                 <p>{{ $detail['code'] }} ({{ $detail['version'] }}) · {{ $detail['location'] }} · {{ is_numeric($detail['amount']) ? $money->currency($detail['amount']) : 'Amount unavailable' }} {{ $result['currency'] }} · {{ $detail['source'] }}</p>
            @endforeach
        @endif
    @endforeach
    @foreach ($result['account']->qualityFindings as $finding)<p>Finding: {{ $finding->message }}</p>@endforeach
</body>
</html>
