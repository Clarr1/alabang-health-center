<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $report['title'] ?? 'Reports & Analytics' }} | Alabang Health Center</title>
    <style>
        @page { margin: 35px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #293952; line-height: 1.5; }
        h1 { font-size: 22px; margin: 0 0 5px; } h2 { font-size: 14px; margin: 22px 0 6px; page-break-after: avoid; }
        .muted { color: #64748b; } .heading { border-bottom: 2px solid #f4a5c4; padding-bottom: 14px; }
        table { width: 100%; border-collapse: collapse; margin: 8px 0 15px; table-layout: fixed; }
        th, td { text-align: left; padding: 7px; border-bottom: 1px solid #e2e8f0; word-wrap: break-word; }
        th { background: #f6f7fa; font-weight: bold; } thead { display: table-header-group; } tr { page-break-inside: avoid; }
        .toolbar { margin: 20px 0; } .toolbar button, .toolbar a { padding: 10px 15px; border: 1px solid #dfe4ec; border-radius: 6px; background: #f9b1cf; color: #293952; text-decoration: none; cursor: pointer; }
        li { margin-bottom: 7px; } .notice { background: #fff8e9; padding: 10px; } .keep-together { page-break-inside: avoid; }
        .chart-heading { page-break-inside: avoid; } .chart-image { display: block; width: 100%; height: auto; margin: 10px 0; }
        @media screen { body { max-width: 900px; margin: 30px auto; padding: 0 20px; } }
        @media print { .toolbar { display: none; } body { margin: 0; } }
    </style>
</head>
<body>
    @unless ($pdf)<div class="toolbar"><button type="button" onclick="window.print()">Print report</button> <a href="{{ route('reports.index') }}">Back to reports</a> <a href="{{ route('reports.pdf', ['from' => $report['from'], 'to' => $report['to'], 'chart' => $report['individualChart'] ?? null]) }}">Download PDF</a></div>@endunless
    <header class="heading"><p class="muted">ALABANG HEALTH CENTER &middot; MUNTINLUPA CITY</p><h1>{{ $report['title'] ?? 'Reports & Analytics' }}</h1><p>Reporting period: <strong>{{ $report['rangeLabel'] }}</strong></p><p class="muted">Generated {{ $report['generatedAt'] }} by {{ auth()->user()->name }}.</p></header>
    @unless (isset($report['individualChart']))
    <h2>Health center summary</h2>
    <table><thead><tr><th>Metric</th><th>Selected reporting period</th></tr></thead><tbody>@foreach ($report['summary'] as $label => $count)<tr><td>{{ $label }}</td><td>{{ number_format($count) }}</td></tr>@endforeach<tr><td>All-time registered patients (lifetime)</td><td>{{ number_format($report['allPatients']) }}</td></tr></tbody></table>
    @endunless
    @foreach ($report['charts'] as $chart)
        <div @class(['keep-together' => count($chart['labels']) <= 10])>
        <div class="chart-heading">
        <h2>{{ $chart['title'] }}</h2><p class="muted">{{ $chart['subtitle'] }}</p>
        <img class="chart-image" src="{{ app(\App\Services\ReportChartImage::class)->dataUri($chart) }}" alt="{{ $chart['title'] }}. Exact values appear in the table below." width="1000" height="420">
        </div>
        <table><thead><tr><th>Category / date</th>@foreach ($chart['datasets'] as $series)<th>{{ $series['label'] }}</th>@endforeach</tr></thead><tbody>@forelse ($chart['labels'] as $index => $label)<tr><td>{{ $label }}</td>@foreach ($chart['datasets'] as $series)<td>{{ number_format($series['data'][$index]) }}</td>@endforeach</tr>@empty<tr><td colspan="{{ count($chart['datasets']) + 1 }}">No records in this date range.</td></tr>@endforelse</tbody></table>
        </div>
    @endforeach
    @unless (isset($report['individualChart']))
    @foreach (['Common chief complaints (top 10 exact wordings)' => $report['complaints'], 'Current visit status' => $report['stages'], 'Current alert status' => $report['alertStatuses']] as $title => $counts)
        <div class="keep-together">
        <h2>{{ $title }}</h2><table><thead><tr><th>Recorded value</th><th>Count</th></tr></thead><tbody>@forelse ($counts as $label => $count)<tr><td>{{ $label }}</td><td>{{ number_format($count) }}</td></tr>@empty<tr><td colspan="2">No records in this date range.</td></tr>@endforelse</tbody></table>
        </div>
    @endforeach
    <div class="keep-together">
    <h2>Historical surveillance checks</h2><p class="muted">Latest 10 checks by monitoring-window end. Eligible cases are individual snapshots, not additive totals.</p>
    <table><thead><tr><th>Window end (PHT)</th><th>Source / status</th><th>Categories checked</th><th>Eligible cases</th></tr></thead><tbody>@forelse ($report['history'] as $run)<tr><td>{{ $run['date'] }}</td><td>{{ $run['source'] }} / {{ $run['status'] }}</td><td>{{ $run['categories'] }}</td><td>{{ $run['eligible'] }}</td></tr>@empty<tr><td colspan="4">No surveillance checks in this date range.</td></tr>@endforelse</tbody></table>
    </div>
    @endunless
    <div class="keep-together">
    <h2>Counting rules and scope</h2><ul>@foreach ($report['notes'] as $note)<li>{{ $note }}</li>@endforeach</ul>
    @if (! isset($report['individualChart']) || in_array($report['individualChart'], ['syndromes', 'cases'], true))<p class="notice">Syndromic matches and alerts do not confirm a disease or outbreak. Review clinical records and follow the health center's investigation process.</p>@endif
    </div>
</body>
</html>
