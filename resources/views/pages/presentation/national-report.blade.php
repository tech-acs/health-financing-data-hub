<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ ($preview ?? false) ? 'Preview: ' : '' }}National Health Financing Report {{ $release->version }}</title><style>body{font-family:Arial,sans-serif;color:#172033;line-height:1.45;margin:36px}h1,h2{color:#102a43}table{border-collapse:collapse;width:100%;margin:12px 0 28px;page-break-inside:auto}thead{display:table-header-group}tr{page-break-inside:avoid}th,td{border:1px solid #cbd5e1;padding:7px;text-align:left}th{background:#eef2f7}.metadata{display:grid;grid-template-columns:repeat(3,1fr);gap:12px}.metadata div{border:1px solid #cbd5e1;padding:10px}.preview{border:2px solid #b45309;padding:10px;background:#fffbeb;font-weight:bold}.annex{page-break-before:always}</style></head>
<body>
<header><h1>National Health Financing Report</h1>@if ($preview ?? false)<p class="preview">PREVIEW ONLY: this report has not been published.</p>@endif<p>Release {{ $release->version }} · Template {{ $template->version }} · Generated {{ now()->toDateTimeString() }}</p></header>
<main>
@foreach ($template->chapters as $chapter)
<section><h2>{{ $chapter['title'] }}</h2>
@foreach ($chapter['blocks'] ?? [] as $block)
    @if (($block['type'] ?? null) === 'narrative')
        <p>{{ $block['content'] ?? '' }}</p>
    @elseif (($block['query'] ?? null) === 'dashboard.kpi')
        <p>The released KPI is <strong>{{ $dashboard->kpi['value'] }} {{ $dashboard->kpi['unit'] }}</strong>. Quality: {{ $dashboard->kpi['quality'] }}. Target: {{ $dashboard->kpi['target'] ?? 'Not configured' }}. Status: {{ $dashboard->kpi['status'] }}.</p>
        <table><caption>Released KPI</caption><thead><tr><th scope="col">Code</th><th scope="col">Definition</th><th scope="col">Value</th><th scope="col">Unit</th><th scope="col">Quality</th></tr></thead><tbody><tr><td>{{ $dashboard->kpi['code'] }}</td><td>{{ $dashboard->kpi['title'] }}</td><td>{{ $dashboard->kpi['value'] }}</td><td>{{ $dashboard->kpi['unit'] }}</td><td>{{ $dashboard->kpi['quality'] }}</td></tr></tbody></table>
    @endif
@endforeach
</section>
@endforeach
@foreach ($annexes as $annex)
    @php($grid = $annex['grid'])
    <section class="annex"><h2>{{ $grid->matrix }}: {{ $grid->rowLabel }} by {{ $grid->columnLabel }}</h2><p>{{ $annex['configuration']['notes'] ?? '' }}</p><div class="metadata"><div><strong>Period</strong><br>{{ $grid->package?->reference_period ?? 'Not stated' }}</div><div><strong>Geography</strong><br>{{ $grid->package?->scope['geography'] ?? 'National' }}</div><div><strong>Valuation</strong><br>{{ $grid->valuation }} ({{ $grid->package?->accountingRound?->reporting_currency ?? 'Not stated' }})</div><div><strong>Release</strong><br>{{ $grid->package?->version ?? 'Not stated' }}</div><div><strong>Balance status</strong><br>{{ $grid->package?->quality_assessment['status'] ?? 'Not assessed' }}</div><div><strong>Limitations</strong><br>{{ json_encode($grid->package?->limitations ?? []) }}</div></div>
    @if (! $grid->available)<p>Unavailable: {{ $grid->reason }}</p>@else<table><caption>{{ $grid->matrix }} matrix</caption><thead><tr><th scope="col">{{ $grid->rowLabel }}</th><th scope="col">{{ $grid->columnLabel }}</th><th scope="col">Value</th><th scope="col">Coverage</th></tr></thead><tbody>@foreach ($grid->cells as $rowCode => $cells)@if (($grid->rows[array_search($rowCode, array_column($grid->rows, 'code'), true)]['level'] ?? 1) <= $annex['configuration']['hierarchy_depth'])@foreach ($cells as $columnCode => $cell)@if (substr_count($columnCode, '.') + 1 <= $annex['configuration']['hierarchy_depth'])<tr><th scope="row">{{ collect($grid->rows)->firstWhere('code', $rowCode)['label'] ?? $rowCode }}</th><td>{{ $grid->columnLabels[$columnCode] ?? $columnCode }}</td><td>{{ $cell['value'] ?? 'Unavailable' }}</td><td>{{ $cell['coverage'] ?? 'Unavailable' }}</td></tr>@endif @endforeach @endif @endforeach</tbody></table>@if ($grid->unavailableReasons !== [])<p>Unavailable breakdowns: {{ implode(' ', $grid->unavailableReasons) }}</p>@endif @endif</section>
@endforeach
<section><h2>Release context</h2><div class="metadata"><div><strong>Reference periods</strong><br>{{ implode(', ', $release->reference_periods ?? []) }}</div><div><strong>Scope</strong><br>{{ $release->scope['geography'] ?? 'National' }}</div><div><strong>Balance verification</strong><br>{{ $release->quality_assessment['status'] ?? 'Not assessed' }}</div></div><p>Limitations: {{ json_encode($release->limitations ?? []) }}</p></section>
</main></body></html>
