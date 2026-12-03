<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>NHA working report · {{ $report['period'] }}</title>
    <style>
        @page { size: A4; margin: 18mm; }
        body { font: 12px Arial, sans-serif; color: #182b36; line-height: 1.5; }
        h1 { font-size: 22px; margin: 8px 0; }
        h2 { font-size: 16px; margin: 26px 0 8px; }
        .status { font-size: 11px; font-weight: bold; text-transform: uppercase; color: #1c5f72; }
        .meta { color: #465c67; margin: 0 0 16px; }
        .note { border-top: 1px solid #c8d4d8; padding-top: 10px; }
        table { border-collapse: collapse; width: 100%; margin-top: 10px; }
        thead { display: table-header-group; }
        tr { break-inside: avoid; }
        th, td { padding: 7px 8px; border-bottom: 1px solid #c8d4d8; text-align: left; }
        th { background: #edf3f4; }
        .amount { text-align: right; white-space: nowrap; }
        tfoot th, tfoot td { font-weight: bold; }
    </style>
</head>
<body>
    <p class="status">Working report · not an approved statistical release</p>
    <h1>Health expenditure · {{ $report['period'] }}</h1>
    <p class="meta">{{ $report['geography'] }} · {{ $report['currency'] }} · HC {{ $report['hc_version'] }}@if ($report['hf_version']) · HF {{ $report['hf_version'] }}@endif</p>
    <p class="note">
        Source: {{ $report['dataset']->metadata['name'] ?? $report['dataset']->metadata['dataset_key'] ?? 'Warehouse dataset' }}
        · warehouse dataset #{{ $report['dataset']->id }} · version {{ $report['dataset']->version_number }}.
        Calculated from this exact admitted version.
    </p>

    <h2>Current expenditure by health-care function (HC)</h2>
    <table>
        <thead><tr><th scope="col">HC code</th><th scope="col">Function</th><th scope="col" class="amount">Amount ({{ $report['currency'] }})</th></tr></thead>
        <tbody>
            @foreach ($report['functions'] as $row)
                <tr><td>{{ $row['code'] }}</td><td>{{ $row['label'] }}</td><td class="amount">{{ $row['value'] }}</td></tr>
            @endforeach
        </tbody>
        <tfoot><tr><th colspan="2">Total current expenditure</th><td class="amount">{{ $report['current_total'] }}</td></tr></tfoot>
    </table>

    @if ($report['schemes'] !== null)
        <h2>Current expenditure by financing scheme (HF)</h2>
        <p class="meta">The same current expenditure by HF. Do not add HC and HF totals together.</p>
        <table>
            <thead><tr><th scope="col">HF code</th><th scope="col">Scheme</th><th scope="col" class="amount">Amount ({{ $report['currency'] }})</th></tr></thead>
            <tbody>
                @foreach ($report['schemes'] as $row)
                    <tr><td>{{ $row['code'] }}</td><td>{{ $row['label'] }}</td><td class="amount">{{ $row['value'] }}</td></tr>
                @endforeach
            </tbody>
            <tfoot><tr><th colspan="2">Total current expenditure</th><td class="amount">{{ $report['current_total'] }}</td></tr></tfoot>
        </table>
    @endif

    @if ($report['capital_total'] !== null)
        <h2>Capital expenditure</h2>
        <p>Reported separately; not included in current expenditure: <strong>{{ $report['capital_total'] }} {{ $report['currency'] }}</strong>.</p>
    @endif
</body>
</html>
