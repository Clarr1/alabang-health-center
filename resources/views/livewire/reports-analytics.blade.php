<div class="relative mx-auto max-w-[1440px] space-y-5 px-4 py-7 text-ink sm:px-7 lg:px-8">
    @php
        $report = $this->report;
        $chartReports = $this->chartReports;
        $export = ['from' => $appliedFrom, 'to' => $appliedTo];
    @endphp
    <img src="{{ asset('images/barangay-alabang.png') }}" alt="" aria-hidden="true" class="pointer-events-none absolute right-4 top-5 w-[440px] max-w-[70%] rounded-full opacity-[0.035]">
    <header class="relative flex flex-wrap items-start justify-between gap-4">
        <div><h1 class="text-2xl font-semibold tracking-tight sm:text-[28px]">Reports &amp; analytics</h1><p class="mt-2 text-xs text-muted">Alabang Health Center &middot; Aggregated patient, care, and surveillance statistics.</p></div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('reports.print', $export) }}" target="_blank" rel="noopener" class="patient-button bg-white text-xs"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M6 9V3h12v6M6 18H3V9h18v9h-3M6 14h12v7H6z"/></svg>Print</a>
            <a href="{{ route('reports.pdf', $export) }}" class="patient-button bg-brand-blue text-xs"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M12 3v12m-4-4 4 4 4-4M4 16v5h16v-5"/></svg>Download PDF</a>
        </div>
    </header>
    <section class="patient-card relative flex flex-wrap items-center justify-between gap-3 !p-4">
        <div><h2 class="text-xs font-semibold">48-hour syndromic early warning</h2><p class="mt-1 text-[11px] text-muted">Review saved detection checks and investigate unusual symptom patterns.</p></div>
        <a href="{{ route('surveillance.index') }}" wire:navigate class="patient-button bg-brand-blue px-3 py-2 text-xs">Open early warning &rarr;</a>
    </section>
    <form wire:submit="generate" class="patient-card relative grid items-end gap-4 sm:grid-cols-2 xl:grid-cols-[1fr_1fr_1fr_auto]">
        <div><label for="report-period" class="patient-label">Date range</label><select id="report-period" wire:model.live="period" class="patient-input w-full"><option value="today">Today</option><option value="week">This week</option><option value="month">This month</option><option value="year">This year</option><option value="custom">Custom date range</option></select><x-input-error :messages="$errors->get('period')" class="mt-1" /></div>
        <div><label for="report-from" class="patient-label">From date</label><input id="report-from" type="date" wire:model="from" max="{{ now('Asia/Manila')->toDateString() }}" @disabled($period !== 'custom') class="patient-input w-full disabled:bg-[#f6f7fa]"><x-input-error :messages="$errors->get('from')" class="mt-1" /></div>
        <div><label for="report-to" class="patient-label">To date</label><input id="report-to" type="date" wire:model="to" max="{{ now('Asia/Manila')->toDateString() }}" @disabled($period !== 'custom') class="patient-input w-full disabled:bg-[#f6f7fa]"><x-input-error :messages="$errors->get('to')" class="mt-1" /></div>
        <button type="submit" wire:loading.attr="disabled" class="patient-button bg-brand-pink text-xs"><span wire:loading.remove wire:target="generate,updatedPeriod">Generate report</span><span wire:loading wire:target="generate,updatedPeriod">Generating...</span></button>
    </form>
    <p class="relative text-[11px] text-muted">Page dates apply to the summary and reset all charts. Each chart can also use its own date range and download.</p>
    <div wire:key="report-output-{{ $revision }}" class="relative space-y-5" wire:loading.class="opacity-60">
        <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-muted"><p>Reporting period <strong class="font-semibold text-ink">{{ $report['rangeLabel'] }}</strong></p><p>All-time registered patients <strong class="text-ink">{{ number_format($report['allPatients']) }}</strong></p></div>
        <section aria-label="Report summary" class="grid grid-cols-2 gap-3 xl:grid-cols-4">
            @foreach ($report['summary'] as $label => $value)
                <article class="min-w-0 rounded-xl border border-line bg-white p-4 sm:p-5"><h2 class="text-[11px] text-muted">{{ $label }}</h2><p class="mt-2 text-2xl font-semibold tracking-tight">{{ number_format($value) }}</p><p class="mt-2 text-[10px] text-muted">Selected reporting period</p></article>
            @endforeach
        </section>
        <div class="grid items-start gap-5 xl:grid-cols-2">
            <x-report-chart chart-key="diagnoses" :report="$chartReports['diagnoses']" />
            <x-report-chart chart-key="activity" :report="$chartReports['activity']" />
        </div>
        <section aria-labelledby="report-demographics" class="space-y-4">
            <h2 id="report-demographics" class="text-base font-semibold">Patient statistics</h2>
            <div class="grid items-start gap-5 lg:grid-cols-2"><x-report-chart chart-key="age" :report="$chartReports['age']" /><x-report-chart chart-key="sex" :report="$chartReports['sex']" /></div>
            <x-report-chart chart-key="registrations" :report="$chartReports['registrations']" />
        </section>
        <section aria-labelledby="report-medical" class="space-y-4">
            <h2 id="report-medical" class="text-base font-semibold">Medical statistics</h2>
            <div class="grid items-start gap-5 xl:grid-cols-2">
                <x-report-chart chart-key="symptoms" :report="$chartReports['symptoms']" />
                <article class="patient-card min-w-0"><h3 class="text-sm font-semibold">Most common chief complaints</h3><p class="mt-1 text-[11px] text-muted">Top 10 exact recorded wordings; one per general check-up.</p><dl class="mt-4 divide-y divide-line">@forelse ($report['complaints'] as $complaint => $count)<div class="flex items-start justify-between gap-4 py-3 text-xs"><dt class="min-w-0 break-words">{{ $complaint }}</dt><dd class="shrink-0 rounded bg-[#fff2f7] px-2 py-1 font-semibold text-[#a33864]">{{ number_format($count) }}</dd></div>@empty<p class="rounded-lg bg-[#f6f7fa] p-4 text-xs text-muted">No recorded complaints in this date range.</p>@endforelse</dl></article>
            </div>
        </section>
        <section aria-labelledby="report-surveillance" class="space-y-4">
            <h2 id="report-surveillance" class="text-base font-semibold">Syndromic surveillance</h2>
            <div class="grid items-start gap-5 xl:grid-cols-2"><x-report-chart chart-key="syndromes" :report="$chartReports['syndromes']" /><x-report-chart chart-key="cases" :report="$chartReports['cases']" /></div>
            <article class="patient-card min-w-0"><div class="flex flex-wrap items-center justify-between gap-3"><div><h3 class="text-sm font-semibold">Historical surveillance checks</h3><p class="mt-1 text-[11px] text-muted">Latest 10 checks with window end in range. Overlapping snapshots are not additive.</p></div><a href="{{ route('surveillance.history') }}" wire:navigate class="text-xs font-medium text-[#a33864]">View surveillance history &rarr;</a></div>
                <div class="mt-4 overflow-x-auto"><table class="w-full min-w-[560px] text-left text-xs"><thead class="bg-[#f6f7fa]"><tr>@foreach (['Window end (PHT)', 'Source', 'Status', 'Categories checked', 'Eligible cases (snapshot)'] as $heading)<th scope="col" class="px-3 py-3 font-medium">{{ $heading }}</th>@endforeach</tr></thead><tbody class="divide-y divide-line">@forelse ($report['history'] as $run)<tr><td class="px-3 py-3">{{ $run['date'] }}</td><td class="px-3 py-3">{{ $run['source'] }}</td><td class="px-3 py-3">{{ $run['status'] }}</td><td class="px-3 py-3">{{ $run['categories'] }}</td><td class="px-3 py-3">{{ $run['eligible'] }}</td></tr>@empty<tr><td colspan="5" class="p-5 text-center text-muted">No surveillance checks in this date range.</td></tr>@endforelse</tbody></table></div>
            </article>
        </section>
        <div class="grid items-start gap-5 lg:grid-cols-3">
            @foreach (['Visit status' => $report['stages'], 'Alert status' => $report['alertStatuses']] as $title => $counts)
                <section class="patient-card min-w-0"><h2 class="text-sm font-semibold">{{ $title }}</h2><p class="mt-1 text-[11px] text-muted">Current status of records in the reporting period.</p><dl class="mt-4 divide-y divide-line">@forelse ($counts as $label => $value)<div class="flex justify-between gap-3 py-2 text-xs"><dt>{{ match ($label) { 'Ready for Consultation' => 'Waiting for Assigned Service', 'In Consultation' => 'In Service', default => $label } }}</dt><dd class="font-semibold">{{ number_format($value) }}</dd></div>@empty<p class="text-xs text-muted">No records in this date range.</p>@endforelse</dl></section>
            @endforeach
            <section class="patient-card min-w-0"><h2 class="text-sm font-semibold">Report output</h2><p class="mt-3 text-xs leading-relaxed">Generated {{ $report['generatedAt'] }} by {{ auth()->user()->name }}.</p><p class="mt-3 text-[11px] leading-relaxed text-muted">PDF and print include the selected dates, statistics, charts, exact-value tables, and counting rules.</p><a href="{{ route('reports.pdf', $export) }}" class="patient-button mt-4 bg-brand-blue px-3 py-2 text-xs">Download PDF</a></section>
        </div>
        <details class="patient-card"><summary class="cursor-pointer text-sm font-semibold">How these statistics are counted</summary><ul class="mt-4 list-disc space-y-3 pl-4 text-xs leading-relaxed text-muted">@foreach ($report['notes'] as $note)<li>{{ $note }}</li>@endforeach</ul></details>
    </div>
</div>
