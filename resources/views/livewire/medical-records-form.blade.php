<div x-data="{ queueOpen: @js(! $queueId), historyOpen: false }"
     x-on:medical-record-saved.window="historyOpen = false"
     x-on:queue-updated.window="queueOpen = ! $wire.queueId"
     x-on:prescription-step-opened.window="$el.scrollIntoView({ behavior: 'smooth', block: 'start' })"
     class="relative mx-auto max-w-[1440px] px-4 py-7 text-ink sm:px-7 lg:px-8 lg:py-8">
    @php
        $currentQueue = $this->currentQueue;
        $visitVital = $this->vitalSigns->firstWhere('vital_id', (int) $vital_signs_id);
        $latestRecord = $this->medicalRecords->first();
    @endphp
    <img src="{{ asset('images/barangay-alabang.png') }}" alt="" aria-hidden="true" class="pointer-events-none absolute right-4 top-5 w-[440px] max-w-[70%] rounded-full opacity-[0.035]">
    <div class="relative mb-6 flex flex-wrap items-start justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight sm:text-[28px]">{{ $prescriptionStep ? 'General Check-up prescription' : 'General Check-up' }}</h1>
            <p class="mt-2 text-sm text-muted">{{ $prescriptionStep ? 'General Check-up details saved. Choose whether this patient needs a prescription to finish the visit.' : "Document today's care, then continue to the prescription step." }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @can('medical-records-view')
                <x-clinical-records-link route="consultation.records" label="View General Check-up Records" />
            @endcan
            <a href="{{ route('queues.index') }}" wire:navigate class="patient-button bg-white text-xs">Back to Queue</a>
            <button type="button" x-on:click="queueOpen = !queueOpen" x-bind:aria-expanded="queueOpen" aria-controls="consultation-patient-selection" class="patient-button bg-white text-xs">General Check-up queue</button>
            @if ($queueId)<span class="inline-flex items-center gap-1.5 rounded-full bg-[#fff2f7] px-3 py-2 text-[10px] font-medium text-[#a33864]"><span class="h-1.5 w-1.5 rounded-full bg-current" aria-hidden="true"></span>{{ $currentQueue?->draft_saved_at ? 'Draft saved '.$currentQueue->draft_saved_at->timezone('Asia/Manila')->format('h:i A') : 'Unsaved' }}</span>@endif
        </div>
    </div>

    @if (session('success'))
        <div role="status" class="relative mb-5 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('success') }}</div>
    @endif
    @if ($errors->any())
        <div role="alert" class="relative mb-5 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            <ul class="list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    @if ($savedPrescriptionId)
        <div class="patient-card relative mb-5 flex flex-wrap gap-3">
            <a href="{{ route('prescriptions.show', $savedPrescriptionId) }}" target="_blank" rel="noopener noreferrer" class="patient-button bg-brand-blue text-xs">View Prescription</a>
            <a href="{{ route('prescriptions.show', ['prescription' => $savedPrescriptionId, 'print' => 1]) }}" target="_blank" rel="noopener noreferrer" class="patient-button bg-white text-xs">Print Prescription</a>
        </div>
    @endif

    <section x-cloak x-show="queueOpen" id="consultation-patient-selection" class="patient-card relative mb-5" aria-labelledby="consultation-queue-title">
        <div wire:poll.5s>
            <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
                <div><h2 id="consultation-queue-title" class="text-base font-semibold">General Check-up Queue</h2><p class="mt-1 text-xs text-muted">Select a patient whose assessment is ready, or resume your general check-up.</p></div>
                <span wire:loading.delay wire:target="startConsultation,resumeConsultation" role="status" class="text-xs text-muted">Opening general check-up...</span>
            </div>
            <div class="max-h-72 space-y-2 overflow-y-auto">
                @forelse ($this->consultationQueue as $entry)
                    <div wire:key="consultation-queue-{{ $entry->queue_id }}" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-line p-3">
                        <div class="min-w-0"><p class="text-sm font-semibold">#{{ $entry->formattedQueueNumber() }} &middot; {{ $entry->patient->first_name }} {{ $entry->patient->middle_name }} {{ $entry->patient->last_name }}</p><span class="mt-1 inline-block rounded bg-brand-blue px-2 py-1 text-[11px]">{{ $entry->statusLabel() }}</span></div>
                        <button type="button" wire:click="startConsultation({{ $entry->queue_id }})" wire:loading.attr="disabled" @disabled($queueId !== null) class="patient-button bg-brand-pink text-xs disabled:cursor-not-allowed">Start General Check-up</button>
                    </div>
                @empty
                    <p class="rounded-lg bg-blush px-4 py-5 text-xs text-muted">No patients ready for general check-up today.</p>
                @endforelse
                @foreach ($this->activeConsultations as $entry)
                    <div wire:key="active-consultation-{{ $entry->queue_id }}" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-line bg-blush p-3">
                        <div class="min-w-0"><p class="text-sm font-semibold">Queue #{{ $entry->formattedQueueNumber() }} &middot; {{ $entry->patient->first_name }} {{ $entry->patient->last_name }}</p><span class="mt-1 inline-block rounded bg-brand-pink px-2 py-1 text-[11px]">In General Check-up</span></div>
                        @if ($queueId !== $entry->queue_id)
                            <button type="button" wire:click="resumeConsultation({{ $entry->queue_id }})" wire:loading.attr="disabled" @disabled($queueId !== null) class="patient-button bg-white text-xs disabled:cursor-not-allowed">Resume General Check-up</button>
                        @else
                            <span class="text-xs text-muted">Currently selected</span>
                        @endif
                    </div>
                @endforeach
            </div>
            @if ($queueId)<p class="mt-3 text-xs text-muted">Complete the selected general check-up before starting another.</p>@endif
        </div>
    </section>

    @if ($patient && $queueId)
        <section class="patient-card relative mb-5 flex flex-wrap items-center justify-between gap-5 !p-5" aria-label="Patient Details">
            <div class="flex min-w-0 items-center gap-4">
                <x-patient-avatar :sex="$patient->sex" class="h-16 w-16 sm:h-20 sm:w-20" />
                <div class="min-w-0">
                    <h2 class="break-words text-lg font-semibold tracking-tight">{{ trim(implode(' ', array_filter([$patient->first_name, $patient->middle_name, $patient->last_name]))) }}</h2>
                    <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-2 text-[11px] text-muted"><span class="rounded bg-[#f6f7fa] px-2 py-1 font-medium text-ink">Patient #{{ $patient->patient_id }}</span><span>{{ $patient->sex }}</span><span class="border-l border-line pl-3">{{ $patient->age ?? 'Not recorded' }} years</span><span class="border-l border-line pl-3">{{ \Illuminate\Support\Carbon::parse($patient->birthdate)->format('d M Y') }}</span><span class="border-l border-line pl-3">Family Number {{ $patient->household?->family_number ?: 'Not recorded' }}</span></div>
                    <p class="mt-1 text-[11px] leading-relaxed text-muted">{{ $patient->address }} &middot; {{ $patient->contact_number ?: 'No contact number' }}</p>
                </div>
            </div>
            @if ($currentQueue)
                <div class="w-full border-t border-line pt-4 text-[11px] sm:w-auto sm:min-w-48 sm:border-l sm:border-t-0 sm:pl-5 sm:pt-0"><div class="flex items-center justify-between gap-5"><span class="text-muted">Queue</span><span class="rounded-lg bg-[#fff2f7] px-4 py-1 text-xl font-semibold text-[#a33864]">{{ $currentQueue->formattedQueueNumber() }}</span></div><p class="mt-3 text-muted">{{ $currentQueue->queue_date->format('d M Y') }} &middot; {{ $currentQueue->created_at->timezone('Asia/Manila')->format('h:i A') }}</p></div>
            @endif
        </section>

        <form aria-label="General Check-up Form" wire:submit="{{ $prescriptionStep ? 'saveMedicalRecord' : 'continueToPrescription' }}" wire:confirm="{{ $prescriptionStep ? 'Save this medical record and complete the visit?' : 'Save general check-up details and continue to prescription?' }}" class="relative">
            @if (! $prescriptionStep)
            <div class="mb-5 grid items-start gap-5 lg:grid-cols-[minmax(0,1.8fr)_minmax(0,1fr)]">
                <x-latest-vitals :vital="$visitVital" heading-id="consultation-vitals-title" />
                <aside class="min-w-0 space-y-5" aria-label="Patient history and review">

                    <section class="patient-card !p-5" aria-labelledby="relevant-history-title">
                        <h2 id="relevant-history-title" class="text-sm font-semibold">Relevant history</h2>
                        <p class="mt-3 text-[11px] leading-relaxed text-muted">Review longitudinal conditions below and prior visit notes. History documented here belongs to this visit.</p>
                        @foreach ($patient->conditions()->whereNull('ended_at')->get() as $condition)
                            <p class="mt-3 text-xs">{{ $condition->name }} ({{ $condition->status }}) {{ $condition->notes }}</p>
                        @endforeach
                        @if ($latestRecord)
                            <p class="mt-4 rounded-lg bg-[#fff2f7] px-3 py-3 text-xs font-medium leading-relaxed">{{ $latestRecord->consultation_date?->format('d M Y') ?: 'Date not available' }}: {{ $latestRecord->diagnosis ?: 'Diagnosis not recorded' }}</p>
                            <p class="mt-2 line-clamp-3 break-words text-xs leading-relaxed text-muted">{{ $latestRecord->treatment ?: 'No treatment recorded.' }}</p>
                            <button type="button" wire:click="viewMedicalRecord({{ $latestRecord->medical_record_id }})" class="patient-button mt-3 px-3 py-2 text-xs">View Details</button>
                        @else
                            <p class="mt-4 text-xs text-muted">No previous medical records.</p>
                        @endif
                        <button type="button" x-on:click="historyOpen = !historyOpen; if (historyOpen) $nextTick(() => $refs.historySection.scrollIntoView({ block: 'nearest' }))" x-bind:aria-expanded="historyOpen" aria-controls="consultation-history" class="patient-button mt-3 px-3 py-2 text-xs">Open full history</button>
                    </section>
                    <section class="flex gap-3 rounded-lg border border-line bg-blush/80 px-4 py-4 text-xs">
                        <svg class="mt-0.5 h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v6m0-10v1"/></svg>
                        <div><h3 class="font-semibold">Review before finalizing</h3><p class="mt-2 text-[11px] leading-relaxed text-muted">Completing saves this medical record and updates the queue to Completed. Confirm all entries before saving.</p></div>
                    </section>
                </aside>
            </div>
            <x-form-progress title="General Check-up details" class="consultation-progress" />
            <div class="space-y-5">
                <div class="min-w-0 space-y-5">
                    <section x-cloak x-show="historyOpen" x-ref="historySection" id="consultation-history" class="patient-card scroll-mt-5" aria-labelledby="previous-records-title">
                        <h2 id="previous-records-title" class="text-sm font-semibold">Previous Medical Records</h2>
                        <div class="mt-3 divide-y divide-line">
                            @forelse ($this->medicalRecords as $record)
                                <article wire:key="consultation-history-{{ $record->medical_record_id }}" class="py-4 first:pt-0 last:pb-0">
                                    <div class="flex flex-wrap items-start justify-between gap-3">
                                        <div class="min-w-0"><h3 class="break-words text-sm font-semibold">{{ $record->diagnosis ?: 'Not available' }}</h3><p class="mt-1 text-[11px] text-muted">{{ $record->consultation_date?->format('d M Y') ?: 'Date not available' }} &middot; {{ $record->handledBy?->name ?: 'Unknown' }}</p></div>
                                        <button type="button" wire:click="viewMedicalRecord({{ $record->medical_record_id }})" wire:loading.attr="disabled" class="patient-button px-3 py-2 text-xs">View Details</button>
                                    </div>
                                    <p class="mt-2 whitespace-pre-line break-words text-xs">{{ $record->treatment ?: 'No treatment recorded.' }}</p>
                                    <p class="mt-2 whitespace-pre-line break-words text-xs"><span class="font-medium">Chief complaint:</span> {{ $record->chief_complaint ?? $record->consultation_notes ?: 'Not recorded' }}</p>
                                    <p class="mt-2 break-words text-xs"><span class="font-medium">Symptoms:</span> {{ implode(', ', $record->symptomNames()) ?: 'Not recorded' }}</p>
                                    <p class="mt-1 whitespace-pre-line break-words text-xs text-muted">{{ $record->consultation_notes ?: 'No general check-up notes.' }}</p>
                                </article>
                            @empty
                                <p class="text-xs text-muted">No previous medical records.</p>
                            @endforelse
                        </div>
                    </section>

                    <x-disclosure name="consultation-history-{{ $queueId }}" :open="true" class="patient-card">
                        <summary class="cursor-pointer text-sm font-semibold">Chief Complaint and Medical History</summary>
                        <div class="mt-4">
                            <label for="chief_complaint" class="patient-label">Chief Complaint</label>
                            <textarea id="chief_complaint" wire:model="chief_complaint" rows="3" maxlength="10000" class="patient-input w-full"></textarea>
                            <x-input-error :messages="$errors->get('chief_complaint')" class="mt-2" />
                        </div>
                        <x-clinical-note-fields :fields="['past_medical_history', 'family_medical_history', 'past_surgical_history', 'other_history']" />
                    </x-disclosure>

                    <x-disclosure name="consultation-subjective-{{ $queueId }}" :open="true" class="patient-card">
                        <summary class="cursor-pointer text-sm font-semibold">Subjective Assessment and Symptoms (S)</summary>
                        <x-clinical-note-fields :fields="['subjective_notes']" />
                        <div class="mt-4">
                            <div wire:key="consultation-symptom-picker-{{ $queueId }}" x-data="{ open: false, other: false }" x-on:keydown.escape.stop.prevent="open = false" x-on:click.outside="open = false">
                                <label for="symptom-search" class="patient-label">Symptoms</label>
                                <div class="mb-2 flex flex-wrap gap-2" aria-live="polite">
                                    @foreach ($this->selectedSymptoms as $symptom)
                                        <span wire:key="selected-symptom-{{ $symptom->id }}" class="inline-flex items-center gap-2 rounded-full bg-brand-blue px-3 py-1 text-xs">{{ $symptom->name }}<button type="button" wire:click="removeSymptom({{ $symptom->id }})" aria-label="Remove {{ $symptom->name }}" class="rounded p-1">&times;</button></span>
                                    @endforeach
                                    @foreach ($customSymptoms as $index => $name)
                                        @if (is_string($name))
                                        <span wire:key="custom-symptom-{{ $index }}-{{ md5($name) }}" class="inline-flex items-center gap-2 rounded-full bg-brand-pink px-3 py-1 text-xs">{{ $name }}<button type="button" wire:click="removeCustomSymptom({{ $index }})" aria-label="Remove {{ $name }}" class="rounded p-1">&times;</button></span>
                                        @endif
                                    @endforeach
                                </div>
                                <input id="symptom-search" type="search" wire:model.live.debounce.250ms="symptomSearch" x-on:focus="open = true" x-on:click="open = true" x-on:input="open = true" x-on:keydown.enter.prevent x-on:keydown.arrow-down.prevent="open = true; $nextTick(() => $refs.symptomOptions.querySelector('button')?.focus())" x-bind:aria-expanded="open" aria-controls="symptom-options" placeholder="Search and select symptoms..." autocomplete="off" maxlength="255" class="patient-input w-full">
                                <div x-cloak x-show="open" x-ref="symptomOptions" id="symptom-options" class="mt-1 max-h-56 overflow-y-auto rounded-lg border border-line bg-white p-1 shadow-sm">
                                    @forelse ($this->availableSymptoms as $symptom)
                                        <button type="button" wire:key="symptom-option-{{ $symptom->id }}" wire:click="selectSymptom({{ $symptom->id }})" wire:loading.attr="disabled" class="block w-full rounded px-3 py-2 text-left text-xs hover:bg-blush">{{ $symptom->name }}</button>
                                    @empty
                                        <p class="px-3 py-2 text-xs text-muted">No matching symptoms.</p>
                                    @endforelse
                                    <button type="button" x-on:click="other = true; open = false; $nextTick(() => $refs.customSymptom.focus())" class="block w-full rounded px-3 py-2 text-left text-xs font-semibold hover:bg-blush">Other / Add symptom</button>
                                </div>
                                <div x-cloak x-show="other" class="mt-3">
                                    <label for="custom-symptom" class="patient-label">Additional symptom</label>
                                    <div class="flex gap-2"><input x-ref="customSymptom" id="custom-symptom" wire:model="customSymptom" x-on:keydown.enter.prevent="$wire.addCustomSymptom()" maxlength="255" class="patient-input min-w-0 flex-1"><button type="button" wire:click="addCustomSymptom" wire:loading.attr="disabled" class="patient-button text-xs">Add</button></div>
                                    <x-input-error :messages="$errors->get('customSymptom')" class="mt-2" />
                                </div>
                                <x-input-error :messages="$errors->get('selectedSymptomIds')" class="mt-2" />
                                <x-input-error :messages="collect($errors->get('selectedSymptomIds.*'))->flatten()->all()" class="mt-2" />
                                <x-input-error :messages="$errors->get('customSymptoms')" class="mt-2" />
                                <x-input-error :messages="collect($errors->get('customSymptoms.*'))->flatten()->all()" class="mt-2" />
                            </div>
                        </div>
                    </x-disclosure>

                    <x-disclosure name="consultation-examination-{{ $queueId }}" :reveal="$errors->has('physical_examination*') || $errors->has('clinicalNotes.other_pe_findings')" class="patient-card">
                        <summary class="cursor-pointer text-sm font-semibold">Physical Examination</summary>
                        <p class="mt-3 text-xs text-muted">Select only findings examined during this visit. Leave unassessed categories blank.</p>
                        <div class="mt-4 grid gap-5 sm:grid-cols-2">
                            @foreach (\App\Services\IndividualTreatmentRecord::EXAMINATIONS as $group => $options)
                                <fieldset class="rounded-lg border border-line p-4" wire:key="pe-{{ $group }}">
                                    <legend class="px-1 text-sm font-semibold">{{ $group === 'heent' ? 'HEENT' : ($group === 'chest_lungs' ? 'Chest / Lungs' : ucfirst($group)) }}</legend>
                                    @foreach ($options as $finding)
                                        <label wire:key="pe-finding-{{ $group }}-{{ md5($finding) }}" class="mt-2 flex items-start gap-2 text-xs"><input type="checkbox" name="physical_examination[{{ $group }}][]" wire:model="physical_examination.{{ $group }}.findings" value="{{ $finding }}" class="rounded border-line"><span>{{ $finding }}</span></label>
                                    @endforeach
                                    <x-input-error :messages="$errors->get('physical_examination.'.$group.'.findings')" class="mt-2" />
                                    <x-input-error :messages="collect($errors->get('physical_examination.'.$group.'.findings.*'))->flatten()->all()" class="mt-2" />
                                    <label for="pe-other-{{ $group }}" class="patient-label mt-4">Others (Specify)</label>
                                    <textarea id="pe-other-{{ $group }}" wire:model="physical_examination.{{ $group }}.other" rows="2" maxlength="10000" class="patient-input w-full"></textarea>
                                    <x-input-error :messages="$errors->get('physical_examination.'.$group.'.other')" class="mt-2" />
                                </fieldset>
                            @endforeach
                        </div>
                        <x-clinical-note-fields :fields="['other_pe_findings']" />
                    </x-disclosure>

                    <x-disclosure name="consultation-laboratory-{{ $queueId }}" :reveal="$errors->hasAny(['clinicalNotes.laboratory_results', 'clinicalNotes.ancillary_results', 'clinicalNotes.diagnostic_findings', 'laboratory_requests'])" class="patient-card">
                        <summary class="cursor-pointer text-sm font-semibold">Laboratory / Ancillary Results</summary>
                        <x-clinical-note-fields :fields="['laboratory_results', 'ancillary_results', 'diagnostic_findings']" />
                        <div class="mt-4"><label for="laboratory_requests" class="patient-label">Laboratory requests</label><textarea id="laboratory_requests" wire:model="laboratory_requests" rows="3" maxlength="10000" class="patient-input w-full"></textarea><x-input-error :messages="$errors->get('laboratory_requests')" class="mt-2" /></div>
                    </x-disclosure>

                    <x-disclosure name="consultation-assessment-{{ $queueId }}" :reveal="$errors->hasAny(['diagnosis', 'diagnosisSelection', 'clinicalNotes.assessment_notes'])" class="patient-card">
                        <summary class="cursor-pointer text-sm font-semibold">Assessment and Diagnosis (A)</summary>
                        <x-clinical-note-fields :fields="['assessment_notes']" />
                        @can('diagnoses-manage')
                            <div class="mt-4 flex justify-end">
                                <button type="button" x-on:click="$dispatch('open-consultation-diagnosis')" aria-haspopup="dialog" class="patient-button bg-brand-pink text-xs">Add Diagnosis</button>
                            </div>
                        @endcan
                        <div class="mt-4">
                            <div wire:key="consultation-diagnosis-picker-{{ $queueId }}" x-data="{ open: false }" x-on:keydown.escape.stop.prevent="open = false" x-on:click.outside="open = false">
                                <label for="diagnosis-search" class="patient-label">Diagnosis <span aria-hidden="true">*</span></label>
                                <p class="mb-2 text-xs">{{ $diagnosisSelection === 'other' ? 'Other / New Diagnosis' : $diagnosis }}</p>
                                <input id="diagnosis-search" type="search" wire:model.live.debounce.250ms="diagnosisSearch" x-on:focus="open = true" x-on:click="open = true" x-on:input="open = true" x-on:keydown.enter.prevent x-on:keydown.arrow-down.prevent="open = true; $nextTick(() => $refs.diagnosisOptions.querySelector('button')?.focus())" x-bind:aria-expanded="open" aria-controls="diagnosis-options" placeholder="Search diagnoses by name..." autocomplete="off" maxlength="255" class="patient-input w-full">
                                <div x-cloak x-show="open" x-ref="diagnosisOptions" id="diagnosis-options" class="mt-1 max-h-56 overflow-y-auto rounded-lg border border-line bg-white p-1 shadow-sm">
                                    @forelse ($this->availableDiagnoses as $option)
                                        <button type="button" wire:key="diagnosis-option-{{ $option->id }}" wire:click="selectDiagnosis('{{ $option->id }}')" x-on:click="open = false" wire:loading.attr="disabled" class="block w-full rounded px-3 py-2 text-left text-xs hover:bg-blush">{{ $option->name }}</button>
                                    @empty
                                        <p class="px-3 py-2 text-xs text-muted">No matching diagnoses.</p>
                                    @endforelse
                                    <button type="button" wire:click="selectDiagnosis('other')" x-on:click="open = false" wire:loading.attr="disabled" class="block w-full rounded px-3 py-2 text-left text-xs font-semibold hover:bg-blush">Other / New Diagnosis</button>
                                </div>
                                @if ($diagnosisSelection === 'other')
                                    <label for="diagnosis" class="patient-label mt-3">New diagnosis wording *</label>
                                    <input id="diagnosis" wire:model="diagnosis" maxlength="255" class="patient-input w-full">
                                    <p class="mt-1 text-[11px] text-muted">Your wording is saved with this general check-up. New catalog entries require review.</p>
                                @endif
                                <x-input-error :messages="$errors->get('diagnosisSelection')" class="mt-2" />
                                <x-input-error :messages="$errors->get('diagnosis')" class="mt-2" />
                            </div>
</div>
                    </x-disclosure>

                    <x-disclosure name="consultation-additional-care" :open="true" class="patient-card" aria-labelledby="additional-care-title">
                        <summary id="additional-care-title" class="text-sm font-semibold">Additional care documentation</summary>
                        <p id="additional-care-help" class="mt-1 text-xs leading-relaxed text-muted">Record laboratory requests above. Vaccination notes are not available in this form yet.</p>
                        <div class="mt-4 grid gap-4 sm:grid-cols-2">
                            <div><label for="consultation-vaccination" class="patient-label">Vaccination notes</label><input id="consultation-vaccination" type="text" disabled placeholder="Not available" aria-describedby="additional-care-help" class="patient-input w-full cursor-not-allowed bg-gray-50"></div>
                        </div>
                        <div x-data="{ needsFollowUp: @js(! empty($follow_up_date)) }" class="mt-5 border-t border-line pt-4">
                            <div class="flex items-start justify-between gap-4">
                                <div><label for="consultation-follow-up" class="text-xs font-semibold">Follow-up needed</label><p class="mt-1 text-[11px] text-muted">Schedule the patient's next review after completion.</p></div>
                                <label class="flex cursor-pointer items-center gap-2 rounded-lg bg-brand-blue px-3 py-2 text-xs font-medium">
                                    <input id="consultation-follow-up" type="checkbox" x-model="needsFollowUp" x-on:change="if (!needsFollowUp) $wire.set('follow_up_date', '', false)" class="rounded border-line text-ink focus:ring-brand-blue">
                                    <span x-text="needsFollowUp ? 'Yes' : 'No'">No</span>
                                </label>
                            </div>
                            <div x-cloak x-show="needsFollowUp" class="mt-4 sm:max-w-xs">
                                <label for="follow_up_date" class="patient-label">Follow-up Date</label>
                                <input id="follow_up_date" type="date" wire:model="follow_up_date" x-bind:required="needsFollowUp" x-bind:min="$wire.consultation_date" class="patient-input w-full">
                            </div>
                            <x-input-error :messages="$errors->get('follow_up_date')" class="mt-2" />
                        </div>
                    </x-disclosure>


                </div>


            </div>

            @else
                <x-prescription-form :patient="$patient" :prescription-decision="$prescriptionDecision" :medications="$medications" />
            @endif

            <footer class="mt-5 flex flex-wrap items-center justify-between gap-4">
                <p id="consultation-draft-help" class="max-w-md text-[11px] leading-relaxed text-muted">{{ $prescriptionStep ? 'Finish the prescription decision to complete the visit. Choosing No creates no prescription.' : 'Completing general check-up details opens the prescription step. Your entries are saved as a draft until the visit is finalized.' }}</p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" wire:click="saveDraft" wire:loading.attr="disabled" aria-describedby="consultation-draft-help" class="patient-button bg-white text-xs">Save Draft</button>
                    @if ($prescriptionStep)
                        <button type="button" wire:click="backToConsultation" wire:loading.attr="disabled" class="patient-button bg-white text-xs">Back to General Check-up</button>
                    @endif
                    <button type="submit" wire:loading.attr="disabled" wire:target="continueToPrescription,saveMedicalRecord,saveDraft" aria-label="{{ $prescriptionStep ? 'Save Medical Record and Complete General Check-up' : 'Complete General Check-up and Continue to Prescription' }}" class="patient-button border-transparent bg-brand-pink text-xs hover:bg-[#f598ba] disabled:cursor-not-allowed">
                        <span wire:loading.remove wire:target="continueToPrescription,saveMedicalRecord">{{ $prescriptionStep ? ($prescriptionDecision === 'yes' ? 'Save & view prescription' : 'Complete visit') : 'Complete general check-up & continue' }}</span>
                        <span wire:loading wire:target="continueToPrescription,saveMedicalRecord">Saving...</span>
                    </button>
                </div>
            </footer>
        </form>
    @else
        <section class="patient-card relative py-12 text-center"><h2 class="text-sm font-semibold">No general check-up selected</h2><p class="mt-2 text-xs text-muted">Select a patient from the queue to start general check-up.</p></section>
    @endif

    @can('diagnoses-manage')
        <livewire:diagnosis-management :consultation="true" />
    @endcan

    @if ($showMedicalRecordModal && $this->selectedMedicalRecord)
        <x-medical-record-details :record="$this->selectedMedicalRecord" />
    @endif
</div>
