<section wire:poll.10s aria-label="Today's queue statistics">
    @php
        $waitingForAssessment = $statistics['Waiting Patients'] + $statistics['Patients Called'];
        $readyForConsultation = $statistics['Patients Ready for Consultation'];
        $cards = [
            ["Today's arrivals", $statistics['Total Patients Queued Today'], now('Asia/Manila')->format('d F Y')],
            ['Waiting', $statistics['Waiting Patients'] + $statistics['Patients Called'] + $readyForConsultation, $statistics['Waiting Patients'].' assessment · '.$readyForConsultation.' ready'],
            ['In assessment', $statistics['Patients Undergoing Vital Signs'], 'Nursing stations'],
            ['In consultation', $statistics['Patients In Consultation'], 'Consultations in progress'],
            ['Completed', $statistics['Completed Patients'], 'Visits completed today'],
        ];
    @endphp
    <div class="grid gap-4 lg:grid-cols-2">
        <section class="rounded-xl border border-line bg-white p-5" aria-label="Check in a returning patient">
            <h2 class="text-sm font-semibold text-ink">Check in a returning patient</h2>
            <p class="mt-1 text-[11px] text-muted">Identify the patient using their health card ID.</p>
            <div class="mt-4 flex flex-wrap gap-2">
                <button type="button" class="inline-flex items-center gap-2 rounded-md border border-transparent bg-brand-pink px-4 py-2.5 text-xs font-medium text-ink hover:bg-pink-200">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M4 4h4M4 4v4M20 4h-4M20 4v4M4 20h4M4 20v-4M20 20h-4M20 20v-4"/><rect x="8" y="8" width="8" height="8" rx="1"/></svg>
                    Scan healthcare QR
                </button>
                <button type="button" class="inline-flex items-center gap-2 rounded-md border border-line bg-white px-3 py-2.5 text-xs font-medium text-ink">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg>
                    Search patient
                </button>
            </div>
        </section>

        <section class="rounded-xl border border-line bg-white p-5" aria-label="Now serving">
            <h2 class="text-sm font-semibold text-ink">Now serving</h2>
            <p class="mt-1 text-[11px] text-muted">Assessment and consultation stations</p>
            <div class="mt-3 grid grid-cols-2 gap-3">
                <div class="min-w-0 rounded-lg bg-[#f6f7fa] px-3 py-3">
                    <p class="text-[10px] text-muted">Assessment - Station 1</p>
                    <p class="mt-1 text-lg font-semibold tracking-wide text-ink">{{ $assessmentQueues->first()?->formattedQueueNumber() ?? '—' }}</p>
                </div>
                <div class="min-w-0 rounded-lg bg-[#f6f7fa] px-3 py-3">
                    <p class="text-[10px] text-muted">Consultation - Room 1</p>
                    <p class="mt-1 text-lg font-semibold tracking-wide text-ink">{{ $consultationQueues->first()?->formattedQueueNumber() ?? '—' }}</p>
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
                            'Waiting', 'Called' => 'Consulting',
                            'Vital Signs' => 'Assessment',
                            'Ready for Consultation' => 'Ready for consultation',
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
                        <span class="break-words text-ink">{{ $patientName ?: 'Patient unavailable' }}</span>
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

    <section class="mt-5" aria-labelledby="daily-queue-totals-title">
        <h2 id="daily-queue-totals-title" class="mb-2 text-xs font-medium">Daily queue totals</h2>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
            @foreach ($cards as [$label, $count, $description])
                <article @class(['flex min-w-0 items-center gap-4 rounded-lg border px-4 py-4', 'border-pink-100 bg-[#fff3f8]' => $label === 'Waiting', 'border-line bg-white' => $label !== 'Waiting'])>
                    <p @class(['text-2xl font-semibold leading-none tabular-nums', 'text-[#a33864]' => $label === 'Waiting'])>{{ number_format($count) }}</p>
                    <h3 class="text-[10px] text-muted">{{ $label === "Today's arrivals" ? 'Arrivals' : $label }}</h3>
                    <span class="sr-only">{{ $description }}</span>
                </article>
            @endforeach
        </div>
    </section>
</section>
