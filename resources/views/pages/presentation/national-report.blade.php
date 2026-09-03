<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ ($preview ?? false) ? 'Preview: ' : '' }}National Health Financing Report {{ $release->version }}</title><style>body{font-family:Arial,sans-serif;color:#172033;line-height:1.45;margin:36px}h1,h2{color:#102a43}table{border-collapse:collapse;width:100%;margin:12px 0 28px}th,td{border:1px solid #cbd5e1;padding:7px;text-align:left}th{background:#eef2f7}.metadata{display:grid;grid-template-columns:repeat(3,1fr);gap:12px}.metadata div{border:1px solid #cbd5e1;padding:10px}.preview{border:2px solid #b45309;padding:10px;background:#fffbeb;font-weight:bold}</style></head>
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
    @elseif (($block['query'] ?? null) === 'matrix.hc_hp')
        <table><caption>HC by HP expenditure matrix</caption><thead><tr><th scope="col">HC</th><th scope="col">HP</th><th scope="col">Value</th><th scope="col">Coverage</th></tr></thead><tbody>@foreach ($matrix->cells as $hc => $hps)@foreach ($hps as $hp => $cell)<tr><th scope="row">{{ $hc }}</th><td>{{ $hp }}</td><td>{{ $cell['value'] ?? 'Unavailable' }}</td><td>{{ $cell['coverage'] ?? 'Unavailable' }}</td></tr>@endforeach @endforeach</tbody></table>
    @endif
@endforeach
</section>
@endforeach
<section><h2>Release context</h2><div class="metadata"><div><strong>Reference periods</strong><br>{{ implode(', ', $release->reference_periods ?? []) }}</div><div><strong>Scope</strong><br>{{ $release->scope['geography'] ?? 'National' }}</div><div><strong>Balance verification</strong><br>{{ $release->quality_assessment['status'] ?? 'Not assessed' }}</div></div><p>Limitations: {{ json_encode($release->limitations ?? []) }}</p></section>
</main></body></html>
