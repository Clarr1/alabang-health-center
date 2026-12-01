@props(['report', 'chartKey'])
@php
    $chart = $report['chart'];
    $hasData = collect($chart['datasets'])->sum(fn ($series) => array_sum($series['data'])) > 0;
@endphp
<article wire:key="chart-{{ $chartKey }}-{{ $report['revision'] }}" data-report-chart="{{ $chartKey }}" class="patient-card min-w-0" x-data="reportChart(@js($chart))">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="min-w-0"><h3 class="text-sm font-semibold">{{ $chart['title'] }}</h3><p class="mt-1 text-[11px] leading-relaxed text-muted">{{ $chart['subtitle'] }}</p></div>
        <a href="{{ route('reports.pdf', ['from' => $report['from'], 'to' => $report['to'], 'chart' => $chartKey]) }}" class="patient-button shrink-0 whitespace-nowrap bg-brand-blue px-3 py-2 text-[11px]" aria-label="Download {{ $chart['title'] }} report">Download PDF</a>
    </div>
    <div class="mt-5 grid items-start gap-3 sm:grid-cols-[1fr_1fr_auto]">
        <div class="min-w-0"><label for="chart-{{ $chartKey }}-from" class="patient-label">From date</label><input id="chart-{{ $chartKey }}-from" type="date" wire:model="chartFilters.{{ $chartKey }}.from" max="{{ now('Asia/Manila')->toDateString() }}" class="patient-input w-full"><x-input-error :messages="$errors->get('chartFilters.'.$chartKey.'.from')" class="mt-1" /></div>
        <div class="min-w-0"><label for="chart-{{ $chartKey }}-to" class="patient-label">To date</label><input id="chart-{{ $chartKey }}-to" type="date" wire:model="chartFilters.{{ $chartKey }}.to" max="{{ now('Asia/Manila')->toDateString() }}" class="patient-input w-full"><x-input-error :messages="$errors->get('chartFilters.'.$chartKey.'.to')" class="mt-1" /></div>
        <div class="sm:pt-2"><button type="button" wire:click="applyChartFilter('{{ $chartKey }}')" wire:loading.attr="disabled" class="patient-button h-11 w-full bg-brand-pink px-4 py-0 text-xs">Apply</button></div>
    </div>
    <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-[10px] text-muted"><p>Showing {{ $report['rangeLabel'] }}</p><button type="button" wire:click="resetChartFilter('{{ $chartKey }}')" wire:loading.attr="disabled" class="rounded underline decoration-line underline-offset-4 hover:text-ink">Use page dates</button></div>
    @if ($hasData)
        <div wire:ignore class="relative mt-5 h-64 sm:h-72"><canvas x-ref="canvas" role="img" aria-label="{{ $chart['title'] }}. Exact values are available below."></canvas></div>
        <p x-cloak x-show="failed" role="status" class="mt-3 text-xs text-muted">The chart could not load. View the exact values below.</p>
    @else
        <p class="mt-5 flex min-h-32 items-center justify-center rounded-lg bg-[#f6f7fa] p-4 text-center text-xs text-muted">No records in this date range.</p>
    @endif
    <details class="mt-4 text-xs"><summary class="cursor-pointer text-muted">View exact values</summary><div class="mt-3 max-h-64 overflow-auto"><table class="w-full text-left text-[11px]"><thead><tr><th scope="col" class="py-2 pr-3 font-medium">Category / date</th>@foreach ($chart['datasets'] as $series)<th scope="col" class="py-2 pr-3 font-medium">{{ $series['label'] }}</th>@endforeach</tr></thead><tbody class="divide-y divide-line">@forelse ($chart['labels'] as $index => $label)<tr><th scope="row" class="break-words py-2 pr-3 font-normal">{{ $label }}</th>@foreach ($chart['datasets'] as $series)<td class="py-2 pr-3">{{ number_format($series['data'][$index]) }}</td>@endforeach</tr>@empty<tr><td class="py-3 text-muted" colspan="{{ count($chart['datasets']) + 1 }}">No recorded values.</td></tr>@endforelse</tbody></table></div></details>
</article>
