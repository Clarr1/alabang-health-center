<div class="relative isolate mx-auto max-w-screen-2xl px-4 py-7 sm:px-7 lg:px-8" wire:poll.30s>
    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight">Doctor's Schedule</h1>
            <p class="mt-2 text-xs text-muted">{{ auth()->user()->role !== 'Doctor' ? 'Consolidated follow-up schedule across all doctors.' : 'Your assigned follow-up appointments.' }}</p>
        </div>
        <a href="{{ route('follow-ups.index') }}" wire:navigate class="patient-button">Manage follow-ups</a>
    </div>

    <section class="patient-card mb-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2">
                <button type="button" wire:click="navigate('previous')" class="patient-button px-3" aria-label="Previous period">&larr;</button>
                <button type="button" wire:click="today" class="patient-button">Today</button>
                <button type="button" wire:click="navigate('next')" class="patient-button px-3" aria-label="Next period">&rarr;</button>
                <h2 class="ml-2 text-base font-semibold">{{ $current->setTimezone('Asia/Manila')->format('F Y') }}</h2>
            </div>
            <div class="flex flex-wrap gap-2">
                @foreach (['month' => 'Monthly', 'week' => 'Weekly', 'day' => 'Daily', 'list' => 'List'] as $key => $label)
                    <button type="button" wire:click="setView('{{ $key }}')" @class(['patient-button text-xs', 'bg-brand-pink text-white' => $view === $key])>{{ $label }}</button>
                @endforeach
            </div>
        </div>
        <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            @if (auth()->user()->role !== 'Doctor')
                <div><label class="patient-label" for="schedule-doctor">Doctor</label><select id="schedule-doctor" wire:model.live="doctorId" class="patient-input w-full"><option value="">All doctors</option>@foreach ($doctors as $doctor)<option value="{{ $doctor->user_id }}">{{ $doctor->name }}</option>@endforeach</select></div>
                <div><label class="patient-label" for="schedule-from">From</label><input id="schedule-from" type="date" wire:model.live="from" class="patient-input w-full"></div>
                <div><label class="patient-label" for="schedule-to">To</label><input id="schedule-to" type="date" wire:model.live="to" class="patient-input w-full"></div>
            @endif
            <div><label class="patient-label" for="schedule-status">Status</label><select id="schedule-status" wire:model.live="status" class="patient-input w-full"><option value="">All statuses</option><option value="Scheduled">Upcoming</option><option value="Completed">Completed</option><option value="Cancelled">Cancelled</option><option value="No Show">Missed</option></select></div>
        </div>
        @if (auth()->user()->role !== 'Doctor')
            <div class="mt-4 flex flex-wrap gap-2">
                @foreach ($doctors as $doctor)
                    <span class="rounded-full bg-blush px-3 py-1 text-xs">{{ $doctor->name }}: {{ $doctorTotals->get($doctor->user_id, 0) }}</span>
                @endforeach
            </div>
        @endif
    </section>

    <div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_320px]">
        <section class="patient-card min-w-0">
            <p wire:loading.delay class="mb-3 text-xs text-muted" wire:target="gotoPage,nextPage,previousPage,doctorId,from,to,status,navigate,today,setView,selectAppointment">Updating schedule...</p>
            @if ($view === 'list')
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs"><thead class="bg-blush"><tr><th class="p-3">Patient</th><th class="p-3">Doctor</th><th class="p-3">Date / Time</th><th class="p-3">Purpose</th><th class="p-3">Status</th></tr></thead><tbody class="divide-y divide-line">
                    @forelse ($appointments as $appointment)
                        @php($manila = $appointment->scheduled_at->setTimezone('Asia/Manila'))
                        @php($displayStatus = $appointment->status === 'Scheduled' && $manila->isPast() ? 'Missed' : ($appointment->status === 'No Show' ? 'Missed' : $appointment->status))
                        <tr wire:key="schedule-list-{{ $appointment->id }}" class="cursor-pointer hover:bg-blush" wire:click="selectAppointment({{ $appointment->id }})">
                            <td class="p-3"><p class="font-semibold">{{ $appointment->patient->first_name }} {{ $appointment->patient->last_name }}</p><p class="text-[11px] text-muted">ID {{ $appointment->patient_id }}</p></td>
                            <td class="p-3">{{ $appointment->responsibleDoctor?->name ?? 'Unassigned' }}</td><td class="whitespace-nowrap p-3">{{ $manila->format('d M Y, h:i A') }}</td><td class="p-3">{{ $appointment->purpose }}</td><td class="p-3"><span class="rounded px-2 py-1 text-[10px] font-semibold @if($displayStatus === 'Completed') bg-green-100 text-green-700 @elseif($displayStatus === 'Cancelled') bg-slate-100 text-slate-600 @elseif($displayStatus === 'Missed') bg-red-100 text-red-700 @else bg-blue-100 text-blue-700 @endif">{{ $displayStatus }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="p-8 text-center text-muted">No follow-up appointments match this schedule.</td></tr>
                    @endforelse
                    </tbody></table>
                </div>
            @else
                @php($showHeaders = $view !== 'day')
                @if ($showHeaders)
                    <div class="grid grid-cols-7 border-b border-line text-center text-[11px] font-semibold text-muted">@foreach(['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $day)<div class="p-2">{{ $day }}</div>@endforeach</div>
                @endif
                @php($dayCount = $view === 'day' ? 1 : count($calendarDays))
                <div class="@if($view === 'day') grid grid-cols-1 @else grid grid-cols-7 @endif">
                    @if ($view === 'day')
                        @php($days = [$start])
                    @else
                        @php($days = $calendarDays)
                    @endif
                    @foreach ($days as $day)
                        @php($dayAppointments = $appointments->filter(fn ($appointment) => $appointment->scheduled_at->setTimezone('Asia/Manila')->toDateString() === $day->toDateString()))
                        <div @class(['min-h-28 border-b border-r border-line p-2', 'bg-blush/40' => $day->toDateString() === now('Asia/Manila')->toDateString(), 'min-h-96' => $view === 'day'])>
                            <p class="text-xs font-semibold">{{ $day->format('d') }} <span class="text-muted">{{ $day->format('M') }}</span></p>
                            @foreach ($dayAppointments as $appointment)
                                @php($manila = $appointment->scheduled_at->setTimezone('Asia/Manila'))
                                @php($displayStatus = $appointment->status === 'Scheduled' && $manila->isPast() ? 'Missed' : ($appointment->status === 'No Show' ? 'Missed' : $appointment->status))
                                <button type="button" wire:click="selectAppointment({{ $appointment->id }})" @class(['mt-2 block w-full rounded border-l-4 p-2 text-left text-[11px]', 'border-blue-400 bg-blue-50' => $displayStatus === 'Scheduled', 'border-green-500 bg-green-50' => $displayStatus === 'Completed', 'border-slate-400 bg-slate-50' => $displayStatus === 'Cancelled', 'border-red-500 bg-red-50' => $displayStatus === 'Missed'])>
                                    <span class="font-semibold">{{ $manila->format('h:i A') }}</span>
                                    <span class="block truncate">{{ $appointment->patient->first_name }} {{ $appointment->patient->last_name }}</span>
                                    <span class="block truncate text-muted">{{ $appointment->purpose }}</span>
                                </button>
                            @endforeach
                            @if ($dayAppointments->isEmpty())<p class="mt-3 text-[10px] text-muted">No follow-ups</p>@endif
                        </div>
                    @endforeach
                </div>
            @endif
        </section>

        <aside class="patient-card">
            @if ($selected)
                <div class="flex items-start justify-between gap-2"><h2 class="text-base font-semibold">Appointment details</h2><button type="button" wire:click="$set('selectedId', null)" class="text-lg leading-none text-muted" aria-label="Close details">&times;</button></div>
                @php($manila = $selected->scheduled_at->setTimezone('Asia/Manila'))
                @php($displayStatus = $selected->status === 'Scheduled' && $manila->isPast() ? 'Missed' : ($selected->status === 'No Show' ? 'Missed' : $selected->status))
                <dl class="mt-4 space-y-3 text-xs"><div><dt class="text-muted">Patient</dt><dd class="mt-1 font-semibold">{{ $selected->patient->first_name }} {{ $selected->patient->middle_name }} {{ $selected->patient->last_name }}</dd></div><div><dt class="text-muted">Patient ID</dt><dd class="mt-1">{{ $selected->patient_id }}</dd></div><div><dt class="text-muted">Doctor</dt><dd class="mt-1">{{ $selected->responsibleDoctor?->name ?? 'Unassigned' }}</dd></div><div><dt class="text-muted">Date and time</dt><dd class="mt-1">{{ $manila->format('d M Y, h:i A') }}</dd></div><div><dt class="text-muted">Reason / purpose</dt><dd class="mt-1">{{ $selected->purpose }}</dd></div><div><dt class="text-muted">Status</dt><dd class="mt-1">{{ $displayStatus }}</dd></div></dl>
                <a href="{{ route('follow-ups.index') }}" wire:navigate class="patient-button mt-5 block text-center text-xs">Open in Follow-ups</a>
            @else
                <h2 class="text-base font-semibold">Appointment details</h2><p class="mt-3 text-xs text-muted">Select an appointment to view patient, doctor, schedule, and status details.</p>
            @endif
        </aside>
    </div>
</div>
