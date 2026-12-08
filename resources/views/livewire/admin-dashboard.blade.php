<div class="mx-auto w-full max-w-[1600px] space-y-7 px-4 py-7 text-sm text-ink sm:px-7 lg:px-8 lg:py-8">
    <div class="flex flex-wrap items-center justify-between gap-5">
        <div>
            <span class="inline-flex rounded-md bg-[#fff0f6] px-2.5 py-1 text-[11px] font-semibold uppercase text-[#a33864]">Health center operations</span>
            <h1 class="mt-2 text-3xl font-semibold tracking-tight sm:text-4xl">Admin dashboard</h1>
            <p class="mt-2 text-muted">Welcome back, {{ explode(' ', trim(auth()->user()->name))[0] }}. Manage health center operations from one workspace.</p>
        </div>
        <div class="flex flex-wrap gap-2.5">
            <button type="button" wire:click="$refresh" wire:loading.attr="disabled" class="patient-button bg-white">
                <svg class="h-4 w-4" wire:loading.class="motion-safe:animate-spin" wire:target="$refresh" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M20 7v5h-5M20 12a8 8 0 1 0-2 5M20 7l-3-3"/></svg>
                <span wire:loading.remove wire:target="$refresh">Refresh data</span><span wire:loading wire:target="$refresh">Refreshing…</span>
            </button>
            <a href="{{ route('reports.index') }}" wire:navigate class="patient-button border-transparent bg-brand-pink hover:bg-[#f598ba]">Generate report</a>
        </div>
    </div>

    <section aria-labelledby="operations-title">
        <div class="mb-3.5 flex flex-wrap items-center justify-between gap-3">
            <h2 id="operations-title" class="text-xl font-semibold">Operations snapshot</h2>
            <p class="rounded-full border border-line bg-white px-3 py-1.5 text-xs text-muted" aria-live="polite">Live operational data · {{ $today->format('d M Y') }} · Updated {{ $today->format('h:i A') }}</p>
        </div>
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <article class="rounded-xl border border-line bg-white p-5">
                <h3 class="font-medium text-muted">Today’s arrivals</h3>
                <p class="mt-3 text-4xl font-semibold tabular-nums">{{ number_format($statistics['arrivals']) }}</p>
                <p class="mt-3 text-xs text-muted">{{ $statistics['completed'] }} completed · {{ $statistics['assessment'] + $statistics['consultation'] }} in progress</p>
            </article>
            <article class="rounded-xl border border-[#f1cee0] bg-[#fffafd] p-5">
                <h3 class="font-medium text-muted">Patients waiting</h3>
                <p class="mt-3 text-4xl font-semibold tabular-nums text-[#a33864]">{{ number_format($statistics['waiting']) }}</p>
                <p class="mt-3 text-xs text-muted">{{ $statistics['assessment'] }} in assessment · {{ $statistics['consultation'] }} in general check-up</p>
            </article>
            <article class="rounded-xl border border-line bg-white p-5">
                <h3 class="font-medium text-muted">Follow-ups today</h3>
                <p class="mt-3 text-4xl font-semibold tabular-nums">{{ number_format($statistics['followUps']) }}</p>
                <p class="mt-3 text-xs text-muted">{{ $statistics['delivered'] }} with SMS delivered · {{ $statistics['followUps'] - $statistics['delivered'] }} without delivered SMS</p>
            </article>
            <article class="rounded-xl border border-line bg-white p-5">
                <h3 class="font-medium text-muted">Active staff accounts</h3>
                <p class="mt-3 text-4xl font-semibold tabular-nums">{{ $statistics['activeStaff'] }} / {{ $statistics['totalStaff'] }}</p>
                <p class="mt-3 text-xs text-muted">{{ $statistics['totalStaff'] - $statistics['activeStaff'] }} inactive accounts · Role-based access</p>
            </article>
        </div>
    </section>

    <section aria-labelledby="modules-title">
        <h2 id="modules-title" class="text-xl font-semibold">Administration modules</h2>
        <p class="mt-1 text-muted">Select a module to view its records and available actions.</p>
        @php
            $modules = [
                ['title' => 'Patient records', 'description' => 'Search patient profiles, review records and update demographic details.', 'route' => 'patients.index', 'action' => 'Open records', 'icon' => 'M7 3h7l4 4v14H5V3h2m7 0v5h4M8 12h7m-7 4h5'],
                ['title' => 'Queue management', 'description' => 'Monitor patient flow, service stages and senior / PWD priority.', 'route' => 'queues.index', 'action' => 'Manage queue', 'icon' => 'M8 6h12M8 12h12M8 18h12M3 6h.01M3 12h.01M3 18h.01'],
                ['title' => 'Registration', 'description' => 'Create verified patient profiles and generate healthcare IDs.', 'route' => 'patient.information-form', 'action' => 'Register patient', 'icon' => 'M15 21H3v-3a6 6 0 0 1 12 0v3M18 8v6m-3-3h6M12 6a3 3 0 1 1-6 0 3 3 0 0 1 6 0'],
                ['title' => 'Follow-up checkup', 'description' => 'Manage checkup schedules and follow-up SMS delivery.', 'route' => 'follow-ups.index', 'action' => 'View follow-ups', 'icon' => 'M8 2v5m8-5v5M3 10h18M3 5h18v16H3V5m5 10 3 3 5-5'],
                ['title' => 'Accounts management', 'description' => 'Create staff accounts, assign roles and manage account status.', 'route' => 'users-roles.index', 'action' => 'Manage accounts', 'icon' => 'M12 7a3 3 0 1 1-6 0 3 3 0 0 1 6 0M3 20v-3a6 6 0 0 1 9-5m3 3 2-1 3 1v3l-3 3-3-3v-3'],
                ['title' => 'Reports & analytics', 'description' => 'Filter reports by type and period, then export, print or download.', 'route' => 'reports.index', 'action' => 'Open reports', 'icon' => 'M4 3v18h17M8 16v-5m5 5V6m5 10V9'],
            ];
        @endphp
        <div class="mt-4 grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            @foreach ($modules as $module)
                <a href="{{ route($module['route']) }}" wire:navigate class="group flex min-h-[154px] flex-col rounded-xl border border-line bg-white p-[18px] transition-colors hover:border-[#dfaec4] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pink-400">
                    <div class="flex items-center gap-3">
                        <span @class(['flex h-9 w-9 shrink-0 items-center justify-center rounded-lg', 'bg-[#fff0f6] text-[#a33864]' => $module['title'] === 'Registration', 'bg-[#eaf5fb] text-[#326c88]' => $module['title'] !== 'Registration'])>
                            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $module['icon'] }}"/></svg>
                        </span>
                        <h3 class="text-lg font-semibold">{{ $module['title'] }}</h3>
                    </div>
                    <p class="mb-3 mt-2.5 leading-relaxed text-muted">{{ $module['description'] }}</p>
                    <span @class(['mt-auto inline-flex items-center gap-2 font-semibold', 'text-[#a33864]' => $module['title'] === 'Registration', 'text-[#326c88]' => $module['title'] !== 'Registration'])>{{ $module['action'] }} <span aria-hidden="true" class="text-xl leading-none text-ink transition-transform group-hover:translate-x-1 motion-reduce:transform-none">→</span></span>
                </a>
            @endforeach
        </div>
    </section>

    <section class="patient-card" aria-labelledby="records-title">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 id="records-title" class="text-xl font-semibold">Patient record management</h2>
                <p class="mt-1 text-muted">Search and view patient data, then choose an authorized record action.</p>
            </div>
            <a href="{{ route('patient.information-form') }}" wire:navigate class="patient-button border-transparent bg-brand-pink hover:bg-[#f598ba]">Add record</a>
        </div>
        <form wire:submit="$refresh" class="mt-6 flex flex-wrap items-end gap-3">
            <div class="min-w-0 flex-1 basis-72">
                <label for="admin-patient-search" class="patient-label">Search patient name or ID</label>
                <input id="admin-patient-search" type="search" wire:model.live.debounce.300ms="search" class="patient-input w-full">
            </div>
            <div class="min-w-0 flex-1 basis-48 sm:max-w-xs">
                <label for="admin-record-state" class="patient-label">Record state</label>
                <select id="admin-record-state" wire:model.live="recordStatus" class="patient-input w-full">
                    <option value="">All records</option>
                    @foreach ($recordStatuses as $status)
                        <option value="{{ $status }}">{{ $status }} records</option>
                    @endforeach
                </select>
            </div>
            <a href="{{ route('patients.index') }}" wire:navigate class="patient-button">All patient records</a>
        </form>
        <div class="mt-4 overflow-x-auto" tabindex="0" role="region" aria-label="Patient records table">
            <table class="w-full min-w-[640px] text-left">
                <thead class="bg-[#f5f7fa] text-xs text-muted"><tr><th scope="col" class="rounded-l-lg px-4 py-3 font-semibold">Patient / Record ID</th><th scope="col" class="px-4 py-3 font-semibold">Last visit</th><th scope="col" class="px-4 py-3 font-semibold">Status</th><th scope="col" class="rounded-r-lg px-4 py-3 font-semibold">Actions</th></tr></thead>
                <tbody class="divide-y divide-line border-b border-line" wire:loading.class="opacity-50" wire:target="search,recordStatus">
                    @forelse ($patients as $patient)
                        @php
                            $lastVisit = max($patient->vital_signs_max_recorded_at ?? '', $patient->medical_records_max_consultation_date ?? '');
                        @endphp
                        <tr wire:key="admin-patient-{{ $patient->patient_id }}">
                            <td class="px-4 py-3.5"><p class="font-semibold">{{ trim(implode(' ', array_filter([$patient->first_name, $patient->middle_name, $patient->last_name]))) }}</p><p class="mt-0.5 text-xs text-muted">{{ $patient->patient_id }}</p></td>
                            <td class="px-4 py-3.5 text-muted">{{ $lastVisit ? \Illuminate\Support\Carbon::parse($lastVisit)->format('d M Y') : 'No visits yet' }}</td>
                            <td class="px-4 py-3.5"><span class="rounded-full bg-[#eaf5fb] px-3 py-1 text-xs font-medium text-[#326c88]">{{ $patient->status ?: 'Not specified' }}</span></td>
                            <td class="px-4 py-3.5"><div class="flex gap-2"><a href="{{ route('medical-records.index', ['patient_id' => $patient->patient_id]) }}" wire:navigate class="patient-button !min-h-8 px-3 py-1.5 text-xs" aria-label="View records for {{ $patient->first_name }} {{ $patient->last_name }}">View</a><a href="{{ route('patients.edit', $patient) }}" wire:navigate class="patient-button !min-h-8 px-3 py-1.5 text-xs" aria-label="Update {{ $patient->first_name }} {{ $patient->last_name }}">Update</a></div></td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-4 py-10 text-center text-muted">{{ trim($search) !== '' ? 'No patients match your search.' : 'No patient records in this state.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-[#fff0f7] p-3 text-xs leading-relaxed">
            <p>Showing up to 3 matching records. Open the patient directory to browse all records and available actions.</p>
            <a href="{{ route('patients.index') }}" wire:navigate class="patient-button shrink-0 bg-white px-3 py-2 text-xs">Open directory</a>
        </div>
    </section>

    <div class="grid gap-4 lg:grid-cols-2">
        <section class="patient-card" aria-labelledby="activity-title">
            <h2 id="activity-title" class="text-xl font-semibold">Recent administrative activity</h2>
            <div class="mt-3 divide-y divide-line">
                @forelse ($recentActivity as $activity)
                    <article class="flex gap-5 py-3">
                        <time class="w-[74px] shrink-0 pt-0.5 text-xs font-semibold text-[#326c88]" datetime="{{ $activity->created_at->toIso8601String() }}" title="{{ $activity->created_at->setTimezone('Asia/Manila')->format('d M Y, h:i A') }}">{{ $activity->created_at->setTimezone('Asia/Manila')->format('h:i A') }}</time>
                        <div class="min-w-0"><h3 class="font-semibold">{{ $activity->module }} · {{ ucfirst(strtolower($activity->action)) }}</h3><p class="mt-1 break-words text-xs leading-relaxed text-muted">{{ $activity->user?->name ?? 'System' }} · {{ $activity->record_description ?: 'Record '.$activity->record_id }}</p></div>
                    </article>
                @empty
                    <p class="py-6 text-muted">No administrative activity recorded yet.</p>
                @endforelse
            </div>
            <a href="{{ route('audit-logs.index') }}" wire:navigate class="patient-button mt-3">View audit logs</a>
        </section>
        <section class="patient-card !border-[#f0dce6] !bg-[#fffafd]" aria-labelledby="safety-title">
            <h2 id="safety-title" class="text-xl font-semibold">Record safety &amp; oversight</h2>
            <dl class="mt-4 space-y-3">
                <div><dt class="font-semibold">Protect patient information</dt><dd class="mt-1 text-xs leading-relaxed text-muted">Access to patient records and administrative actions is controlled by staff roles.</dd></div>
                <div><dt class="font-semibold">Maintain traceability</dt><dd class="mt-1 text-xs leading-relaxed text-muted">Record changes are captured in the audit trail for authorized review.</dd></div>
                <div><dt class="font-semibold">Preserve finalized clinical notes</dt><dd class="mt-1 text-xs leading-relaxed text-muted">Corrections to finalized notes follow the authorized clinical addendum workflow.</dd></div>
            </dl>
            <a href="{{ route('audit-logs.index') }}" wire:navigate class="patient-button mt-4 border-transparent bg-[#eaf5fb] text-[#326c88] hover:bg-[#dceef8]">Audit logs &amp; oversight</a>
        </section>
    </div>
</div>
