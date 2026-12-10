<x-app-layout>
    <x-slot name="title">{{ auth()->user()->role === 'Admin' ? 'Admin Dashboard' : 'Dashboard' }}</x-slot>
    @if (auth()->user()->role === 'Admin')
        <livewire:admin-dashboard />
    @else
    @php
        $todayStart = \Carbon\CarbonImmutable::now('Asia/Manila')->startOfDay()->utc();
        $todayEnd = \Carbon\CarbonImmutable::now('Asia/Manila')->endOfDay()->utc();
        $weekEnd = \Carbon\CarbonImmutable::now('Asia/Manila')->endOfWeek(\Carbon\CarbonImmutable::SUNDAY)->utc();
        $scheduleQuery = \App\Models\FollowUp::query();
        if (auth()->user()->role === 'Doctor') {
            $scheduleQuery->where('responsible_doctor_id', auth()->id());
        }
        $scheduleToday = (clone $scheduleQuery)->where('status', 'Scheduled')->whereBetween('scheduled_at', [$todayStart, $todayEnd]);
        $scheduleWeek = (clone $scheduleQuery)->where('status', 'Scheduled')->whereBetween('scheduled_at', [$todayStart, $weekEnd]);
        $todayCount = (clone $scheduleToday)->count();
        $weekCount = (clone $scheduleWeek)->count();
        $nextAppointment = (clone $scheduleQuery)->where('status', 'Scheduled')->where('scheduled_at', '>=', now('UTC'))->orderBy('scheduled_at')->first();
        $doctorCount = auth()->user()->role === 'Admin'
            ? (clone $scheduleToday)->whereNotNull('responsible_doctor_id')->distinct('responsible_doctor_id')->count('responsible_doctor_id')
            : null;
    @endphp
    @if (auth()->user()->role === 'Local Health Unit Staff')
        <div class="mx-auto w-full max-w-none space-y-5 px-4 py-7 sm:px-6 lg:px-8">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    @php
                        $firstName = explode(' ', trim(auth()->user()->name))[0] ?: auth()->user()->name;
                    @endphp
                    <h1 class="text-xl font-semibold text-ink">Good morning, {{ $firstName }}</h1>
                    <p class="mt-1 text-[11px] text-muted">Here's today's patient flow at Alabang Health Center.</p>
                </div>
                @can('queue-register')
                    <a href="{{ route('patient.information-form') }}" wire:navigate aria-label="Register patient"
                       class="inline-flex items-center gap-2 rounded-md bg-[#f8a7c6] px-3 py-2 text-xs font-semibold text-ink hover:bg-[#f598ba]">
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="9" cy="8" r="3"/><path d="M3 21v-2a6 6 0 0 1 12 0v2M19 8v6m-3-3h6"/></svg>
                        Register patient
                    </a>
                @endcan
            </div>
            @can('queue-view')
                <livewire:queue-dashboard />
            @endcan
        </div>
    @elseif (auth()->user()->role === 'Doctor')
        @php
            $manilaToday = now('Asia/Manila')->toDateString();
            $completedConsultations = \App\Models\Queue::whereDate('queue_date', $manilaToday)
                ->where('status', 'Completed')
                ->where('consulting_doctor_id', auth()->id())
                ->count();
            $readyQueues = \App\Models\Queue::with('patient')
                ->whereDate('queue_date', $manilaToday)
                ->where('status', 'Ready for Consultation')
                ->whereHas('vitalSign')
                ->orderBy('queue_number')
                ->get();
            $pendingAssessments = \App\Models\Queue::whereDate('queue_date', $manilaToday)
                ->whereIn('status', ['Called', 'Vital Signs'])
                ->count();
            $activeConsultations = \App\Models\Queue::with('patient')
                ->whereDate('queue_date', $manilaToday)
                ->where('status', 'In Consultation')
                ->where('consulting_doctor_id', auth()->id())
                ->orderBy('queue_number')
                ->get();
            $consultationQueues = \App\Models\Queue::with('patient')
                ->whereDate('queue_date', $manilaToday)
                ->whereIn('status', ['Ready for Consultation', 'In Consultation', 'Completed'])
                ->where(function ($query): void {
                    $query->where('status', '!=', 'In Consultation')
                        ->orWhere('consulting_doctor_id', auth()->id());
                })
                ->orderBy('queue_number')
                ->limit(6)
                ->get();
            $followUpsToday = \App\Models\FollowUp::with('patient')
                ->where('status', 'Scheduled')
                ->where('responsible_doctor_id', auth()->id())
                ->whereBetween('scheduled_at', [
                    \Carbon\CarbonImmutable::now('Asia/Manila')->startOfDay()->utc(),
                    \Carbon\CarbonImmutable::now('Asia/Manila')->endOfDay()->utc(),
                ])
                ->orderBy('scheduled_at')
                ->limit(4)
                ->get();
            $nextPatient = $activeConsultations->first() ?? $readyQueues->first();
            $firstName = explode(' ', trim(auth()->user()->name))[0] ?: auth()->user()->name;
        @endphp
        <div class="mx-auto w-full max-w-none space-y-5 px-4 py-7 sm:px-6 lg:px-8">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h1 class="text-xl font-semibold text-ink">Clinical dashboard</h1>
                    <p class="mt-1 text-[11px] text-muted">Good morning, Dr. {{ $firstName }}. Your general check-up room is ready.</p>
                </div>
                @can('patient-records-view')
                    <a href="{{ route('patients.index') }}" wire:navigate
                       class="inline-flex items-center gap-2 rounded-md bg-[#b9dcf1] px-3 py-2 text-xs font-semibold text-ink hover:bg-[#9ed1ea]">
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg>
                        Find patient record
                    </a>
                @else
                    <a href="{{ route('medical-records.index') }}" wire:navigate
                       class="inline-flex items-center gap-2 rounded-md bg-[#b9dcf1] px-3 py-2 text-xs font-semibold text-ink hover:bg-[#9ed1ea]">
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg>
                        Find patient record
                    </a>
                @endcan
            </div>

            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <article class="rounded-xl border border-line bg-white px-4 py-5">
                    <p class="text-xs text-muted">My completed general check-ups</p>
                    <p class="mt-2 text-[28px] font-semibold leading-none text-ink">{{ $completedConsultations }}</p>
                    <p class="mt-3 text-[10px] text-muted">Today · Dr. {{ $firstName }}</p>
                </article>
                <article class="rounded-xl border border-line bg-white px-4 py-5">
                    <p class="text-xs text-muted">Ready for general check-up</p>
                    <p class="mt-2 text-[28px] font-semibold leading-none text-ink">{{ $readyQueues->count() }}</p>
                    <p class="mt-3 text-[10px] text-muted">Part of today's {{ $readyQueues->count() + $activeConsultations->count() }} waiting</p>
                </article>
                <article class="rounded-xl border border-line bg-white px-4 py-5">
                    <p class="text-xs text-muted">Pending assessments</p>
                    <p class="mt-2 text-[28px] font-semibold leading-none text-ink">{{ $pendingAssessments }}</p>
                    <p class="mt-3 text-[10px] text-muted">Awaiting nursing assessment</p>
                </article>
                <article class="rounded-xl border border-line bg-white px-4 py-5">
                    <p class="text-xs text-muted">My follow-ups today</p>
                    <p class="mt-2 text-[28px] font-semibold leading-none text-ink">{{ $followUpsToday->count() }}</p>
                    <p class="mt-3 text-[10px] text-muted">{{ $followUpsToday->count() === 0 ? 'No follow-ups remaining' : $followUpsToday->count().' remaining this morning' }}</p>
                </article>
            </div>

            <div class="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(220px,1fr)]">
                <section class="rounded-xl border border-line bg-white p-5" aria-label="Next patient">
                    <h2 class="text-sm font-semibold text-ink">Next patient</h2>
                    @if ($nextPatient)
                        @php
                            $patientName = trim(implode(' ', array_filter([$nextPatient->patient?->first_name, $nextPatient->patient?->middle_name, $nextPatient->patient?->last_name])));
                            $isActive = $nextPatient->status === 'In Consultation';
                        @endphp
                        <p class="mt-1 text-[11px] text-muted">{{ $isActive ? 'Currently in general check-up' : 'Ready for general check-up' }} · A-{{ $nextPatient->formattedQueueNumber() }}</p>
                        <p class="mt-4 text-lg font-semibold text-ink">{{ $patientName ?: 'Patient unavailable' }}</p>
                        <p class="mt-2 text-[11px] text-muted">
                            {{ $nextPatient->patient?->age }} years · {{ $nextPatient->patient?->sex ?: 'Sex not recorded' }} · AHC-{{ $nextPatient->patient?->patient_id }}
                        </p>
                        <p class="mt-4 text-[11px] text-muted">
                            @if ($isActive)
                                General Check-up in progress. Open the active visit to continue notes and treatment.
                            @else
                                Assessment completed. Vitals and prior visits are available for review.
                            @endif
                        </p>
                        <div class="mt-4 flex flex-wrap gap-2">
                            @if ($isActive)
                                <a href="{{ route('queues.consultation', [$nextPatient->queue_id, $nextPatient->patient_id]) }}" wire:navigate class="rounded-md bg-[#f6a3c1] px-3 py-2 text-xs font-semibold text-ink">
                                    Resume general check-up
                                </a>
                            @else
                                <a href="{{ route('doctors-consultation.index') }}?queue_id={{ $nextPatient->queue_id }}&amp;patient_id={{ $nextPatient->patient_id }}" wire:navigate class="rounded-md bg-[#f6a3c1] px-3 py-2 text-xs font-semibold text-ink">
                                    Start general check-up
                                </a>
                            @endif
                            @can('medical-records-view')
                                <a href="{{ route('medical-records.index', ['patient_id' => $nextPatient->patient_id]) }}" wire:navigate class="rounded-md border border-line px-3 py-2 text-xs font-semibold text-ink">
                                    View history
                                </a>
                            @endcan
                        </div>
                    @else
                        <p class="mt-4 text-lg font-semibold text-muted">No patient waiting</p>
                        <p class="mt-2 text-[11px] text-muted">Ready and active general check-ups will appear here.</p>
                    @endif
                </section>

                <section class="rounded-xl border border-line bg-white p-5" aria-label="Patient history retrieval">
                    <h2 class="text-sm font-semibold text-ink">Patient-history retrieval</h2>
                    <form action="{{ route('medical-records.index') }}" method="GET" class="mt-4">
                        <label for="clinical-patient-search" class="block text-[11px] text-muted">Name or patient ID</label>
                        <input id="clinical-patient-search" name="search" type="search" placeholder="Search medical records…"
                               class="mt-2 w-full rounded-md border border-line px-3 py-2.5 text-xs text-ink placeholder:text-muted">
                        <button type="submit" class="mt-3 inline-flex items-center gap-2 rounded-md bg-[#b9dcf1] px-3 py-2 text-xs font-semibold text-ink">
                            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M7 8h6M7 12h8"/></svg>
                            Retrieve record
                        </button>
                    </form>
                    <p class="mt-3 text-[10px] text-muted">Clinical information is visible only to authorized healthcare personnel.</p>
                </section>
            </div>

            <div class="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(220px,1fr)]">
                <section class="rounded-xl border border-line bg-white p-5" aria-label="Today's general check-up list">
                    <h2 class="text-sm font-semibold text-ink">Today's general check-up list</h2>
                    <p class="mt-1 text-[11px] text-muted">Assigned to Dr. {{ $firstName }} · Room 1</p>
                    <div class="mt-5 overflow-x-auto">
                        <table class="w-full min-w-[560px] text-left text-[11px]">
                            <thead class="border-b border-line text-[10px] text-ink">
                                <tr><th class="pb-2 font-medium">Queue</th><th class="pb-2 font-medium">Patient</th><th class="pb-2 font-medium">Status</th><th class="pb-2 font-medium text-right">Action</th></tr>
                            </thead>
                            <tbody>
                                @forelse ($consultationQueues as $queue)
                                    @php
                                        $patientName = trim(implode(' ', array_filter([$queue->patient?->first_name, $queue->patient?->middle_name, $queue->patient?->last_name])));
                                    @endphp
                                    <tr class="border-b border-line last:border-0">
                                        <td class="py-3 text-muted">A-{{ $queue->formattedQueueNumber() }}</td>
                                        <td class="py-3 text-ink">{{ $patientName ?: 'Patient unavailable' }}</td>
                                        <td class="py-3">
                                            @if ($queue->status === 'Completed')
                                                <span class="rounded bg-[#dceaf4] px-2 py-1 text-[9px] font-semibold text-[#315b74]">Completed</span>
                                            @elseif ($queue->status === 'In Consultation')
                                                <span class="rounded bg-[#f6adc9] px-2 py-1 text-[9px] font-semibold text-[#7f3d58]">Consulting</span>
                                            @else
                                                <span class="rounded bg-[#b9dcf1] px-2 py-1 text-[9px] font-semibold text-[#315b74]">Ready for general check-up</span>
                                            @endif
                                        </td>
                                        <td class="py-3 text-right">
                                            @if ($queue->status === 'In Consultation')
                                                <a href="{{ route('queues.consultation', [$queue->queue_id, $queue->patient_id]) }}" wire:navigate class="text-[10px] font-semibold text-ink">Resume</a>
                                            @elseif ($queue->status === 'Ready for Consultation')
                                                <a href="{{ route('doctors-consultation.index') }}?queue_id={{ $queue->queue_id }}&amp;patient_id={{ $queue->patient_id }}" wire:navigate class="text-[10px] font-semibold text-ink">Open</a>
                                            @else
                                                @can('medical-records-view')
                                                    <a href="{{ route('medical-records.index', ['patient_id' => $queue->patient_id]) }}" wire:navigate class="text-[10px] font-semibold text-ink">View visit</a>
                                                @endcan
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="py-6 text-center text-muted">No general check-ups scheduled today.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="rounded-xl border border-line bg-white p-5" aria-label="Follow-ups to review">
                    <h2 class="text-sm font-semibold text-ink">Follow-ups to review</h2>
                    <div class="mt-4 space-y-4">
                        @forelse ($followUpsToday as $followUp)
                            @php
                                $patientName = trim(implode(' ', array_filter([$followUp->patient?->first_name, $followUp->patient?->middle_name, $followUp->patient?->last_name])));
                            @endphp
                            <div>
                                <p class="text-xs font-semibold text-ink">{{ $patientName ?: 'Patient unavailable' }}</p>
                                <p class="mt-1 text-[10px] text-muted">{{ $followUp->scheduled_at->setTimezone('Asia/Manila')->format('h:i A') }} · {{ $followUp->purpose ?: 'Follow-up' }}</p>
                            </div>
                        @empty
                            <p class="text-xs text-muted">No follow-ups scheduled today.</p>
                        @endforelse
                    </div>
                    <a href="{{ route('follow-ups.index') }}" wire:navigate class="mt-5 inline-flex rounded-md border border-line px-3 py-2 text-[11px] font-semibold text-ink">
                        View follow-up schedule
                    </a>
                </section>
            </div>

            <div class="rounded-xl border border-line bg-white px-5 py-4" aria-label="Care documentation">
                <div class="flex items-start gap-2">
                    <svg class="mt-0.5 h-4 w-4 shrink-0 text-[#79a4c1]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>
                    <div>
                        <p class="text-xs font-semibold text-ink">Care documentation</p>
                        <p class="mt-1 text-[10px] text-muted">Review patient history before prescribing. Finalized notes are read-only; use a linked addendum when a correction is needed.</p>
                    </div>
                </div>
            </div>
        </div>
    @else
    <div class="mx-auto max-w-7xl space-y-6 px-4 py-7 sm:px-7 lg:px-8">
        <h1 class="text-2xl font-semibold">Dashboard</h1>
        <p class="text-sm text-muted">Welcome, {{ auth()->user()->name }}. Open a module to continue your work.</p>
        <div class="flex flex-wrap gap-3">
            @can('patient-records-view')
                <a href="{{ route('patients.index') }}" wire:navigate class="patient-button">Patient Record</a>
                <a href="{{ route('patient.information-form') }}" wire:navigate class="patient-button">Patient Registration</a>
            @endcan
            @can('queue-view')
                <a href="{{ route('queues.index') }}" wire:navigate class="patient-button">Queue Management</a>
            @endcan
            @can('medical-records-view')
                <a href="{{ route('medical-records.index') }}" wire:navigate class="patient-button">Medical Records</a>
            @endcan
            @can('queue-consult')
                <a href="{{ route('doctors-consultation.index') }}" wire:navigate class="patient-button">General Check-up</a>
            @endcan
            @can('follow-ups-manage')
                <a href="{{ route('follow-ups.index') }}" wire:navigate class="patient-button">Follow-ups</a>
                <a href="{{ route('doctor-schedule.index') }}" wire:navigate class="patient-button">Doctor's Schedule</a>
            @endcan
            @can('surveillance-view')
                <a href="{{ route('surveillance.index') }}" wire:navigate class="patient-button">Syndromic Surveillance</a>
            @endcan
            @can('manage-accounts')
                <a href="{{ route('users-roles.index') }}" wire:navigate class="patient-button">Users &amp; Roles</a>
            @endcan
        </div>
        @can('doctor-schedule-view')
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @if (auth()->user()->role === 'Doctor')
                    <article class="patient-card"><p class="text-xs text-muted">Today's follow-ups</p><p class="mt-2 text-2xl font-semibold">{{ $todayCount }}</p></article>
                    <article class="patient-card"><p class="text-xs text-muted">Next appointment</p><p class="mt-2 text-sm font-semibold">{{ $nextAppointment?->scheduled_at->setTimezone('Asia/Manila')->format('d M Y, h:i A') ?? 'No upcoming appointment' }}</p></article>
                    <article class="patient-card"><p class="text-xs text-muted">Scheduled this week</p><p class="mt-2 text-2xl font-semibold">{{ $weekCount }}</p></article>
                @elseif (auth()->user()->role === 'Admin')
                    <article class="patient-card"><p class="text-xs text-muted">Total follow-ups today</p><p class="mt-2 text-2xl font-semibold">{{ $todayCount }}</p></article>
                    <article class="patient-card"><p class="text-xs text-muted">Doctors scheduled today</p><p class="mt-2 text-2xl font-semibold">{{ $doctorCount }}</p></article>
                    <article class="patient-card"><p class="text-xs text-muted">Next upcoming follow-up</p><p class="mt-2 text-sm font-semibold">{{ $nextAppointment?->scheduled_at->setTimezone('Asia/Manila')->format('d M Y, h:i A') ?? 'No upcoming appointments' }}</p></article>
                @endif
            </div>
        @endcan
        @can('queue-view')
            <livewire:queue-dashboard />
        @endcan
    </div>
    @endif
    @endif
</x-app-layout>
