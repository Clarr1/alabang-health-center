<x-app-layout>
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
                <a href="{{ route('doctors-consultation.index') }}" wire:navigate class="patient-button">Doctor's Consultation</a>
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
</x-app-layout>
