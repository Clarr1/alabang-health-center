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
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        @foreach ($cards as [$label, $count, $description])
            <article class="rounded-xl border border-line bg-white px-4 py-5 last:max-lg:col-span-2">
                <p class="text-xs text-muted">{{ $label }}</p>
                <p class="mt-2 text-[28px] font-semibold leading-none tracking-tight text-ink">{{ number_format($count) }}</p>
                <p class="mt-3 text-[11px] leading-relaxed text-muted">{{ $description }}</p>
            </article>
        @endforeach
    </div>

    <div class="mt-5 grid gap-4 lg:grid-cols-[1fr_1fr]">
        <section class="rounded-xl border border-line bg-white p-5" aria-label="Check in a returning patient">
            <h2 class="text-sm font-semibold text-ink">Check in a returning patient</h2>
            <p class="mt-1 text-[11px] text-muted">Identify the patient using their health card ID.</p>
            <div class="mt-4 flex flex-wrap gap-2">
                <button type="button" class="inline-flex items-center gap-2 rounded-md border border-line bg-white px-3 py-2.5 text-xs font-medium text-ink">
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
            <div class="mt-4 grid grid-cols-2 gap-4">
                <div>
                    <p class="text-[11px] text-muted">Assessment - Station 1</p>
                    <p class="mt-1 text-lg font-semibold tracking-wide text-ink">{{ $assessmentQueues->first()?->formattedQueueNumber() ?? '—' }}</p>
                </div>
                <div>
                    <p class="text-[11px] text-muted">Consultation - Room 1</p>
                    <p class="mt-1 text-lg font-semibold tracking-wide text-ink">{{ $consultationQueues->first()?->formattedQueueNumber() ?? '—' }}</p>
                </div>
            </div>
        </section>
    </div>

    <div class="mt-5 grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(220px,1fr)]">
        <section class="rounded-xl border border-line bg-white p-5" aria-label="Current queue">
            <h2 class="text-sm font-semibold text-ink">Current queue</h2>
            <p class="mt-1 text-[11px] text-muted">Live-work snapshot · Last updated {{ now('Asia/Manila')->format('h:i A') }}</p>
            <div class="mt-5 overflow-hidden">
                <div class="grid grid-cols-[70px_1fr_150px] pb-2 text-[10px] font-medium text-ink">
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
                            default => 'bg-[#f6adc9] text-[#7f3d58]',
                        };
                    @endphp
                    <div class="grid grid-cols-[70px_1fr_150px] border-t border-line py-3 text-[11px]">
                        <span class="text-muted">A-{{ $queue->formattedQueueNumber() }}</span>
                        <span class="text-ink">{{ $patientName ?: 'Patient unavailable' }}</span>
                        <span><span class="{{ $stageClass }} inline-flex rounded px-2 py-1 text-[9px] font-semibold">{{ $stage }}</span></span>
                    </div>
                @empty
                    <div class="border-t border-line py-6 text-center text-xs text-muted">No patients in the active queue.</div>
                @endforelse
            </div>
            <a href="{{ route('queues.index') }}" wire:navigate class="mt-4 inline-flex rounded-md border border-line px-3 py-2 text-[11px] font-semibold text-ink">View full queue</a>
        </section>

        <section class="rounded-xl border border-line bg-white p-5" aria-label="Today's follow-ups">
            <h2 class="text-sm font-semibold text-ink">Today's follow-ups</h2>
            <p class="mt-1 text-[11px] text-muted">{{ $followUpsTodayCount }} scheduled · {{ $deliveredSmsCount }} SMS delivered</p>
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

    <div class="mt-5 rounded-xl border border-line bg-white px-5 py-4" aria-label="Daily queue totals">
        <div class="flex items-start gap-2">
            <svg class="mt-0.5 h-4 w-4 shrink-0 text-[#79a4c1]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>
            <div>
                <p class="text-xs font-semibold text-ink">Daily queue totals</p>
                <p class="mt-1 text-[10px] text-muted">{{ $statistics['Total Patients Queued Today'] }} arrivals · {{ $statistics['Waiting Patients'] + $statistics['Patients Called'] }} waiting · {{ $statistics['Patients Undergoing Vital Signs'] }} in assessment · {{ $statistics['Patients In Consultation'] }} in consultation · {{ $statistics['Completed Patients'] }} completed</p>
            </div>
        </div>
    </div>
</section>
