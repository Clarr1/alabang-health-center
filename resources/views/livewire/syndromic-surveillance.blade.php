<div @class(['mx-auto max-w-screen-2xl space-y-6 px-4 py-7 sm:px-7 lg:px-8', 'surveillance-overview' => $section === 'overview']) wire:poll.60s x-on:surveillance-alert-opened.window="$nextTick(() => document.getElementById('alert-investigation')?.focus())">
    @if ($isTestMode)
        <div role="status" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"><strong>SEW TEST MODE</strong><p class="mt-1">Counts and trends include only explicitly marked test encounters with Alabang residence. Clinical encounters are excluded. Test alerts cannot be emailed to the City Health Office.</p></div>
    @endif
    @if ($section === 'investigation' && ($selected?->result?->run?->settings['test_mode'] ?? false))
        <p class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">TEST DATA: This investigation belongs to a saved test-mode detection.</p>
    @endif
    @unless ($section === 'investigation')
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div><p class="text-xs font-semibold uppercase tracking-wide text-muted">Syndromic Surveillance</p><h1 class="mt-2 text-2xl font-semibold">{{ match ($section) { 'alerts' => 'Surveillance Alerts', 'history' => 'Surveillance History', default => 'Overview' } }}</h1><p class="mt-2 text-sm text-muted">Barangay Alabang, Muntinlupa City · All displayed times Asia/Manila</p></div>
        <div class="flex flex-wrap gap-2">
            @can('surveillance-manage')<button type="button" wire:click="detect" wire:confirm="Check eligible patient records from the last 48 hours? Results and internal alerts will be saved. For a simulated preview, use Detection Settings." wire:loading.attr="disabled" @class(['patient-button', 'border-transparent bg-brand-pink text-xs' => $section === 'overview', 'bg-brand-blue' => $section !== 'overview'])>Check for case increases</button>@endcan
        </div>
    </div>
    <x-surveillance-nav :active="match ($section) { 'alerts' => 'surveillance.alerts', 'history' => 'surveillance.history', default => 'surveillance.index' }" />
    @if ($section === 'overview')
        <p class="flex items-start gap-2 text-xs leading-relaxed text-muted"><span class="shrink-0 rounded bg-white px-2 py-0.5 font-semibold">Development</span><span>Unusual patterns require healthcare review. Signals do not confirm a disease or outbreak. Alerts remain internal.</span></p>
    @else
        <p class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">Development surveillance · Signals identify unusual syndrome patterns requiring healthcare personnel review. They do not confirm a disease or an outbreak. Alerts remain inside this application.</p>
    @endif
    @if (session('surveillance-status'))<p role="status" class="patient-card text-sm">{{ session('surveillance-status') }}</p>@endif
    @if ($hasPendingConsultations)
        <div role="status" class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-amber-200 bg-[#fffaed] px-5 py-5 text-xs text-[#9b681c]">
            <div class="flex min-w-0 flex-1 items-start gap-3">
                <svg class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path stroke-linejoin="round" d="m12 3 10 18H2L12 3Z"/><path stroke-linecap="round" d="M12 9v5m0 3h.01"/></svg>
                <div><p class="font-semibold">New completed general check-ups are awaiting a detection check.</p><p class="mt-2 text-[11px] leading-relaxed">Displayed case counts reflect the last saved check. A new check will include eligible visits with verified Alabang residence; repeat visits in the same illness episode count once.</p>
                @cannot('surveillance-manage')<p class="mt-2">Ask an administrator to refresh case counts, or wait for the next scheduled check.</p>@endcannot</div>
            </div>
            @can('surveillance-manage')
                <button type="button" wire:click="detect" wire:loading.attr="disabled" class="patient-button shrink-0 border-amber-200 bg-white text-xs"><svg class="h-3.5 w-3.5" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path stroke-linecap="round" stroke-linejoin="round" d="M20 7v5h-5m5-1a8 8 0 1 0-2 7M20 7l-3-3"/></svg>Refresh case counts</button>
            @endcan
        </div>
    @endif
    @if ($errors->any())<div role="alert" class="rounded-lg bg-red-50 p-4 text-sm text-red-700"><ul class="list-inside list-disc">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <p wire:loading.delay role="status" class="text-xs text-muted" wire:target="gotoPage,nextPage,previousPage,syndromeFilter,statusFilter,observationType,from,to,detect,clearFilters,openAlert,closeAlert,saveReview">Updating surveillance information…</p>

    @if ($section !== 'overview')
    <section class="patient-card">
        <h2 class="font-semibold">Filter recorded results and alerts</h2><p class="mt-1 text-xs text-muted">Dates filter monitoring-window end dates and alert detection dates. Counts always use the saved rolling window.</p>
        <div class="mt-4 grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <div><label for="syndrome-filter" class="patient-label">Syndrome</label><select id="syndrome-filter" wire:model.live="syndromeFilter" class="patient-input w-full"><option value="">All syndromes</option>@foreach ($categories as $category)<option value="{{ $category->id }}">{{ $category->name }}</option>@endforeach</select></div>
            @if ($section === 'alerts')<div><label for="alert-status" class="patient-label">Alert status</label><select id="alert-status" wire:model.live="statusFilter" class="patient-input w-full"><option value="">All statuses</option>@foreach (\App\Models\SurveillanceAlert::STATUSES as $status)<option>{{ $status }}</option>@endforeach</select></div>@endif
            @if ($section === 'history')<div><label for="observation-type" class="patient-label">Observation type</label><select id="observation-type" wire:model.live="observationType" class="patient-input w-full"><option value="">All observations</option><option value="ordinary">Ordinary detections</option><option value="replay">Historical replays</option></select></div>@endif
            <div><label for="surveillance-from" class="patient-label">From date</label><input id="surveillance-from" type="date" wire:model.live="from" class="patient-input w-full"></div>
            <div><label for="surveillance-to" class="patient-label">To date</label><input id="surveillance-to" type="date" wire:model.live="to" class="patient-input w-full"></div>
            <button type="button" wire:click="clearFilters" class="patient-button">Clear filters</button>
        </div>
    </section>
    @endif
    @if ($section === 'overview')
        <section class="patient-card space-y-3" aria-label="Detection freshness">
            <div class="flex flex-wrap items-center justify-between gap-3"><h2 class="text-sm font-semibold">Detection freshness</h2><span class="rounded-full bg-sky-50 px-3 py-1 text-xs font-medium text-sky-800">{{ $detectionStatus }}</span></div>
            <dl class="grid gap-4 text-xs sm:grid-cols-2 lg:grid-cols-4">
                <div><dt class="text-muted">Last successful detection</dt><dd class="mt-1">{{ $successfulDetection?->finished_at?->setTimezone('Asia/Manila')->format('d M Y, H:i') ?? 'No successful detection yet' }} @if ($successfulDetection)PHT @endif</dd></div>
                <div><dt class="text-muted">Current saved monitoring window</dt><dd class="mt-1">@if ($successfulDetection){{ $successfulDetection->window_start->setTimezone('Asia/Manila')->format('d M Y, H:i') }} to {{ $successfulDetection->window_end->setTimezone('Asia/Manila')->format('d M Y, H:i') }} PHT @else Not available @endif</dd></div>
                <div><dt class="text-muted">Configured detection interval</dt><dd class="mt-1">Every {{ $detectionFrequency }} minutes</dd></div>
                <div><dt class="text-muted">Next expected detection</dt><dd class="mt-1">{{ $nextDetection?->setTimezone('Asia/Manila')->format('d M Y, H:i') ?? 'At the next scheduler check' }} @if ($nextDetection)PHT @endif</dd></div>
            </dl>
            <p class="text-xs text-muted">This page refreshes saved information every minute. Recalculation runs independently through Laravel Scheduler. Expected times assume the scheduler is active.</p>
            @if ($isDetectionOverdue)<p role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">Surveillance detection is overdue. Displayed counts may be stale. Check the scheduler and detection history.</p>@endif
        </section>
        @include('livewire.syndromic-surveillance-overview')
    @endif
    @if ($section === 'history')
    <section class="patient-card space-y-4" aria-label="Saved surveillance observations">
        <div><h2 class="text-lg font-semibold">Saved observations</h2><p class="mt-2 text-sm text-muted">Every saved result is available here, including unchanged observations. Newest monitoring windows appear first. Historical replays were calculated later for an earlier window; they are not observations recorded at that time. Unavailable expected values remain unavailable.</p></div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-blush"><tr><th class="p-3">Window (PHT)</th><th class="p-3">Syndrome</th><th class="p-3">Observed</th><th class="p-3">Expected</th><th class="p-3">Outcome</th><th class="p-3">Observation type / source</th><th class="p-3">Recorded at (PHT)</th></tr></thead>
                <tbody class="divide-y divide-line">
                    @forelse ($observations as $observation)
                        <tr wire:key="surveillance-observation-{{ $observation->id }}">
                            <td class="p-3">{{ $observation->run->window_start->setTimezone('Asia/Manila')->format('d M Y H:i:s') }} to {{ $observation->run->window_end->setTimezone('Asia/Manila')->format('d M Y H:i:s') }}</td>
                            <td class="p-3">{{ $observation->syndrome_name }}</td>
                            <td class="p-3">{{ $observation->observed }}</td>
                            <td class="p-3">{{ $observation->expected !== null ? number_format($observation->expected, 2) : 'Not available' }}</td>
                            <td class="p-3"><x-surveillance-outcome :outcome="$observation->outcome" :threshold-reached="$observation->calculation['threshold_reached'] ?? false" /></td>
                            <td class="p-3">{{ $observation->run->is_replay ? 'Historical replay' : 'Ordinary detection' }}<span class="mt-1 block text-muted">{{ ucfirst($observation->run->source) }} / Run #{{ $observation->run->id }} / Result #{{ $observation->id }}</span></td>
                            <td class="p-3">{{ $observation->created_at->setTimezone('Asia/Manila')->format('d M Y H:i:s') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="p-3 text-muted">No saved observations match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $observations->links() }}
    </section>
    <section class="patient-card space-y-4">
        <h2 class="text-lg font-semibold">Current and expected case trends</h2><p class="text-sm text-muted">Blue: current cases · Dashed gray: expected cases · Pink: alert · Amber: watch or below-minimum signal. Each point is a saved change; consecutive unchanged results are omitted. Points are spaced by changes, not elapsed time. Charts show up to 120 saved changes across the selected syndromes. All observations, including unchanged results, remain in Saved observations above. Rolling windows overlap; counts should not be added together.</p>
        <div class="grid gap-5 lg:grid-cols-2">
            @forelse ($trends as $categoryId => $points)
                @php
                    $series = $points->values();
                    $name = $series->last()->syndrome_name;
                    $historyChart = [
                        'trend' => [
                            'labels' => $series->map(fn ($point) => $point->run->window_end->setTimezone('Asia/Manila')->format('d M Y H:i').' / '.($point->run->is_replay ? 'Replay' : ucfirst($point->run->source)))->all(),
                            'observed' => $series->pluck('observed')->all(),
                            'expected' => $series->pluck('expected')->all(),
                            'outcomes' => $series->pluck('outcome')->all(),
                        ],
                        'comparison' => ['labels' => []],
                    ];
                @endphp
                <figure class="min-w-0 rounded-lg border border-line p-4" wire:key="history-chart-{{ hash('sha256', $categoryId.json_encode($historyChart)) }}" x-data="surveillanceCharts(@js($historyChart))">
                    <figcaption class="text-sm font-semibold">{{ $name }}</figcaption>
                    <div class="relative mt-3 h-72 w-full sm:h-80" wire:ignore><canvas x-ref="trend" role="img" aria-label="{{ $name }} current versus expected cases">Exact values appear in the chart data table below.</canvas></div>
                    <p x-show="loading" role="status" class="text-xs text-muted">Loading chart...</p>
                    <p x-show="failed" x-cloak role="alert" class="mt-3 text-sm text-amber-800">Chart could not be loaded. Exact saved values are available below.</p>
                    <details wire:ignore.self class="text-xs"><summary class="cursor-pointer">View exact chart values</summary><div class="overflow-x-auto"><table class="mt-2 w-full text-left"><thead><tr><th class="p-2">Window end</th><th class="p-2">Current cases</th><th class="p-2">Expected cases</th><th class="p-2">Result</th></tr></thead><tbody>@foreach ($series as $point)<tr><td class="p-2">{{ $point->run->window_end->setTimezone('Asia/Manila')->format('d M Y H:i') }}</td><td class="p-2">{{ $point->observed }}</td><td class="p-2">{{ $point->expected !== null ? number_format($point->expected, 2) : 'Not enough data' }}</td><td class="p-2"><x-surveillance-outcome :outcome="$point->outcome" :threshold-reached="$point->calculation['threshold_reached'] ?? false" /></td></tr>@endforeach</tbody></table></div></details>
                </figure>
            @empty<p class="text-sm text-muted">No recorded syndrome trends available.</p>@endforelse
        </div>
    </section>
    @endif
    @if ($section === 'alerts')
    <section class="patient-card space-y-4">
        <h2 class="text-lg font-semibold">Internal surveillance alerts</h2>
        <div class="overflow-x-auto"><table class="w-full text-left text-sm"><thead class="bg-blush"><tr><th class="p-3">Reference / syndrome</th><th class="p-3">Original / expected cases and latest monitoring</th><th class="p-3">Detected</th><th class="p-3">Review status / assignee</th><th class="p-3">Action</th></tr></thead><tbody class="divide-y divide-line">
            @forelse ($alerts as $alert)<tr wire:key="alert-{{ $alert->id }}"><td class="p-3"><span class="font-medium">{{ $alert->result->syndrome_name }}</span><span class="mt-1 block text-xs font-semibold">{{ $alert->result->outcome === 'Signal' ? 'Below-minimum statistical signal' : (isset($alert->result->calculation['minimum_case_threshold']) ? 'Threshold-triggered statistical alert' : 'Historical statistical alert') }}</span><span class="mt-1 block text-xs text-muted">Minimum at detection: {{ $alert->result->calculation['minimum_case_threshold'] ?? 'Not recorded (legacy result)' }}</span><span class="mt-1 block text-muted">{{ $alert->reference }}</span><span class="mt-1 block text-muted">{{ $alert->scope }}</span></td><td class="p-3">{{ $alert->result->observed }} / {{ number_format($alert->result->expected, 2) }}<span class="mt-1 block text-xs text-muted">Original detection</span>@if ($alert->latest_monitoring)<span class="mt-2 block text-xs">Latest: {{ $alert->latest_monitoring['observed'] }} cases / {{ $alert->latest_monitoring['outcome'] }} · Peak: {{ $alert->peak_count }}</span>@endif</td><td class="p-3">{{ $alert->detected_at->setTimezone('Asia/Manila')->format('d M Y H:i') }}</td><td class="p-3"><span @class(['rounded-full px-2 py-1 font-medium whitespace-nowrap', 'bg-red-100 text-red-800' => in_array($alert->status, ['New', 'Escalated']), 'bg-blue-100 text-blue-800' => $alert->status === 'Under Review', 'bg-green-100 text-green-800' => in_array($alert->status, ['Reviewed', 'Resolved']), 'bg-gray-100 text-gray-700' => $alert->status === 'Dismissed'])>{{ $alert->status }}</span><span class="mt-2 block text-muted">{{ $alert->reviewer?->name ?? 'Unassigned' }}</span></td><td class="p-3">@can('surveillance-review')<a href="{{ route('surveillance.investigation', ['alertId' => $alert->id]) }}" wire:navigate class="patient-button">Investigate</a>@else<span class="text-muted">Healthcare review only</span>@endcan</td></tr>@empty<tr><td colspan="5" class="p-5 text-muted">No internal alerts match these filters.</td></tr>@endforelse
        </tbody></table></div>{{ $alerts->links() }}
    </section>
    @endif
    @endunless
    @if ($section === 'investigation')
        @if (session('surveillance-status'))<p role="status" class="patient-card text-sm">{{ session('surveillance-status') }}</p>@endif
        @if ($errors->any())<div role="alert" class="rounded-lg bg-red-50 p-4 text-sm text-red-700"><ul class="list-inside list-disc">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @endif
    @if ($selected)
        <section id="alert-investigation" tabindex="-1" class="alert-investigation space-y-5 scroll-mt-4 text-ink" aria-label="Alert investigation">
            <nav aria-label="Investigation breadcrumb" class="flex flex-wrap gap-2 text-xs font-medium text-muted"><a href="{{ route('surveillance.index') }}" wire:navigate class="hover:text-ink">Syndromic surveillance</a><span aria-hidden="true">/</span><a href="{{ route('surveillance.alerts') }}" wire:navigate class="hover:text-ink">Surveillance alerts</a><span aria-hidden="true">/</span><span aria-current="page">Investigation</span></nav>
            <div class="investigation-heading flex flex-wrap items-start justify-between gap-4"><div><h2 class="text-2xl font-semibold tracking-tight sm:text-3xl">Alert investigation</h2><p class="mt-2 break-all text-sm text-muted">{{ $selected->reference }}</p></div><button type="button" wire:click="closeAlert" class="patient-button bg-white px-6 text-xs">Close investigation</button></div>
            <div class="investigation-warning flex items-start gap-4 rounded-xl border border-rose-200 bg-rose-50 px-5 py-4 text-rose-800"><span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-white text-rose-600"><svg class="h-5 w-5" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path stroke-linejoin="round" d="m12 3 10 18H2L12 3Z"/><path stroke-linecap="round" d="M12 9v5m0 3h.01"/></svg></span><div><h3 class="text-sm font-semibold">Unusual increase detected &mdash; review required</h3><p class="mt-2 text-sm leading-relaxed">The system detected an unusual increase in {{ $selected->result->syndrome_name }} cases during this 48-hour monitoring period compared with the historical case pattern for Barangay Alabang. This alert requires review and does not confirm a disease or an outbreak.</p></div></div>
            <section class="patient-card" aria-label="Alert case summary">
                <div class="flex flex-wrap items-center justify-between gap-4 border-b border-line pb-5"><div><p class="text-[11px] font-medium uppercase text-muted">Syndrome category</p><h3 class="mt-2 break-words text-xl font-semibold sm:text-2xl">{{ $selected->result->syndrome_name }}</h3></div><div class="flex flex-wrap items-center gap-3">
                    @if (config('surveillance.demo') || preg_match('/\b(?:simulated|sew test|test data)\b/i', $selected->result->syndrome_name))<span class="rounded-full bg-[#fffaed] px-4 py-2 text-[11px] font-medium text-[#9b620d]">TEST DATA</span>@endif
                    <span class="rounded-full bg-[#fff2f7] px-4 py-2 text-[11px] font-medium text-[#a33864]">{{ $selected->status }}</span>
                </div></div>
                <dl class="investigation-metrics grid gap-4 py-4 text-sm sm:grid-cols-2 xl:grid-cols-4">
                    <div><dt class="text-xs text-muted">Original detected cases</dt><dd class="mt-2 text-3xl font-semibold">{{ $selected->result->observed }}</dd><dd class="mt-2 text-[11px] text-muted">Preserved original detection snapshot</dd></div>
                    <div><dt class="text-xs text-muted">Historical expected cases</dt><dd class="mt-2 text-3xl font-semibold">{{ $selected->result->expected !== null ? number_format($selected->result->expected, 2) : 'Not recorded' }}</dd><dd class="mt-2 text-[11px] text-muted">Based on historical records</dd></div>
                    <div><dt class="text-xs text-muted">Monitoring period &middot; 48 hours</dt><dd class="mt-2 font-medium leading-relaxed">{{ $selected->result->run->window_start->setTimezone('Asia/Manila')->format('d M Y, H:i') }}<br>to {{ $selected->result->run->window_end->setTimezone('Asia/Manila')->format('d M Y, H:i') }}</dd></div>
                    <div><dt class="text-xs text-muted">Detection time / status</dt><dd class="mt-2 font-medium leading-relaxed">{{ $selected->detected_at->setTimezone('Asia/Manila')->format('d M Y, H:i') }}<span class="mt-2 block text-xs font-medium text-[#a33864]">{{ $selected->status }}</span></dd></div>
                </dl>
                <div class="flex flex-wrap items-center justify-between gap-4 border-t border-line pt-4 text-xs"><p class="flex flex-wrap gap-x-5 gap-y-1"><span class="text-muted">Surveillance coverage</span><span>{{ $selected->scope }}</span></p><x-surveillance-outcome :outcome="$selected->result->outcome" :threshold-reached="$selected->result->calculation['threshold_reached'] ?? false" /></div>
            </section>
            <section class="rounded-xl bg-[#eef6ff] px-5 py-5 text-[#3e658b]" aria-label="Investigation guidance"><h3 class="text-sm font-semibold">What to review next</h3><p class="mt-2 text-sm leading-relaxed">Check the counted patient encounters, confirm the recorded symptoms and residence, and look for repeat visits or incomplete records. Assign a reviewer and record your findings below. Follow the health center's investigation process if further action is needed.</p></section>
            <x-alert-explanation :alert="$selected" />
            <section class="patient-card space-y-3" aria-label="Latest investigation monitoring">
                <h3 class="font-semibold">Latest monitoring information</h3>
                @if ($selected->latest_monitoring)
                    @php($monitoring = $selected->latest_monitoring)
                    <dl class="grid gap-4 rounded-xl bg-[#f7f8fb] p-4 text-sm sm:grid-cols-3">
                        <div><dt class="text-xs text-muted">Latest cases / peak cases</dt><dd class="mt-1">{{ $monitoring['observed'] }} / {{ $selected->peak_count }}</dd></div>
                        <div><dt class="text-xs text-muted">Latest expected baseline / outcome</dt><dd class="mt-1">{{ $monitoring['expected'] !== null ? number_format($monitoring['expected'], 2) : 'Insufficient data' }} / {{ $monitoring['outcome'] }}</dd></div>
                        <div><dt class="text-xs text-muted">Last updated</dt><dd class="mt-1">{{ \Carbon\CarbonImmutable::parse($monitoring['updated_at'])->setTimezone('Asia/Manila')->format('d M Y, H:i') }} PHT</dd></div>
                        <div class="sm:col-span-2"><dt class="text-xs text-muted">Latest monitoring window</dt><dd class="mt-1">{{ \Carbon\CarbonImmutable::parse($monitoring['window_start'])->setTimezone('Asia/Manila')->format('d M Y, H:i') }} to {{ \Carbon\CarbonImmutable::parse($monitoring['window_end'])->setTimezone('Asia/Manila')->format('d M Y, H:i') }} PHT</dd></div>
                        <div><dt class="text-xs text-muted">Latest qualifying case</dt><dd class="mt-1">{{ $monitoring['latest_case_at'] ? \Carbon\CarbonImmutable::parse($monitoring['latest_case_at'])->setTimezone('Asia/Manila')->format('d M Y, H:i').' PHT' : 'No qualifying cases in this window' }}</dd></div>
                    </dl>
                    <p class="text-xs text-muted">Original detection evidence below remains preserved. Decreasing counts do not close this investigation.</p>
                @else
                    <p class="text-sm text-muted">Latest monitoring will be recorded by the next live detection for this approved syndrome rule.</p>
                @endif
                <div class="border-t border-line pt-4">
            @if (isset($selected->result->calculation['evidence_preservation']))<p class="text-xs text-muted">{{ $selected->result->calculation['evidence_preservation'] }}</p>@endif
            <div><h3 class="font-semibold">Counted illness episodes</h3><div class="mt-3 overflow-x-auto"><table class="w-full text-left text-xs"><thead class="bg-blush"><tr><th class="p-3">Patient / encounter</th><th class="p-3">Structured evidence</th><th class="p-3">Doctor's recorded diagnosis</th><th class="p-3">Medical record</th></tr></thead><tbody>@foreach ($selected->result->cases as $case)@php($savedEvidence = $selected->result->calculation['classification_evidence'][$case->id]['evidence'] ?? [])<tr><td class="p-3">{{ $case->record->patient->first_name }} {{ $case->record->patient->last_name }}<span class="block text-muted">#{{ $case->record->patient_id }} · {{ $case->occurred_at->setTimezone('Asia/Manila')->format('d M Y H:i') }}</span></td><td class="p-3">{{ implode(', ', $savedEvidence['structured_symptoms'] ?? []) }}<p class="mt-2 whitespace-pre-line break-words"><span class="font-medium">Chief complaint:</span> {{ $savedEvidence['chief_complaint'] ?? 'Not recorded' }}</p><p class="mt-2 whitespace-pre-line break-words"><span class="font-medium">Assessment:</span> {{ $savedEvidence['assessment_notes'] ?? 'Not recorded' }}</p></td><td class="p-3">{{ $savedEvidence['diagnosis'] ?? 'Not recorded' }}</td><td class="p-3"><a href="{{ route('medical-records.show', ['record' => $case->record->patient_id]) }}" wire:navigate class="underline">View patient medical history</a></td></tr>@endforeach</tbody></table></div></div>
                </div>
            </section>
            <form wire:submit="saveReview" class="patient-card investigation-review space-y-5">

                <h3 class="font-semibold">Record investigation action</h3>
                <fieldset class="min-w-0">
                    <legend class="text-sm font-semibold">Review assignment and findings</legend>
                    <div class="mt-5 grid gap-5 sm:grid-cols-2">
                        <div class="grid gap-4 sm:col-span-2 sm:max-w-2xl sm:grid-cols-2"><div><label for="review-status" class="patient-label">Next review status</label><select id="review-status" wire:model="reviewStatus" class="patient-input w-full">@foreach ($reviewStatuses as $status)<option>{{ $status }}</option>@endforeach</select><x-input-error :messages="$errors->get('reviewStatus')" class="mt-1" /></div><div><label for="reviewer-id" class="patient-label">Assigned reviewer</label><select id="reviewer-id" wire:model="reviewerId" class="patient-input w-full"><option value="">Unassigned</option>@foreach ($reviewers as $reviewer)<option value="{{ $reviewer->user_id }}">{{ $reviewer->name }} · {{ $reviewer->role }}</option>@endforeach</select><x-input-error :messages="$errors->get('reviewerId')" class="mt-1" /></div></div>
                        <div><label for="investigation-notes" class="patient-label">Investigation notes</label><textarea id="investigation-notes" wire:model="notes" required minlength="5" maxlength="10000" rows="3" class="patient-input w-full"></textarea><x-input-error :messages="$errors->get('notes')" class="mt-1" /></div><div><label for="review-outcome" class="patient-label">Assessment / outcome (required when closing or escalating)</label><textarea id="review-outcome" wire:model="outcome" maxlength="5000" rows="2" class="patient-input w-full"></textarea><x-input-error :messages="$errors->get('outcome')" class="mt-1" /></div>
                    </div>
                </fieldset>
                <button type="submit" wire:confirm="Save this review action and investigation notes to the permanent alert history?" wire:loading.attr="disabled" class="patient-button investigation-primary" wire:target="saveReview">Save investigation action</button>
            </form>
            <div class="patient-card"><h3 class="font-semibold">Alert action history</h3><p class="mt-2 text-xs text-muted">{{ $selected->created_at->setTimezone('Asia/Manila')->format('d M Y H:i') }} · Internal alert generated automatically · New</p>@foreach ($selected->reviews->sortByDesc('id') as $review)<article class="mt-3 rounded-lg bg-blush p-3 text-xs"><p class="font-semibold">{{ $review->from_status }} ? {{ $review->to_status }} · {{ $review->user->name }} · {{ $review->created_at->setTimezone('Asia/Manila')->format('d M Y H:i') }}</p><p class="mt-2 whitespace-pre-line">{{ $review->notes }}</p>@if ($review->outcome)<p class="mt-2 whitespace-pre-line">Assessment: {{ $review->outcome }}</p>@endif</article>@endforeach</div>
            @can('surveillance-notify')
            <section class="patient-card space-y-4" aria-label="City Health Office email notification" wire:poll.10s>
                <div class="flex flex-wrap items-center justify-between gap-3"><div><p class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-[#a33864]">Outbound notification</p><h3 class="text-lg font-semibold">City Health Office email notification</h3></div><button type="button" wire:click="prepareEmail" wire:loading.attr="disabled" @disabled($selected->result->run->settings['test_mode'] ?? false) class="patient-button investigation-primary">Send Alert</button></div>
                <p class="text-sm text-muted">{{ ($selected->result->run->settings['test_mode'] ?? false) ? 'Email is disabled for this saved test-mode alert.' : 'Only this saved alert will be emailed. Accepted means Resend accepted the request; delivery remains unconfirmed until verified with the provider.' }}</p>
                @if ($emailConfirmation)
                <div wire:key="email-confirmation-{{ $emailConfirmation['token'] }}">
                <x-modal name="sew-email-confirmation" :show="true" focusable>
                <div role="dialog" aria-modal="true" aria-labelledby="sew-email-confirmation" class="bg-white p-6 space-y-4">
                    <h4 id="sew-email-confirmation" class="font-semibold">Send this SEW alert to the City Health Office?</h4>
                    <dl class="grid gap-2 text-sm sm:grid-cols-2"><div><dt>Alert / syndrome</dt><dd>{{ $emailConfirmation['snapshot']['reference'] }} | {{ $emailConfirmation['snapshot']['syndrome'] }}</dd></div><div><dt>Recipient</dt><dd>{{ $emailConfirmation['recipient'] ?: 'Not configured' }}</dd></div><div><dt>Detection period</dt><dd>{{ $emailConfirmation['snapshot']['period'] }}</dd></div><div><dt>Observed cases / classification</dt><dd>{{ $emailConfirmation['snapshot']['observed'] }} / {{ $emailConfirmation['snapshot']['classification'] }}</dd></div></dl>
                    @if ($emailConfirmation['history_count'] > 0)<p class="text-sm font-semibold">This alert has previous notification attempts. Review their status below. Confirming creates a separate resend attempt.</p>@endif
                    @error('email')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                    <div class="flex gap-3"><button type="button" wire:click="sendAlert" wire:loading.attr="disabled" class="patient-button investigation-primary">{{ $emailConfirmation['history_count'] > 0 ? 'Confirm resend' : 'Confirm send' }}</button><button type="button" wire:click="cancelEmail" wire:loading.attr="disabled" class="underline">Cancel</button></div>
                </div>
                </x-modal>
                </div>
                @endif
                @error('email')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <h4 class="rounded-lg bg-[#f7f8fb] px-4 py-3 text-sm font-semibold">Email notification history</h4>
                <div class="overflow-x-auto"><table class="w-full text-left text-xs"><thead><tr><th class="p-2">Recipient / subject</th><th class="p-2">Attempted / sending user</th><th class="p-2">Status / details</th></tr></thead><tbody>
                @forelse (array_reverse($selected->email_notifications ?? []) as $attempt)
                <tr wire:key="email-{{ $attempt['id'] }}"><td class="p-2">{{ $attempt['recipient'] ?: 'Not configured' }}<p>{{ $attempt['subject'] }}</p></td><td class="p-2">{{ \Carbon\CarbonImmutable::parse($attempt['attempted_at'])->setTimezone('Asia/Manila')->format('d M Y H:i') }} PHT<p>{{ $attempt['user_name'] }}</p>@if (isset($attempt['submitted_at']))<p>Submitted: {{ \Carbon\CarbonImmutable::parse($attempt['submitted_at'])->setTimezone('Asia/Manila')->format('d M Y H:i') }} PHT</p>@endif @if (isset($attempt['checked_at']))<p>Provider checked: {{ \Carbon\CarbonImmutable::parse($attempt['checked_at'])->setTimezone('Asia/Manila')->format('d M Y H:i') }} PHT</p>@endif</td><td class="p-2">{{ $attempt['status'] }}<p>{{ $attempt['failure'] }}</p>@if ($attempt['message_id'])<p>Resend ID: {{ $attempt['message_id'] }}</p>@endif</td></tr>
                @empty<tr><td colspan="3" class="p-2 text-muted">This alert has not been emailed.</td></tr>@endforelse
                </tbody></table></div>
            </section>
            @endcan
        </section>
    @endif
    @if (in_array($section, ['alerts', 'history'], true) && $legacyAlerts->isNotEmpty())
        <section class="patient-card"><h2 class="text-lg font-semibold">Preserved legacy surveillance alerts</h2><p class="mt-2 text-xs text-muted">Historical records from the previous surveillance prototype. These alerts are read only and are excluded from this engine's statistical results.</p><div class="mt-4 space-y-3">@foreach ($legacyAlerts as $legacy)<details wire:key="legacy-alert-{{ $legacy->id }}" wire:ignore.self class="rounded-lg border border-line p-3 text-xs"><summary class="cursor-pointer">{{ $legacy->reference }} · {{ $legacy->syndrome }} · {{ $legacy->status }} · {{ $legacy->mode }}</summary><p class="mt-2">Peak count: {{ $legacy->peak_count }} · First detected: {{ $legacy->first_detected_at?->setTimezone('Asia/Manila')->format('d M Y H:i') }}</p><p class="mt-2 whitespace-pre-line">{{ $legacy->review_notes ?? 'No legacy review notes recorded.' }}</p></details>@endforeach</div></section>
    @endif
    @if ($section === 'history')
        @can('surveillance-manage')<section class="patient-card"><h2 class="text-lg font-semibold">Recent detection checks</h2><p class="mt-2 text-sm text-muted">All checks within the selected filters, including failed or skipped checks, shown 20 per page with newest monitoring windows first. Saved results retain the settings used at that time.</p><div class="mt-4 space-y-3">@forelse ($runs as $run)<details wire:key="surveillance-run-{{ $run->id }}" wire:ignore.self class="rounded-lg border border-line p-4"><summary class="cursor-pointer text-sm font-medium">#{{ $run->id }} · {{ $run->is_replay ? 'Historical replay' : 'Ordinary detection' }} / {{ ucfirst($run->source) }} · {{ $run->status }} · {{ $run->window_end->setTimezone('Asia/Manila')->format('d M Y H:i') }}</summary><p class="mt-3 text-xs">{{ $run->window_start->setTimezone('Asia/Manila')->format('d M Y H:i') }} to {{ $run->window_end->setTimezone('Asia/Manila')->format('d M Y H:i') }} · {{ $run->eligible_cases }} eligible patients</p>@if ($run->error)<p class="mt-2 text-sm text-red-700">{{ $run->error }}</p>@endif<div class="mt-3 overflow-x-auto"><table class="w-full text-left text-sm"><thead><tr><th class="p-2">Syndrome category</th><th class="p-2">Current cases</th><th class="p-2">Expected cases</th><th class="p-2">Result</th></tr></thead><tbody>@foreach ($run->results as $result)<tr><td class="p-2">{{ $result->syndrome_name }}</td><td class="p-2">{{ $result->observed }}</td><td class="p-2">{{ $result->expected !== null ? number_format($result->expected, 2) : 'Not enough data' }}</td><td class="p-2"><x-surveillance-outcome :outcome="$result->outcome" :threshold-reached="$result->calculation['threshold_reached'] ?? false" /></td></tr>@endforeach</tbody></table></div></details>@empty<p class="text-sm text-muted">No detection runs recorded in these dates.</p>@endforelse</div>{{ $runs->links() }}</section>@endcan
    @endif
</div>
