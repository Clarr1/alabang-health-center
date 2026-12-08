<section wire:poll.10s aria-label="Today's queue statistics">
    <div class="mb-5 grid gap-3 sm:grid-cols-3">
        @foreach (\App\Models\Queue::SERVICES as $serviceName)
            @php
                $countsForService = $serviceCounts->where('service', $serviceName);
            @endphp
            <div class="rounded-xl border border-line bg-white p-4">
                <h2 class="text-sm font-semibold">{{ \App\Models\Queue::serviceLabel($serviceName) }}</h2>
                <p class="mt-2 text-xs text-muted">{{ $countsForService->whereIn('status', ['Waiting', 'Ready for Consultation'])->sum('total') }} waiting &middot; {{ $countsForService->whereIn('status', ['Called', 'Vital Signs', 'In Consultation'])->sum('total') }} processing</p>
            </div>
        @endforeach
    </div>
    @php
        $waitingForAssessment = $statistics['Waiting Patients'] + $statistics['Patients Called'];
        $readyForConsultation = $statistics['Patients Waiting for Assigned Service'];
        $cards = [
            ["Today's arrivals", $statistics['Total Patients Queued Today'], now('Asia/Manila')->format('d F Y')],
            ['Waiting', $statistics['Waiting Patients'] + $statistics['Patients Called'] + $readyForConsultation, $statistics['Waiting Patients'].' assessment · '.$readyForConsultation.' ready'],
            ['In assessment', $statistics['Patients Undergoing Vital Signs'], 'Nursing stations'],
            ['In general check-up', $statistics['Patients In Consultation'], 'General Check-ups in progress'],
            ['In service', $statistics['Patients In Service'], 'Pre-Natal and Vaccine visits in progress'],
            ['Completed', $statistics['Completed Patients'], 'Visits completed today'],
        ];
    @endphp
    <div class="grid gap-4 lg:grid-cols-2">
        <section class="rounded-xl border border-line bg-white p-5" aria-label="Check in a returning patient">
            <h2 class="text-sm font-semibold text-ink">Check in a returning patient</h2>
            <p class="mt-1 text-[11px] text-muted">Identify the patient using their health card ID.</p>
            <div class="mt-4 flex flex-wrap gap-2">
                @can('queue-register')
                <a href="{{ route('queues.index', ['scan' => 1]) }}" wire:navigate class="inline-flex items-center gap-2 rounded-md border border-transparent bg-brand-pink px-4 py-2.5 text-xs font-medium text-ink hover:bg-pink-200">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M4 4h4M4 4v4M20 4h-4M20 4v4M4 20h4M4 20v-4M20 20h-4M20 20v-4"/><rect x="8" y="8" width="8" height="8" rx="1"/></svg>
                    Scan healthcare QR
                </a>
                @endcan
                <button type="button" class="inline-flex items-center gap-2 rounded-md border border-line bg-white px-3 py-2.5 text-xs font-medium text-ink">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg>
                    Search patient
                </button>
            </div>
        </section>

        <section class="rounded-xl border border-line bg-white p-5" aria-label="Now serving">
            <h2 class="text-sm font-semibold text-ink">Now serving</h2>
            <p class="mt-1 text-[11px] text-muted">Assessment and general check-up stations</p>
            <div class="mt-3 grid grid-cols-2 gap-3">
                <div class="min-w-0 rounded-lg bg-[#f6f7fa] px-3 py-3">
                    <p class="text-[10px] text-muted">General Check-up assessment</p>
                    <p class="mt-1 text-[10px] text-muted">{{ $assessmentQueues->count() }} patients called or in assessment today</p>
                    @forelse ($assessmentQueues as $queue)
                        <p class="mt-2 text-sm font-semibold">{{ $queue->formattedQueueNumber() }} &middot; {{ $queue->patient?->first_name }} {{ $queue->patient?->last_name }}</p>
                    @empty
                        <p class="mt-2 text-xs text-muted">No active assessments.</p>
                    @endforelse
                </div>
                <div class="min-w-0 rounded-lg bg-[#f6f7fa] px-3 py-3">
                    <p class="text-[10px] text-muted">General Check-up</p>
                    @forelse ($consultationQueues as $queue)
                        <p class="mt-2 text-sm font-semibold">{{ $queue->formattedQueueNumber() }} &middot; {{ $queue->patient?->first_name }} {{ $queue->patient?->last_name }}</p>
                    @empty
                        <p class="mt-2 text-xs text-muted">Active general check-ups will appear here.</p>
                    @endforelse
                </div>
            </div>
        </section>
    </div>

    <div class="mt-5 grid gap-4 lg:grid-cols-[minmax(0,2.1fr)_minmax(0,1fr)]">
        <section class="rounded-xl border border-line bg-white p-5" aria-label="Current queue">
<div class="flex flex-wrap items-start justify-between gap-3">
                <div><h2 class="text-sm font-semibold text-ink">Current queue</h2><p class="mt-1 text-[11px] text-muted">Live-work snapshot &middot; Last updated {{ now('Asia/Manila')->format('h:i A') }}</p></div>
                <a href="{{ route('queues.index') }}" wire:navigate class="inline-flex items-center gap-2 rounded-md border border-line bg-white px-3 py-2 text-[11px] font-medium text-ink hover:bg-blush">View full queue <span aria-hidden="true">&rarr;</span></a>
            </div>
            <div class="mt-5 overflow-x-auto" tabindex="0" role="region" aria-label="Current queue snapshot">
                <div class="grid min-w-[320px] grid-cols-[80px_minmax(0,1fr)_120px] gap-3 pb-2 text-[10px] font-medium text-muted">
                    <span>Queue</span>
                    <span>Patient</span>
                    <span>Stage</span>
                </div>
                @forelse ($currentQueues as $queue)
                    @php
                        $patientName = trim(implode(' ', array_filter([$queue->patient?->first_name, $queue->patient?->middle_name, $queue->patient?->last_name])));
                        $stage = match ($queue->status) {
                            'Waiting' => 'Waiting',
                            'Called' => 'Called',
                            'Vital Signs' => 'Assessment',
                            'Ready for Consultation' => 'Waiting for assigned service',
                            'In Consultation' => $queue->statusLabel(),
                            default => $queue->status,
                        };
                        $stageClass = match ($queue->status) {
                            'Vital Signs' => 'bg-[#dceaf4] text-[#315b74]',
                            'Ready for Consultation' => 'bg-[#d9edf7] text-[#315b74]',
                            default => 'bg-[#fff2f7] text-[#a33864]',
                        };
                    @endphp
                    <div class="grid min-w-[320px] grid-cols-[80px_minmax(0,1fr)_120px] items-center gap-3 border-t border-line py-3 text-[11px]">
                        <span class="w-fit rounded-md bg-[#f6f7fa] px-4 py-1.5 font-medium text-ink">A-{{ $queue->formattedQueueNumber() }}</span>
                        <span class="break-words text-ink">{{ $patientName ?: 'Patient unavailable' }}<span class="mt-1 block text-[10px] text-muted">{{ \App\Models\Queue::serviceLabel($queue->service) }}</span></span>
                        <span><span class="{{ $stageClass }} inline-flex rounded-full px-4 py-1.5 text-[9px] font-medium">{{ $stage }}</span></span>
                    </div>
                @empty
                    <div class="border-t border-line py-6 text-center text-xs text-muted">No patients in the active queue.</div>
                @endforelse
            </div>
        </section>

        <section class="rounded-xl border border-line bg-white p-5" aria-label="Today's follow-ups">
            <h2 class="text-sm font-semibold text-ink">Today's follow-ups</h2>
            <div class="mt-3 flex flex-wrap gap-2 text-[10px] text-muted"><span class="rounded-full bg-[#f6f7fa] px-3 py-1">{{ $followUpsTodayCount }} scheduled</span><span class="rounded-full bg-[#f6f7fa] px-3 py-1">{{ $deliveredSmsCount }} SMS delivered</span></div>
            <div class="mt-4 space-y-4">
                @forelse ($followUpsToday as $followUp)
                    @php
                        $patientName = trim(implode(' ', array_filter([$followUp->patient?->first_name, $followUp->patient?->middle_name, $followUp->patient?->last_name])));
                        $latestMessage = $followUp->messages->sortByDesc('id')->first();
                    @endphp
                    <div>
                        <p class="text-xs font-semibold text-ink">{{ $patientName ?: 'Patient unavailable' }}</p>
                        <p class="mt-1 text-[10px] text-muted">{{ $followUp->scheduled_at->setTimezone('Asia/Manila')->format('h:i A') }} · {{ $followUp->purpose ?: 'Follow-up' }}</p>
                        @if ($latestMessage)
                            <p class="mt-1 text-[9px] font-semibold text-brand-blue">{{ $latestMessage->status }}</p>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-muted">No follow-ups scheduled today.</p>
                @endforelse
            </div>
            @can('follow-ups-manage')
                <a href="{{ route('follow-ups.index') }}" wire:navigate class="mt-5 inline-flex rounded-md border border-line px-3 py-2 text-[11px] font-semibold text-ink">Manage follow-ups</a>
            @endcan
        </section>
    </div>

    <section class="mt-7" aria-labelledby="daily-queue-totals-title">
        <h2 id="daily-queue-totals-title" class="text-xl font-semibold text-ink">Daily queue totals</h2>
        <p class="mt-1 text-sm text-muted">Track today's arrivals and progress through each stage of care.</p>
        <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-5">
            @foreach ($cards as [$label, $count, $description])
                @php
                    $icon = match ($label) {
                        "Today's arrivals" => 'M8 6h12M8 12h12M8 18h12M3 6h.01M3 12h.01M3 18h.01',
                        'Waiting' => 'M12 8v4l3 2M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0',
                        'In assessment' => 'M9 3h6v4H9V3M9 5H5v16h14V5h-4M8 13h8m-4-4v8',
                        'In general check-up' => 'M9 10a3 3 0 1 0 0-6 3 3 0 0 0 0 6M3 21v-3a6 6 0 0 1 9-5m6-1v8m-4-4h8',
                        default => 'm8 12 3 3 5-6M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0',
                    };
                @endphp
                <article @class(['flex min-w-0 flex-col rounded-xl border p-[18px]', 'border-[#f1cee0] bg-[#fffafd]' => $label === 'Waiting', 'border-line bg-white' => $label !== 'Waiting'])>
                    <div class="flex items-center gap-3">
                        <span @class(['flex h-9 w-9 shrink-0 items-center justify-center rounded-lg', 'bg-[#fff0f6] text-[#a33864]' => $label === 'Waiting', 'bg-[#eaf5fb] text-[#326c88]' => $label !== 'Waiting'])>
                            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $icon }}"/></svg>
                        </span>
                        <h3 class="text-lg font-semibold text-ink">{{ $label === "Today's arrivals" ? 'Arrivals' : $label }}</h3>
                    </div>
                    <p class="mb-4 mt-2.5 text-sm leading-relaxed text-muted">{{ $description }}</p>
                    <p @class(['mt-auto text-4xl font-semibold tabular-nums', 'text-[#a33864]' => $label === 'Waiting', 'text-ink' => $label !== 'Waiting'])>{{ number_format($count) }}</p>
                </article>
            @endforeach
        </div>
    </section>
</section>
