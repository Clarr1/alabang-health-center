@php
    $patientFields = [
        'Patient ID' => $patient->patient_id,
        'First name' => $patient->effectiveValue('first_name'),
        'Middle name' => $patient->effectiveValue('middle_name'),
        'Last name' => $patient->effectiveValue('last_name'),
        'Birthdate' => $patient->effectiveValue('birthdate'),
        'Age' => $patient->age,
        'Sex' => $patient->effectiveValue('sex'),
        'Address' => $patient->effectiveValue('address'),
        'Contact number' => $patient->effectiveValue('contact_number'),
        'Emergency contact' => $patient->emergencyContactName() ?: $patient->emergency_contact,
        'Registration date' => $patient->registration_date,
        'Status' => $patient->status,
        'Created' => $patient->created_at?->timezone('Asia/Manila')->format('M j, Y g:i A'),
        'Last updated' => $patient->updated_at?->timezone('Asia/Manila')->format('M j, Y g:i A'),
    ];
@endphp

<div wire:poll.60s x-data="{
        activeTab: 'visits',
        selectTab(tab) { this.activeTab = tab; this.$nextTick(() => this.$refs[tab + 'Tab'].focus()) },
        moveTab(offset) { const tabs = ['visits', 'vitals', 'followups']; this.selectTab(tabs[(tabs.indexOf(this.activeTab) + offset + tabs.length) % tabs.length]) }
     }" @class(['relative mx-auto max-w-[1440px] text-ink', 'px-4 py-7 sm:px-7 lg:px-8 lg:py-8' => ! $embedded])>
    @php
        $patientSex = strtolower(trim((string) $patient->effectiveValue('sex')));
        $latestVital = $patient->vitalSigns->first();
        $latestVisit = $patient->medicalRecords->first();
        $followUps = $patient->medicalRecords->whereNotNull('follow_up_date')->sortByDesc('follow_up_date');
    @endphp
    <img src="{{ asset('images/barangay-alabang.png') }}" alt="" aria-hidden="true" class="pointer-events-none absolute right-4 top-5 w-[440px] max-w-[70%] rounded-full opacity-[0.035]">
    @if ($familyHouseholdId !== null && ! $embedded && ! $familyMedicalContext && auth()->user()->can('queue-view'))
        <nav aria-label="Breadcrumb" class="relative mb-4 text-xs text-muted"><ol class="flex flex-wrap gap-2"><li><a href="{{ route('patients.index') }}" wire:navigate>Patient Record</a></li><li>/</li><li><a href="{{ route('families.index') }}" wire:navigate>Family Records</a></li><li>/</li><li><a href="{{ $backUrl }}" wire:navigate>{{ $patient->household->label }} ({{ $patient->household->family_number }})</a></li><li>/</li><li aria-current="page">{{ $patient->first_name }} {{ $patient->last_name }}</li></ol></nav>
    @endif
    <div class="relative mb-6 flex flex-wrap items-start justify-between gap-4">
        <div>
            @if ($embedded)<h3 class="text-xl font-semibold tracking-tight">Patient medical record</h3>@else<h1 class="text-2xl font-semibold tracking-tight sm:text-[28px]">{{ $fullHistory ? 'Full medical history' : 'Patient medical record' }}</h1>@endif
            <p class="mt-2 text-sm text-muted">Longitudinal history &middot; Access restricted to care-related work.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ $backUrl }}" wire:navigate class="patient-button bg-white text-xs">{{ $familyMedicalContext ? 'Back to family medical records' : ($fullHistory ? 'Back to patient medical record' : ($familyHouseholdId === null || auth()->user()->cannot('queue-view') ? 'Back to Medical Records' : 'Back to Family Record')) }}</a>
            @if ($familyHouseholdId === null && $patient->household && auth()->user()->can('queue-view'))
                <a href="{{ route('families.show', $patient->household) }}" wire:navigate class="patient-button bg-white text-xs">View Family Record &middot; {{ $patient->household->family_number }}</a>
            @endif
        </div>
    </div>

    <section class="patient-card relative mb-5 flex flex-wrap items-center justify-between gap-5 !py-5" aria-label="Patient summary">
        <div class="flex min-w-0 items-center gap-4">
            <x-patient-avatar :sex="$patient->effectiveValue('sex')" class="h-16 w-16 sm:h-20 sm:w-20" />
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
                    <h2 class="break-words text-lg font-semibold tracking-tight sm:text-xl">{{ trim(implode(' ', array_filter([$patient->effectiveValue('first_name'), $patient->effectiveValue('middle_name'), $patient->effectiveValue('last_name')]))) }}</h2>
                    <span @class(['rounded-full px-3 py-1 text-[10px] font-medium', 'bg-[#e8f5ee] text-[#216847]' => $patient->status === 'Active', 'bg-slate-100 text-muted' => $patient->status !== 'Active'])>{{ filled($patient->status) ? $patient->status : 'Not provided.' }}</span>
                </div>
                <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-[11px] text-muted">
                    <span class="rounded bg-[#f6f7fa] px-3 py-1 font-medium text-ink">Patient #{{ $patient->patient_id }}</span>
                    <span class="inline-flex items-center gap-1.5 text-ink">
                        @if (in_array($patientSex, ['male', 'female'], true))
                            <svg class="h-4 w-4 text-[#6483a5]" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7">
                                @if ($patientSex === 'male')<circle cx="9" cy="15" r="6"/><path stroke-linecap="round" stroke-linejoin="round" d="m13 11 7-7m-6 0h6v6"/>@else<circle cx="12" cy="8" r="6"/><path stroke-linecap="round" d="M12 14v8m-4-4h8"/>@endif
                            </svg>
                        @endif
                        {{ $patient->effectiveValue('sex') ?: 'Not provided.' }}
                    </span>
                    <span class="border-l border-line pl-4">{{ $patient->age }} years</span>
                    <time class="border-l border-line pl-4" datetime="{{ $patient->effectiveValue('birthdate') }}">{{ \Illuminate\Support\Carbon::parse($patient->effectiveValue('birthdate'))->format('d M Y') }}</time>
                </div>
            </div>
        </div>
        @if ($latestQueue)
            <div class="w-full border-t border-line pt-4 text-[11px] sm:w-auto sm:min-w-56 sm:border-l sm:border-t-0 sm:pl-5 sm:pt-0">
                <div class="flex items-center justify-between gap-6"><span class="text-muted">Latest queue</span><span class="rounded-lg bg-[#fff2f7] px-5 py-1 text-xl font-semibold text-[#a33864]">{{ $latestQueue->formattedQueueNumber() }}</span></div>
                <p class="mt-3 flex items-center gap-2 text-muted"><svg class="h-3.5 w-3.5" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>{{ $latestQueue->queue_date->format('d M Y') }} &middot; {{ $latestQueue->created_at->timezone('Asia/Manila')->format('h:i A') }}</p>
            </div>
        @endif
    </section>

    <div class="relative grid items-start gap-5">
        @unless ($fullHistory)
        <aside class="grid min-w-0 items-stretch gap-5 lg:grid-cols-[minmax(0,1.8fr)_minmax(0,1fr)]" aria-label="Patient demographics and relevant history">
            <section class="patient-card" aria-labelledby="demographic-overview-title">
                <h2 id="demographic-overview-title" class="text-sm font-semibold">Demographic overview</h2>
                <p class="mt-5 flex items-start gap-2 text-xs leading-relaxed"><svg class="mt-0.5 h-4 w-4 shrink-0 text-muted" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M19 10c0 5-7 11-7 11S5 15 5 10a7 7 0 0 1 14 0Z"/><circle cx="12" cy="10" r="2.5"/></svg><span class="whitespace-pre-line break-words">{{ filled($patient->effectiveValue('address')) ? $patient->effectiveValue('address') : 'Not provided.' }}</span></p>
                <dl class="mt-6 grid gap-5 text-xs sm:grid-cols-3">
                    <div><dt class="text-[11px] text-muted">Mobile</dt><dd class="mt-1 break-words">{{ filled($patient->effectiveValue('contact_number')) ? $patient->effectiveValue('contact_number') : 'Not provided.' }}</dd></div>
                    <div><dt class="text-[11px] text-muted">Emergency contact</dt><dd class="mt-1 whitespace-pre-line break-words">{{ filled($patient->emergencyContactName()) ? $patient->emergencyContactName() : (filled($patient->emergency_contact) ? $patient->emergency_contact : 'Not provided.') }}</dd></div>
                    <div><dt class="text-[11px] text-muted">Registered</dt><dd class="mt-1"><time datetime="{{ $patient->registration_date }}">{{ $patient->registration_date ? \Illuminate\Support\Carbon::parse($patient->registration_date)->format('d M Y') : 'Not provided.' }}</time></dd></div>
                </dl>
                <details wire:ignore.self class="mt-7 border-t border-line pt-4">
                    <summary class="cursor-pointer text-xs font-semibold focus-visible:outline-pink-400">Patient Information</summary>
                    <dl class="mt-4 grid gap-3 text-xs sm:grid-cols-2 xl:grid-cols-3">
                        @foreach ($patientFields as $label => $value)
                            <div class="min-w-0"><dt class="text-[11px] text-muted">{{ $label }}</dt><dd class="mt-1 whitespace-pre-line break-words">{{ filled($value) ? $value : 'Not provided.' }}</dd></div>
                        @endforeach
                    </dl>
                </details>
            </section>
            <section class="patient-card" aria-labelledby="relevant-history-title">
                <h2 id="relevant-history-title" class="text-sm font-semibold">Relevant history</h2>
                <p class="mt-4 text-[11px] leading-relaxed text-muted">Reported conditions and registration history are available in the patient registration profile below.</p>
                @if ($latestVisit)
                    <div class="mt-4 rounded-lg bg-[#fff3f8] px-3 py-3"><p class="text-[10px] font-medium text-[#a33864]">Previous visit</p><div class="mt-1 flex flex-wrap items-baseline justify-between gap-2"><p class="min-w-0 break-words text-xs">{{ $latestVisit->effectiveValue('diagnosis') ?: 'Not provided.' }}</p><time class="shrink-0 text-[10px] text-muted" datetime="{{ $latestVisit->consultation_date?->toDateString() }}">{{ $latestVisit->consultation_date?->format('d M Y') ?: 'Not provided.' }}</time></div></div>
                @else
                    <p class="mt-4 text-xs text-muted">No medical records found.</p>
                @endif
                <p class="mt-4 text-[11px] leading-relaxed text-muted">Review the saved visits for documented history. New general check-ups begin from today's general check-up queue.</p>
            </section>
        </aside>
        @endunless

        <div class="min-w-0">
            @unless ($fullHistory)
            <section class="patient-card" aria-labelledby="latest-vitals-title">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="latest-vitals-title" class="text-sm font-semibold">Latest vital signs</h2>
                    @if ($latestVital)<p class="flex items-center gap-2 text-[11px] text-muted"><svg class="h-3.5 w-3.5 shrink-0" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>{{ $latestVital->recorded_at?->timezone('Asia/Manila')->format('d M Y, h:i A') ?: 'Not provided.' }} &middot; {{ $latestVital->recordedBy?->name ?: 'Not provided.' }}</p>@endif
                </div>
                @if ($latestVital)
                    <dl class="mt-6 grid gap-3 sm:grid-cols-3">
                        @foreach ([['Blood pressure (BP)', $latestVital->blood_pressure, 'mmHg', 'M20 5c-3-3-6-1-8 1-2-2-5-4-8-1-5 5 3 11 8 15 5-4 13-10 8-15ZM4 12h4l2-3 3 6 2-3h5'], ['Temperature', $latestVital->temperature, '?C', 'M9 14V5a3 3 0 0 1 6 0v9a5 5 0 1 1-6 0Zm3-7v11'], ['Pulse', $latestVital->pulse_rate, 'bpm', 'M2 12h5l3-8 4 16 3-8h5']] as [$label, $value, $unit, $iconPath])
                            <div class="flex min-w-0 items-center gap-3 rounded-lg bg-[#f6f7fa] px-4 py-4">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-white text-[#a33864]" aria-hidden="true"><svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $iconPath }}"/></svg></span>
                                <div class="min-w-0"><dt class="text-[11px] text-muted">{{ $label }}</dt><dd class="mt-1 break-words">@if (filled($value))<span class="text-xl font-semibold">{{ $value }}</span> <span class="text-[10px] text-muted">{{ $unit }}</span>@else<span class="text-sm text-muted">Not provided.</span>@endif</dd></div>
                            </div>
                        @endforeach
                    </dl>
                    <dl class="mt-5 grid grid-cols-2 gap-x-5 gap-y-4 text-xs sm:grid-cols-4">
                        @foreach ([['Respiratory rate (RR)', $latestVital->respiratory_rate, 'breaths/min'], ['Height', $latestVital->height, 'cm'], ['Weight', $latestVital->weight, 'kg'], ['BMI', $latestVital->bmi, '']] as [$label, $value, $unit])
                            <div class="min-w-0 border-l border-line pl-4 first:border-l-0 first:pl-0"><dt class="text-[10px] text-muted">{{ $label }}</dt><dd class="mt-1 break-words">{{ filled($value) ? trim($value.' '.$unit) : 'Not provided.' }}</dd></div>
                        @endforeach
                    </dl>
                @else
                    <p class="mt-4 text-xs text-muted">No vital signs recorded.</p>
                @endif
            </section>

            <div role="tablist" aria-label="Patient record history" class="mt-5 flex gap-5 border-b border-line text-xs"
                 x-on:keydown.right.prevent="moveTab(1)" x-on:keydown.left.prevent="moveTab(-1)"
                 x-on:keydown.home.prevent="selectTab('visits')" x-on:keydown.end.prevent="selectTab('followups')">
                <button x-ref="visitsTab" id="record-visits-tab" type="button" role="tab" aria-controls="record-visits-panel" x-bind:aria-selected="activeTab === 'visits'" x-bind:tabindex="activeTab === 'visits' ? 0 : -1" x-on:click="selectTab('visits')" x-bind:class="activeTab === 'visits' ? 'border-brand-blue text-ink' : 'border-transparent text-muted'" class="-mb-px border-b-2 py-3 font-medium focus-visible:outline-pink-400">Visits</button>
                <button x-ref="vitalsTab" id="record-vitals-tab" type="button" role="tab" aria-controls="record-vitals-panel" x-bind:aria-selected="activeTab === 'vitals'" x-bind:tabindex="activeTab === 'vitals' ? 0 : -1" x-on:click="selectTab('vitals')" x-bind:class="activeTab === 'vitals' ? 'border-brand-blue text-ink' : 'border-transparent text-muted'" class="-mb-px border-b-2 py-3 font-medium focus-visible:outline-pink-400">Vitals</button>
                <button x-ref="followupsTab" id="record-followups-tab" type="button" role="tab" aria-controls="record-followups-panel" x-bind:aria-selected="activeTab === 'followups'" x-bind:tabindex="activeTab === 'followups' ? 0 : -1" x-on:click="selectTab('followups')" x-bind:class="activeTab === 'followups' ? 'border-brand-blue text-ink' : 'border-transparent text-muted'" class="-mb-px border-b-2 py-3 font-medium focus-visible:outline-pink-400">Follow-ups</button>
            </div>

            @endunless
            <section x-show="activeTab === 'visits'" id="record-visits-panel" role="{{ $fullHistory ? 'region' : 'tabpanel' }}" aria-labelledby="{{ $fullHistory ? 'medical-history-title' : 'record-visits-tab' }}" @class(['patient-card', 'mt-5' => ! $fullHistory])>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-3">
                        <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-[#fff2f7] text-[#a33864]" aria-hidden="true"><svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path stroke-linejoin="round" d="M14 3H6v18h12V7l-4-4Zm0 0v5h4M9 12h6m-6 4h4"/></svg></span>
                        <h2 id="medical-history-title" class="text-xl font-semibold tracking-tight sm:text-2xl">Medical history</h2>
                    </div>
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="rounded-full bg-[#f6f7fa] px-4 py-2 text-[11px] font-medium">{{ $encounters->count() }} {{ $encounters->contains(fn ($visit) => ! $visit instanceof \App\Models\MedicalRecord) ? 'encounters' : ($encounters->count() === 1 ? 'general check-up' : 'general check-ups') }}</span>
                    </div>
                </div>
                @if ($addendumSuccessMessage)
                    <div class="mt-3 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-xs text-green-800" role="status">{{ $addendumSuccessMessage }}</div>
                @endif
                <p class="mt-5 flex items-start gap-3 rounded-lg bg-[#f6f7fa] px-3 py-3 text-xs leading-relaxed text-muted">
                    <svg class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="5" y="10" width="14" height="11" rx="2"/><path stroke-linecap="round" d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2"/></svg>
                    <span>Original general check-ups are immutable. Supplementary addendums are shown separately.</span>
                </p>
                <div class="mt-6 flex items-center justify-between gap-3">
                    <label class="text-sm font-semibold">Service
                        <select wire:model.live="serviceFilter" class="ml-2 rounded-lg border-line text-sm">
                            <option value="">All Services</option>
                            @foreach (\App\Models\Queue::SERVICES as $service)<option value="{{ $service }}">{{ \App\Models\Queue::serviceLabel($service) }}</option>@endforeach
                        </select>
                    </label>
                    <span class="inline-flex items-center gap-2 text-xs text-muted"><svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path stroke-linecap="round" stroke-linejoin="round" d="M7 4v16m-3-3 3 3 3-3m3-12h7m-7 5h5m-5 5h3"/></svg>Newest first</span>
                </div>
                <div class="mt-6 space-y-6">
                    @forelse ($visibleEncounters as $record)
                        @if (! $record instanceof \App\Models\MedicalRecord)
                            @include('medical-records.service-history-entry', ['record' => $record])
                            @continue
                        @endif
                        <article wire:key="consultation-row-{{ $record->medical_record_id }}" aria-labelledby="consultation-title-{{ $record->medical_record_id }}" class="min-w-0 space-y-5">
                            <div class="overflow-hidden rounded-xl border border-line bg-white">
                                <div class="p-4 sm:p-5">
                                    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-line pb-5">
                                        <div class="flex w-full min-w-0 items-start gap-4 sm:w-auto sm:flex-1">
                                            <div class="flex h-16 w-16 shrink-0 items-center justify-center rounded-xl bg-[#fff2f7] text-[#a33864]">
                                                @if ($record->consultation_date)
                                                    <time datetime="{{ $record->consultation_date->toDateString() }}" class="text-center"><span class="block text-2xl font-semibold leading-none">{{ $record->consultation_date->format('d') }}</span><span class="mt-1 block text-[9px] font-medium uppercase tracking-wide">{{ $record->consultation_date->format('M Y') }}</span></time>
                                                @else
                                                    <span class="text-center text-[10px]">Date not provided</span>
                                                @endif
                                            </div>
                                            <div class="min-w-0 pt-1">
                                                <p class="mb-2 text-xs font-semibold text-muted">General Check-up @if ($record->queue) &middot; Queue {{ $record->queue->formattedQueueNumber() }} @endif</p>
                                                <h4 id="consultation-title-{{ $record->medical_record_id }}" class="break-words text-lg font-semibold leading-snug sm:text-xl">{{ filled($record->effectiveValue('diagnosis')) ? $record->effectiveValue('diagnosis') : 'Not provided.' }}</h4>
                                                <p class="mt-2 text-xs leading-relaxed text-muted">{{ $record->handledBy?->name ?: 'Not provided.' }} &middot; Saved {{ $record->created_at?->timezone('Asia/Manila')->format('d M Y') ?: 'Not provided.' }}</p>
                                            </div>
                                        </div>
                                        <span @class(['ml-auto inline-flex shrink-0 items-center gap-2 rounded-full px-3 py-1.5 text-[11px] font-medium', 'bg-[#e8f5ee] text-[#216847]' => $record->queue?->status === 'Completed', 'bg-[#f6f7fa] text-muted' => $record->queue?->status !== 'Completed'])>
                                            <svg class="h-3.5 w-3.5" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" stroke-linejoin="round" d="m8 12 3 3 5-6"/></svg>
                                            {{ $record->queue?->status === 'Completed' ? 'Finalized' : 'Saved' }}
                                        </span>
                                    </div>
                                    <dl class="mt-5 grid gap-x-8 gap-y-5 text-sm sm:grid-cols-2">
                                        <div class="min-w-0"><dt class="text-[11px] text-muted">Chief complaint</dt><dd class="mt-1 whitespace-pre-line break-words leading-relaxed">{{ filled($record->effectiveValue('chief_complaint')) ? $record->effectiveValue('chief_complaint') : ($record->effectiveValue('consultation_notes') ?: 'Not provided.') }}</dd></div>
                                        <div class="min-w-0">
                                            <dt class="text-[11px] text-muted">Symptoms</dt>
                                            <dd class="mt-1.5">
                                                @php $historySymptoms = $record->effectiveValue('symptoms', implode(', ', $record->symptomNames())); @endphp
                                                @if (filled($historySymptoms))
                                                    <ul class="flex flex-wrap gap-2" aria-label="Recorded symptoms">
                                                        @foreach (array_filter(array_map('trim', explode(',', $historySymptoms))) as $symptom)
                                                            <li class="max-w-full break-words rounded-md bg-[#fff2f7] px-2.5 py-1 text-[11px] text-[#a33864]">{{ $symptom }}</li>
                                                        @endforeach
                                                    </ul>
                                                @else
                                                    <span class="text-muted">Not recorded</span>
                                                @endif
                                            </dd>
                                        </div>
                                        <div class="min-w-0"><dt class="text-[11px] text-muted">Prescription</dt><dd @class(['mt-1 whitespace-pre-line break-words leading-relaxed', 'text-muted' => blank($record->effectiveValue('prescription'))])>{{ $record->digitalPrescription ? 'Saved digital prescription' : (filled($record->effectiveValue('prescription')) ? $record->effectiveValue('prescription') : 'Not provided.') }}</dd><x-prescription-links :record="$record" /></div>
                                        <div class="min-w-0"><dt class="text-[11px] text-muted">Laboratory requests</dt><dd @class(['mt-1 whitespace-pre-line break-words leading-relaxed', 'text-muted' => blank($record->laboratory_requests)])>{{ $record->laboratory_requests ?: 'Not recorded' }}</dd></div>
                                        <div class="min-w-0 rounded-lg bg-[#f6f7fa] px-3 py-3 sm:col-span-2">
                                            <dt class="text-[11px] text-muted">Treatment / notes</dt>
                                            <dd class="mt-1 grid gap-3 text-xs leading-relaxed sm:grid-cols-2">
                                                <p class="whitespace-pre-line break-words">{{ filled($record->effectiveValue('treatment')) ? $record->effectiveValue('treatment') : 'Not provided.' }}</p>
                                                <p class="whitespace-pre-line break-words text-muted">{{ filled($record->effectiveValue('consultation_notes')) ? $record->effectiveValue('consultation_notes') : 'Not provided.' }}</p>
                                            </dd>
                                        </div>
                                    </dl>
                                </div>
                            <div class="flex flex-wrap items-center gap-3 border-t border-line px-4 py-4 sm:px-5">
                                @can('medical-records-view')
                                    <a href="{{ route('medical-records.print', ['patient' => $patient, 'record' => $record, ...($familyHouseholdId !== null ? ['familyHouseholdId' => $familyHouseholdId] : [])]) }}" target="_blank" rel="noopener noreferrer" class="patient-button mr-auto bg-white px-3 py-2 text-xs"><svg class="h-4 w-4 shrink-0" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path stroke-linejoin="round" d="M7 8V3h10v5M7 17H4V8h16v9h-3M7 14h10v7H7z"/><path stroke-linecap="round" d="M16 11h1"/></svg>Print Medical Record</a>
                                @endcan
                                <button type="button" aria-label="View All Details" x-on:click="$el.focus(); $dispatch('open-consultation-modal', { id: {{ $record->medical_record_id }} })" class="patient-button border-transparent bg-brand-pink px-4 py-2 text-xs hover:bg-pink-200"><svg class="h-4 w-4 shrink-0" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path stroke-linejoin="round" d="M14 3H6v18h12V7l-4-4Zm0 0v5h4M9 12h6m-6 4h4"/></svg>View original entry</button>
                                @can('medical-record-addendum-create')
                                    @if ($record->queue?->status === 'Completed')
                                        <button type="button" wire:click="openAddendum({{ $record->medical_record_id }})" wire:loading.attr="disabled" class="patient-button px-3 py-2 text-xs">Add Addendum</button>
                                    @endif
                                @endcan
                            </div>
                            </div>
                            <div class="rounded-xl border border-line bg-[#f6f7fa] px-4 py-3">
                                <div class="mb-1 flex items-center gap-3">
                                    <svg class="h-4 w-4 shrink-0 text-muted" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path stroke-linejoin="round" d="M14 3H6v18h12V7l-4-4Zm0 0v5h4M9 12h6m-6 4h4"/></svg>
                                    <h5 class="text-xs font-medium">Supplementary addendums</h5>
                                </div>
                                @if ($record->addendums->isEmpty())
                                    <p class="pl-7 text-xs leading-relaxed text-muted">No addendums.</p>
                                @else
                                    <details class="text-xs">
                                        @php $correctionCount = $record->addendums->where('addendum_type', 'correction')->count(); @endphp
                                        <summary class="cursor-pointer font-semibold focus-visible:outline-pink-400">
                                            @if ($correctionCount > 0)
                                                View Correction History ({{ $correctionCount }})
                                            @else
                                                View {{ $record->addendums->count() }} {{ $record->addendums->count() === 1 ? 'Addendum' : 'Addendums' }}
                                            @endif
                                        </summary>
                                        <div class="mt-3 space-y-3">
                                            @foreach ($record->addendums as $index => $addendum)
                                                <article wire:key="addendum-{{ $addendum->id }}" class="rounded-lg border border-[#dfe4ec] bg-[#fafbfc] px-4 py-3">
                                                    <h4 class="text-xs font-semibold text-ink">{{ $addendum->addendum_type === 'correction' ? 'CORRECTION ADDENDUM' : 'SUPPLEMENTARY ADDENDUM' }} #{{ $index + 1 }}</h4>
                                                    <dl class="mt-2 grid gap-2 text-xs sm:grid-cols-2">
                                                        <div><dt class="text-muted">Reason</dt><dd class="mt-1 font-medium">{{ $addendum->reason === 'Other' ? ($addendum->other_reason ?: 'Other') : $addendum->reason }}</dd></div>
                                                        <div><dt class="text-muted">Created</dt><dd class="mt-1">{{ $addendum->created_at->timezone('Asia/Manila')->format('F j, Y, g:i A') }}</dd></div>
                                                        <div class="sm:col-span-2"><dt class="text-muted">Added By</dt><dd class="mt-1">{{ $addendum->author?->name ?: 'Not provided.' }}</dd></div>
                                                        @if ($addendum->addendum_type === 'correction')
                                                            <div><dt class="text-muted">Affected Field</dt><dd class="mt-1 font-medium">{{ $addendum->corrected_field_label ?: $addendum->corrected_field }}</dd></div>
                                                            <div><dt class="text-muted">Status</dt><dd class="mt-1 font-medium">{{ ucfirst($addendum->status) }}</dd></div>
                                                            <div><dt class="text-muted">Original Value</dt><dd class="mt-1 whitespace-pre-line break-words">{{ filled($addendum->original_value) ? $addendum->original_value : 'Not provided.' }}</dd></div>
                                                            <div><dt class="text-muted">Corrected Value</dt><dd class="mt-1 whitespace-pre-line break-words">{{ $addendum->corrected_value }}</dd></div>
                                                            <div class="sm:col-span-2"><dt class="text-muted">Correction Reason</dt><dd class="mt-1 whitespace-pre-line break-words">{{ $addendum->content }}</dd></div>
                                                            <div><dt class="text-muted">Approved By</dt><dd class="mt-1">{{ $addendum->approvedBy?->name ?: ($addendum->supervisingPhysician?->name ?: 'Not required') }}</dd></div>
                                                            <div><dt class="text-muted">Approval Date</dt><dd class="mt-1">{{ $addendum->approved_at?->timezone('Asia/Manila')->format('F j, Y, g:i A') ?: 'Pending approval' }}</dd></div>
                                                            @can('medical-record-addendum-approve')
                                                                @if ($addendum->status === 'pending')
                                                                    <div class="sm:col-span-2"><button type="button" wire:click="approveCorrection({{ $addendum->id }})" wire:loading.attr="disabled" class="patient-button bg-brand-pink px-3 py-2 text-xs">Approve Correction</button> <button type="button" wire:click="rejectCorrection({{ $addendum->id }})" wire:loading.attr="disabled" class="patient-button px-3 py-2 text-xs">Reject Correction</button></div>
                                                                @endif
                                                            @endcan
                                                        @else
                                                            <div class="sm:col-span-2"><dt class="text-muted">Additional Clinical Information</dt><dd class="mt-1 whitespace-pre-line break-words">{{ $addendum->content }}</dd></div>
                                                        @endif
                                                    </dl>
                                                </article>
                                            @endforeach
                                        </div>
                                    </details>
                                @endif
                            </div>
                        </article>
                    @empty
                        <p class="rounded-xl border border-dashed border-line bg-[#f6f7fa] px-5 py-8 text-center text-sm text-muted">No medical records found.</p>
                    @endforelse
                </div>
                @unless ($fullHistory)
                    <a href="{{ route('medical-records.history', ['record' => $patient]) }}" wire:navigate class="patient-button mt-5 w-full bg-white text-xs">View full medical history <span aria-hidden="true">&rarr;</span></a>
                @endunless
            </section>

            @unless ($fullHistory)
            <section x-cloak x-show="activeTab === 'vitals'" id="record-vitals-panel" role="tabpanel" aria-labelledby="record-vitals-tab" class="patient-card mt-5">
                <h2 class="text-base font-semibold">Vital signs history</h2>
                <p class="mt-1 text-[11px] text-muted">All recorded measurements, newest first.</p>
                @if ($patient->vitalSigns->isNotEmpty())
                    <div class="mt-4 overflow-x-auto rounded-t-md" tabindex="0" role="region" aria-label="Vital signs history table, scroll horizontally for all columns">
                        <table class="w-full min-w-[850px] text-left text-xs">
                            <thead class="bg-blush text-[11px]"><tr><th scope="col" class="px-3 py-3">Recorded</th><th scope="col" class="px-3 py-3">BP (mmHg)</th><th scope="col" class="px-3 py-3">Temperature (&deg;C)</th><th scope="col" class="px-3 py-3">Pulse (bpm)</th><th scope="col" class="px-3 py-3">RR (/min)</th><th scope="col" class="px-3 py-3">Height (cm)</th><th scope="col" class="px-3 py-3">Weight (kg)</th><th scope="col" class="px-3 py-3">BMI</th><th scope="col" class="px-3 py-3">O2 Sat (%)</th><th scope="col" class="px-3 py-3">Waistline (cm)</th><th scope="col" class="px-3 py-3">Nutritional Status</th></tr></thead>
                            <tbody class="divide-y divide-line">
                                @foreach ($patient->vitalSigns as $measurement)
                                    <tr wire:key="patient-vital-{{ $measurement->vital_id }}"><td class="whitespace-nowrap px-3 py-4">{{ $measurement->recorded_at?->timezone('Asia/Manila')->format('M j, Y g:i A') ?: 'Not provided.' }}<span class="mt-1 block text-[11px] text-muted">{{ $measurement->recordedBy?->name ?: 'Not provided.' }}</span></td><td class="px-3 py-4">{{ filled($measurement->blood_pressure) ? $measurement->blood_pressure : 'Not provided.' }}</td><td class="px-3 py-4">{{ $measurement->temperature ?? 'Not provided.' }}</td><td class="px-3 py-4">{{ $measurement->pulse_rate ?? 'Not provided.' }}</td><td class="px-3 py-4">{{ $measurement->respiratory_rate ?? 'Not provided.' }}</td><td class="px-3 py-4">{{ $measurement->height ?? 'Not provided.' }}</td><td class="px-3 py-4">{{ $measurement->weight ?? 'Not provided.' }}</td><td class="px-3 py-4">{{ $measurement->bmi ?? 'Not provided.' }}</td><td class="px-3 py-4">{{ $measurement->oxygen_saturation ?? 'Not recorded' }}</td><td class="px-3 py-4">{{ $measurement->waistline ?? 'Not recorded' }}</td><td class="px-3 py-4">{{ $measurement->nutritional_status ?: 'Not recorded' }}<span class="block text-muted">{{ $measurement->nutrition_assessment_method }}</span></td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="mt-4 text-xs text-muted">No vital signs recorded.</p>
                @endif
            </section>

            <section x-cloak x-show="activeTab === 'followups'" id="record-followups-panel" role="tabpanel" aria-labelledby="record-followups-tab" class="patient-card mt-5">
                <h2 class="text-base font-semibold">Scheduled follow-ups</h2>
                <div class="mb-6 mt-4 divide-y divide-line">
                    @forelse ($patient->followUps as $appointment)
                        <article wire:key="scheduled-follow-up-{{ $appointment->id }}" class="py-4 first:pt-0 last:pb-0">
                            <h3 class="text-sm font-semibold">{{ $appointment->scheduled_at->timezone('Asia/Manila')->format('d M Y, h:i A') }} &middot; {{ $appointment->status }}</h3>
                            <p class="mt-2 whitespace-pre-line break-words text-xs">{{ $appointment->purpose }}</p>
                            @if ($appointment->consultation)
                                <p class="mt-2 text-xs text-muted">{{ $appointment->consultation->diagnosis }}</p>
                                <button type="button" x-on:click="$el.focus(); $dispatch('open-consultation-modal', { id: {{ $appointment->consultation->medical_record_id }} })" class="patient-button mt-3 text-xs">View associated visit</button>
                            @endif
                            @can('follow-ups-manage')<a href="{{ route('follow-ups.index', $appointment->consultation ? ['consultation' => $appointment->consultation->medical_record_id] : []) }}" wire:navigate class="patient-button mt-3 text-xs">Manage follow-up</a>@endcan
                        </article>
                    @empty
                        <p class="text-xs text-muted">No scheduled follow-ups.</p>
                    @endforelse
                </div>
                <h2 class="text-base font-semibold">Recorded follow-ups</h2>
                <p class="mt-1 text-[11px] text-muted">Dates documented in saved general check-ups.</p>
                <div class="mt-4 divide-y divide-line">
                    @forelse ($followUps as $followUp)
                        <article wire:key="patient-follow-up-{{ $followUp->medical_record_id }}" class="py-4 first:pt-0 last:pb-0"><h3 class="text-sm font-semibold">{{ $followUp->follow_up_date->format('d M Y') }}</h3><p class="mt-2 break-words text-xs">{{ $followUp->diagnosis ?: 'Not provided.' }}</p><p class="mt-1 text-[11px] text-muted">General Check-up: {{ $followUp->consultation_date?->format('d M Y') ?: 'Not provided.' }} &middot; {{ $followUp->handledBy?->name ?: 'Not provided.' }}</p><button type="button" x-on:click="$el.focus(); $dispatch('open-consultation-modal', { id: {{ $followUp->medical_record_id }} })" class="patient-button mt-3 px-3 py-2 text-xs">View associated visit</button> @can('follow-ups-manage')<a href="{{ route('follow-ups.index', ['consultation' => $followUp->medical_record_id]) }}" class="patient-button mt-3 px-3 py-2 text-xs">Manage follow-up</a>@endcan</article>
                    @empty
                        <p class="text-xs text-muted">No follow-ups recorded.</p>
                    @endforelse
                </div>
            </section>
            @endunless
        </div>
    </div>

            @unless ($fullHistory)
            <livewire:patient-profile-form :patient-id="$patient->patient_id" :family-household-id="$familyHouseholdId" :key="'registration-profile-'.($familyHouseholdId ?? 'individual').'-'.$patient->patient_id" />
            @endunless

            @if ($addendumMedicalRecordId !== null || $addendumPrescriptionId !== null || $addendumServiceRecordId !== null)
                @if ($selectedAddendumRecord)
                    <div x-data x-init="$nextTick(() => $el.querySelector('button').focus())" x-on:keydown.escape.window="$wire.closeAddendum()" x-trap.inert.noscroll="true" class="fixed inset-0 z-[60] overflow-y-auto bg-gray-900/50 px-4 py-8" role="dialog" aria-modal="true" aria-labelledby="addendum-form-title">
                        <div class="flex min-h-full items-center justify-center">
                            <form wire:submit="saveAddendum" class="w-full max-w-2xl rounded-xl bg-white p-5 shadow-xl sm:p-6">
                                <x-form-progress title="Addendum details" />
                                <div class="flex items-start justify-between gap-4 border-b border-line pb-4">
                                    <div>
                                        <h3 id="addendum-form-title" class="text-lg font-semibold text-ink">Add Addendum</h3>
                                        <p class="mt-1 text-xs text-muted">Add supplementary information or corrections for this clinical encounter.</p>
                                    </div>
                                    <button type="button" wire:click="closeAddendum" class="rounded-md border border-gray-300 px-3 py-2 text-sm font-semibold text-ink hover:bg-blush">Close</button>
                                </div>

                                <x-disclosure name="addendum-context" :open="true" class="patient-card">
                                    <summary class="text-sm font-semibold">Patient and original {{ \App\Services\PatientClinicalHistory::service($selectedAddendumRecord) }}</summary>
                                    <div class="mt-4 space-y-4">
                                        <dl class="mt-5 grid gap-4 text-xs sm:grid-cols-2">
                                            <div><dt class="text-muted">Patient Name</dt><dd class="mt-1 font-medium">{{ trim(implode(' ', array_filter([$patient->effectiveValue('first_name'), $patient->effectiveValue('middle_name'), $patient->effectiveValue('last_name')]))) }}</dd></div>
                                            <div><dt class="text-muted">Patient ID</dt><dd class="mt-1 font-medium">{{ $patient->patient_id }}</dd></div>
                                            <div><dt class="text-muted">Original clinical visit</dt><dd class="mt-1 font-medium">Record #{{ $selectedAddendumRecord->getKey() }}</dd></div>
                                            <div><dt class="text-muted">Original visit date</dt><dd class="mt-1 font-medium">{{ ($selectedAddendumRecord->consultation_date ?? $selectedAddendumRecord->visit_date)?->format('F j, Y') ?: 'Not provided.' }}</dd></div>
                                            <div><dt class="text-muted">Addendum Date and Time</dt><dd class="mt-1 font-medium">Server-generated when saved</dd></div>
                                            <div><dt class="text-muted">Added By</dt><dd class="mt-1 font-medium">{{ auth()->user()->name }}</dd></div>
                                        </dl>

                                    </div>
                                </x-disclosure>
                                @if (! $selectedAddendumRecord instanceof \App\Models\MedicalRecord)
                                    <section class="my-4 rounded-lg border border-line p-4">
                                        <h4 class="font-semibold">Original encounter information</h4>
                                        @foreach ($selectedAddendumRecord->patient_snapshot ?? [] as $field => $value)
                                            <p class="mt-1 text-xs">{{ \Illuminate\Support\Str::headline($field) }}: {{ is_array($value) ? json_encode($value) : $value }}</p>
                                        @endforeach
                                        @include('medical-records.service-fields', ['record' => $selectedAddendumRecord, 'original' => true])
                                        @if ($selectedAddendumRecord->digitalPrescription)
                                            <x-prescription-links :record="$selectedAddendumRecord" :original="true" />
                                        @else
                                            <p class="mt-4 text-sm text-muted">No prescription is associated with this encounter.</p>
                                        @endif
                                    </section>
                                @endif
                                <x-disclosure name="addendum-entry" :open="true" class="patient-card">
                                    <summary class="text-sm font-semibold">Addendum or correction details</summary>
                                    <div class="mt-4 space-y-4">
                                        <div class="mt-5 space-y-4">
                                            <div>
                                                <span class="patient-label">Addendum Type</span>
                                                <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
                                                    <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-line px-3 py-3 text-xs"><input type="radio" wire:model.live="addendumType" value="supplementary" class="text-brand-pink"><span><strong>Supplementary</strong><span class="block mt-1 text-muted">Add missing or additional information</span></span></label>
                                                    <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-line px-3 py-3 text-xs"><input type="radio" wire:model.live="addendumType" value="correction" class="text-brand-pink"><span><strong>Correction</strong><span class="block mt-1 text-muted">Correct previously saved information</span></span></label>
                                                </div>
                                                @error('addendumType')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                                            </div>
                                            @if ($addendumType === 'supplementary')
                                                @if ($addendumServiceRecordId !== null)
                                                    <div>
                                                        <label for="supplemented-field" class="patient-label">Section / field supplemented</label>
                                                        <select id="supplemented-field" wire:model="correctedField" class="patient-input w-full">
                                                            <option value="">Select a section or field</option>
                                                            <option value="encounter">{{ $addendumService }} encounter</option>
                                                            @foreach ($this->supplementaryFieldOptions() as $fieldKey => $fieldLabel)
                                                                <option value="{{ $fieldKey }}">{{ $fieldLabel }}</option>
                                                            @endforeach
                                                        </select>
                                                        @error('correctedField')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                                                    </div>
                                                @endif

                                                <div>
                                                    <label for="addendum-reason" class="patient-label">Reason for Addendum</label>
                                                    <select id="addendum-reason" x-ref="addendumReason" wire:model.live="addendumReason" class="patient-input w-full">
                                                        <option value="">Select a reason</option>
                                                        <option value="Missing Information">Missing Information</option>
                                                        <option value="Additional Examination Findings">Additional Examination Findings</option>
                                                        <option value="Additional Clinical Notes">Additional Clinical Notes</option>
                                                        <option value="Clarification of Previous Documentation">Clarification of Previous Documentation</option>
                                                        <option value="Other">Other</option>
                                                    </select>
                                                    @error('addendumReason')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                                                </div>
                                                @if ($addendumReason === 'Other')
                                                    <div>
                                                        <label for="other-addendum-reason" class="patient-label">Specify Other Reason</label>
                                                        <input id="other-addendum-reason" type="text" wire:model="otherAddendumReason" class="patient-input w-full" maxlength="255">
                                                        @error('otherAddendumReason')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                                                    </div>
                                                @endif
                                                <div>
                                                    <label for="addendum-content" class="patient-label">Additional Clinical Information</label>
                                                    <textarea id="addendum-content" wire:model="addendumContent" rows="6" maxlength="10000" class="patient-input w-full" placeholder="Enter supplementary clinical information"></textarea>
                                                    @error('addendumContent')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                                                </div>
                                            @else
                                                @php
                                                    $correctionFieldOptions = $this->correctionFieldOptions();
                                                    $correctionOriginalValue = $correctedField !== '' ? $this->correctionFieldValue($selectedAddendumRecord, $correctedField)[1] : null;
                                                @endphp
                                                <div>
                                                    <label for="corrected-field" class="patient-label">Field to Correct</label>
                                                    <select id="corrected-field" wire:model.live="correctedField" class="patient-input w-full">
                                                        <option value="">Select a field</option>
                                                        <optgroup label="Medical Records">
                                                            @foreach ($correctionFieldOptions as $fieldKey => $fieldLabel)
                                                                @unless (str_starts_with($fieldKey, 'vital_signs.'))
                                                                    <option value="{{ $fieldKey }}">{{ $fieldLabel }}</option>
                                                                @endunless
                                                            @endforeach
                                                        </optgroup>
                                                        @if ($selectedAddendumRecord->vitalSign?->patient_id === $patient->patient_id)
                                                            <optgroup label="Vital Signs">
                                                                @foreach ($correctionFieldOptions as $fieldKey => $fieldLabel)
                                                                    @if (str_starts_with($fieldKey, 'vital_signs.'))
                                                                        <option value="{{ $fieldKey }}">{{ $fieldLabel }}</option>
                                                                    @endif
                                                                @endforeach
                                                            </optgroup>
                                                        @endif
                                                    </select>
                                                    @error('correctedField')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                                                </div>
                                                @if ($correctedField !== '')
                                                    <div class="rounded-lg bg-blush px-4 py-3 text-xs">
                                                        <span class="font-medium text-muted">Original Value</span>
                                                        <p class="mt-1 whitespace-pre-line break-words">{{ filled($correctionOriginalValue) ? (is_array($correctionOriginalValue) ? json_encode($correctionOriginalValue) : $correctionOriginalValue) : 'Not provided.' }}</p>
                                                    </div>
                                                @endif
                                                <div>
                                                    <label for="corrected-value" class="patient-label">Corrected Value</label>
                                                    <textarea id="corrected-value" wire:model="correctedValue" rows="4" maxlength="10000" class="patient-input w-full" placeholder="Enter the corrected information"></textarea>
                                                    @if ($correctedField === 'symptoms')<p class="mt-1 text-xs text-muted">Enter the complete replacement symptom list, separated by commas. Leave blank to remove all symptoms. Only recognized structured symptoms affect surveillance.</p>@endif
                                                    @error('correctedValue')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                                                </div>
                                                <div>
                                                    <label for="correction-reason" class="patient-label">Reason for Correction</label>
                                                    <textarea id="correction-reason" wire:model="correctionReason" rows="3" maxlength="1000" class="patient-input w-full" placeholder="Explain why this correction is necessary"></textarea>
                                                    @error('correctionReason')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                                                </div>
                                                <label class="flex items-start gap-2 text-xs">
                                                    <input type="checkbox" wire:model.live="approvalRequired" class="mt-0.5">
                                                    <span><strong>Require supervising physician approval</strong><span class="block mt-1 text-muted">A pending correction will not affect the current record until approved.</span></span>
                                                </label>
                                                @if ($approvalRequired)
                                                    <div>
                                                        <label for="supervising-physician" class="patient-label">Supervising Physician</label>
                                                        <select id="supervising-physician" wire:model="supervisingPhysicianId" class="patient-input w-full">
                                                            <option value="">Select supervising physician</option>
                                                            @foreach ($supervisingPhysicians as $physician)
                                                                <option value="{{ $physician->user_id }}">{{ $physician->name }}</option>
                                                            @endforeach
                                                        </select>
                                                        @error('supervisingPhysicianId')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                                                    </div>
                                                @endif
                                            @endif
                                        </div>

                                    </div>
                                </x-disclosure>
                                <div class="mt-6 flex flex-wrap justify-end gap-2">
                                    <button type="button" wire:click="closeAddendum" class="patient-button bg-white text-xs">Cancel</button>
                                    <button type="submit" wire:loading.attr="disabled" wire:target="saveAddendum" class="patient-button border-transparent bg-brand-pink text-xs disabled:cursor-not-allowed">
                                        <span wire:loading.remove wire:target="saveAddendum">Save Addendum</span>
                                        <span wire:loading wire:target="saveAddendum">Saving...</span>
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                @endif
            @endif

            @foreach ($visibleEncounters->whereInstanceOf(\App\Models\MedicalRecord::class) as $record)
                @php $vitalSign = $record->vitalSign; @endphp
                <div x-data="{ open: false }"
                     x-on:open-consultation-modal.window="if ($event.detail.id === {{ $record->medical_record_id }}) { open = true }"
                     x-on:keydown.escape.window="open = false">
                    <div x-cloak x-show="open" x-transition.opacity class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true" aria-labelledby="consultation-modal-title-{{ $record->medical_record_id }}">
                        <div class="flex min-h-screen items-center justify-center bg-gray-900/50 px-4 py-8" x-on:click.self="open = false">
                            <div x-trap.inert.noscroll="open" class="original-entry-dialog">
                                <div class="original-entry-header">
                                    <div>
                                        <h3 id="consultation-modal-title-{{ $record->medical_record_id }}" class="text-lg font-semibold text-ink">General Check-up Details</h3>
                                        <p class="mt-1 text-sm text-muted">Record #{{ $record->medical_record_id }} · {{ $record->consultation_date?->format('M j, Y') ?: 'Not provided.' }}</p>
                                    </div>
                                    <button x-ref="closeButton" type="button" x-on:click="open = false" class="patient-button shrink-0 bg-white text-xs">Close</button>
                                </div>
                                <div class="original-entry-body">
                                    <section class="mt-5">
                                        <h4 class="text-base font-semibold text-ink">Visit overview</h4>
                                        <dl class="mt-4 grid gap-x-8 gap-y-5 text-sm sm:grid-cols-2 lg:grid-cols-3">
                                            @foreach ([
                                                'General Check-up date' => $record->consultation_date?->format('M j, Y'),
                                                'Attending doctor' => $record->handledBy?->name,
                                                'Chief complaint' => $record->effectiveValue('chief_complaint', $record->chief_complaint ?? $record->consultation_notes),
                                                'Symptoms' => $record->effectiveValue('symptoms', implode(', ', $record->symptomNames())),
                                                'Diagnosis' => $record->effectiveValue('diagnosis'),
                                                'Treatment plan' => $record->effectiveValue('treatment'),
                                                'Prescription' => $record->effectiveValue('prescription') ?: ($record->digitalPrescription ? 'See saved digital prescription below.' : null),
                                                'Laboratory requests' => $record->laboratory_requests,
                                                'General Check-up notes' => $record->effectiveValue('consultation_notes'),
                                                'Follow-up date' => $record->follow_up_date?->format('M j, Y'),
                                            ] as $label => $value)
                                                <div @class(['min-w-0', 'sm:col-span-2 lg:col-span-3' => in_array($label, ['Chief complaint', 'Symptoms', 'Diagnosis', 'Treatment plan', 'Prescription', 'Laboratory requests', 'General Check-up notes'], true)])>
                                                    <dt class="font-medium text-muted">{{ $label }}</dt>
                                                    <dd class="mt-1 whitespace-pre-line break-words text-ink">{{ filled($value) ? $value : 'Not provided.' }}</dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                </section>

                                <x-prescription-links :record="$record" :original="true" />
                                <x-itr-record-sections :record="$record" />

                                <section class="mt-8 border-t border-line pt-5">
                                    <h4 class="text-base font-semibold text-ink">Vital Signs</h4>
                                    <dl class="mt-4 grid gap-x-8 gap-y-5 text-sm sm:grid-cols-2 lg:grid-cols-3">
                                        @foreach ([
                                            'Recording date' => $vitalSign?->recorded_at?->timezone('Asia/Manila')->format('M j, Y'),
                                            'Recording time' => $vitalSign?->recorded_at?->timezone('Asia/Manila')->format('g:i A'),
                                            'Recorded by' => $vitalSign?->recordedBy?->name,
                                            'Blood pressure' => filled($record->effectiveValue('vital_signs.blood_pressure', $vitalSign?->blood_pressure)) ? $record->effectiveValue('vital_signs.blood_pressure', $vitalSign?->blood_pressure).' mmHg' : null,
                                            'Temperature' => $record->effectiveValue('vital_signs.temperature', $vitalSign?->temperature) !== null ? $record->effectiveValue('vital_signs.temperature', $vitalSign?->temperature).' °C' : null,
                                            'Pulse rate' => $record->effectiveValue('vital_signs.pulse_rate', $vitalSign?->pulse_rate) !== null ? $record->effectiveValue('vital_signs.pulse_rate', $vitalSign?->pulse_rate).' bpm' : null,
                                            'Respiratory rate' => $record->effectiveValue('vital_signs.respiratory_rate', $vitalSign?->respiratory_rate) !== null ? $record->effectiveValue('vital_signs.respiratory_rate', $vitalSign?->respiratory_rate).' breaths/min' : null,
                                            'Height' => $record->effectiveValue('vital_signs.height', $vitalSign?->height) !== null ? $record->effectiveValue('vital_signs.height', $vitalSign?->height).' cm' : null,
                                            'Weight' => $record->effectiveValue('vital_signs.weight', $vitalSign?->weight) !== null ? $record->effectiveValue('vital_signs.weight', $vitalSign?->weight).' kg' : null,
                                            'BMI' => $record->effectiveValue('vital_signs.bmi', $vitalSign?->bmi),
                                            'Oxygen saturation (%)' => $record->effectiveValue('vital_signs.oxygen_saturation', $vitalSign?->oxygen_saturation),
                                            'Waistline (cm)' => $record->effectiveValue('vital_signs.waistline', $vitalSign?->waistline),
                                            'Nutritional Status' => $record->effectiveValue('vital_signs.nutritional_status', $vitalSign?->nutritional_status),
                                            'Nutrition assessment method' => $record->effectiveValue('vital_signs.nutrition_assessment_method', $vitalSign?->nutrition_assessment_method),
                                        ] as $label => $value)
                                            <div>
                                                <dt class="font-medium text-muted">{{ $label }}</dt>
                                                <dd class="mt-1 text-ink">{{ filled($value) ? $value : 'Not provided.' }}</dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                </section>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            @endforeach
</div>
