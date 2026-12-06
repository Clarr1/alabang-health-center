<div x-data="{ checkInOpen: @js(request()->boolean('scan') || $selectedPatientId !== null || trim($patientSearch) !== ''), scannerOpen: @js($scanPatientId === null) }" wire:poll.10s class="relative mx-auto max-w-[1440px] px-4 py-7 text-ink sm:px-7 lg:px-8 lg:py-8">
    @php($queues = $this->queues)
    <img src="{{ asset('images/barangay-alabang.png') }}" alt="" aria-hidden="true" class="pointer-events-none absolute right-4 top-5 w-[440px] max-w-[70%] rounded-full opacity-[0.035]">
    <div class="relative mb-6 flex flex-wrap items-start justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight sm:text-[28px]">Queue management</h1>
            <p class="mt-2 text-sm text-muted">Coordinate Pre-Natal, Vaccine, and Doctor's Consultation visits.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('queues.display') }}" target="_blank" rel="noopener noreferrer" class="patient-button bg-white text-xs">Open Queue Display</a>
            @can('queue-register')
                <button x-ref="checkInToggle" type="button" x-on:click="checkInOpen = !checkInOpen; if (checkInOpen) $nextTick(() => $refs.checkInSection.querySelector('#queue-patient-search').focus())" x-bind:aria-expanded="checkInOpen" aria-controls="queue-check-in" class="patient-button border-transparent bg-brand-blue hover:bg-[#90cfe9]">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="9" cy="7" r="3"/><path d="M3 21v-3a6 6 0 0 1 12 0v3M19 10v8m-4-4h8"/></svg>
                    Check in patient
                </button>
            @endcan
        </div>
    </div>

    @if (session('success'))
        <div role="status" class="relative mb-6 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('success') }}</div>
    @endif
    @if ($errors->any())
        <div role="alert" class="relative mb-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            @foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif

    @can('queue-register')
        <section x-cloak x-show="checkInOpen" x-ref="checkInSection" id="queue-check-in" class="patient-card relative mb-6" aria-labelledby="check-in-title">
            <div class="mb-5 flex items-center justify-between gap-3"><h2 id="check-in-title" class="text-base font-semibold">Check in patient</h2><button type="button" x-on:click="checkInOpen = false; $refs.checkInToggle.focus()" class="patient-button px-3 py-2 text-xs">Close check-in</button></div>
            <button type="button" x-show="!scannerOpen" x-on:click="scannerOpen = true" class="patient-button mb-4">Scan another patient</button>
            <div x-show="scannerOpen" x-data="queueQrScanner" x-effect="if (!checkInOpen || !scannerOpen) stop()" x-on:livewire:navigating.document="stop()" x-on:pagehide.window="stop()" class="mb-5 rounded-lg border border-line p-4" aria-labelledby="queue-scan-title">
                <h3 id="queue-scan-title" class="text-sm font-semibold">Scan QR</h3>
                <p class="mt-2 text-xs text-muted">Scan a healthcare QR to identify and select the patient. Then review their details, choose a service, and click Add to Queue.</p>
                <p class="mt-1 text-xs text-muted">Older unsigned healthcare cards must be reprinted using Generate ID Card.</p>
                <div class="mt-3 flex flex-wrap gap-2">
                    <button type="button" x-on:click="start" x-bind:disabled="busy || scanning || starting" class="patient-button bg-brand-blue">Start Scanner</button>
                    <button type="button" x-show="scanning || starting" x-on:click="stop" class="patient-button">Stop Scanner</button>
                </div>
                <div x-show="cameras.length > 1" x-cloak class="mt-3">
                    <label for="queue-qr-camera" class="patient-label">Camera</label>
                    <select id="queue-qr-camera" x-model="selectedCamera" x-on:change="changeCamera" x-bind:disabled="busy" class="patient-input w-full">
                        <option value="">Prefer rear camera</option>
                        <template x-for="camera in cameras" x-bind:key="camera.id"><option x-bind:value="camera.id" x-text="camera.label"></option></template>
                    </select>
                </div>
                <p class="mt-3 text-xs text-muted">Position the patient QR inside the frame in good light and hold the card steady. Move it closer if it is not detected. Camera access requires HTTPS and your permission.</p>
                <div wire:ignore x-show="scanning" x-cloak class="relative mt-3 overflow-hidden rounded-lg bg-black">
                    <video x-ref="video" muted playsinline class="max-h-64 w-full" aria-label="QR camera preview"></video>
                    <div aria-hidden="true" class="pointer-events-none absolute inset-0 flex items-center justify-center"><div class="h-40 w-40 rounded-xl border-2 border-brand-pink"></div></div>
                </div>
                <label for="queue-qr-payload" class="patient-label mt-3">QR reader input</label>
                <input id="queue-qr-payload" x-ref="payload" x-model="payload" x-on:keydown.enter.prevent="submit()" x-bind:disabled="busy" autocomplete="off" maxlength="128" class="patient-input w-full" placeholder="Scan the card using a QR reader, then press Enter">
                <p x-show="message || $wire.scanState !== 'Successfully Assigned'" role="status" aria-live="polite" class="mt-3 text-sm font-semibold"><span x-text="message || $wire.scanState"></span></p>
                <p role="alert" x-show="cameraError" x-cloak x-text="cameraError" class="mt-2 text-sm text-red-700"></p>
                @if ($this->scanPatient)
                    @php($scannedPatient = $this->scanPatient)
                    <div class="mt-3 rounded-lg bg-blush p-3 text-sm" aria-label="Identified patient and queue result">
                        <p class="font-semibold">Patient Identified: {{ trim(implode(' ', array_filter([$scannedPatient->first_name, $scannedPatient->middle_name, $scannedPatient->last_name]))) }}</p>
                        <p>Patient ID: {{ $scannedPatient->patient_id }} · Family Number: {{ $scannedPatient->household?->family_number ?: 'Not assigned' }}</p>
                        <p>Age: {{ $scannedPatient->age ?? 'Not available' }} · Sex: {{ $scannedPatient->sex ?: 'Not recorded' }} · Born: {{ $scannedPatient->birthdate ?: 'Not recorded' }}</p>
                        @if ($this->scanQueue)
                            <p class="mt-2 font-semibold">Queue number: {{ $this->scanQueue->formattedQueueNumber() }}</p>
                            <p>Assigned service: {{ $this->scanQueue->service }}</p>
                            <p>Current queue status: {{ $this->scanQueue->statusLabel() }}</p>
                        @else
                            <p class="mt-2">Verify the patient, select a valid service below, then use Add to Queue to continue.</p>
                        @endif
                    </div>
                @endif
            </div>
            <form wire:submit="addPatient" class="space-y-4">
                <x-disclosure name="queue-patient-assignment" id="queue-patient-assignment" :open="true" class="queue-check-in-section">
                    <summary class="text-sm font-semibold">Patient and queue assignment</summary>
                    @if ($scanPatientId !== null && $scanPatientId === $selectedPatientId)
                        <p role="status" class="mb-4 text-sm font-medium text-green-800" x-data x-init="$nextTick(() => { $el.closest('details').open = true; $el.closest('details').scrollIntoView({ block: 'start' }); document.getElementById('queue-selected-service')?.focus({ preventScroll: true }); })">Patient identified successfully through QR scanning. Review the patient and choose a service before adding them to the queue.</p>
                    @endif
                    <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1.45fr)_minmax(0,1fr)]">
                        <div class="min-w-0">
                            <h3 class="mb-4 text-sm font-semibold">Patient selection</h3>
                            <label for="queue-patient-search" class="patient-label">Add an existing patient</label>
                            <input id="queue-patient-search" x-on:keydown.enter.prevent type="search" wire:model.live.debounce.300ms="patientSearch" placeholder="Patient name, Patient ID or Family ID" class="patient-input w-full">
                            <a href="{{ route('patient.information-form') }}" wire:navigate class="mt-3 inline-flex items-center gap-2 text-xs font-medium text-[#a33864] hover:underline"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="9" cy="7" r="3"/><path d="M3 21v-3a6 6 0 0 1 12 0v3M19 10v8m-4-4h8"/></svg>Register a new patient</a>
                            @if (trim($patientSearch) !== '')
                                @if ($this->familyResults->isNotEmpty())
                                    <div class="mt-4">
                                        <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-muted">Family search results</p>
                                        @foreach ($this->familyResults as $family)
                                            <div wire:key="queue-family-{{ $family->id }}" class="mb-3 overflow-x-auto rounded-md border border-line">
                                                <div class="border-b border-line bg-blush px-3 py-2">
                                                    <p class="font-semibold text-ink">{{ $family->label }}</p>
                                                    <p class="text-xs text-muted">Family ID: {{ $family->family_number }} · {{ $family->members->count() }} registered {{ $family->members->count() === 1 ? 'member' : 'members' }}</p>
                                                </div>
                                                <table class="w-full min-w-[650px] text-left text-sm">
                                                    <thead class="text-xs text-muted">
                                                        <tr>
                                                            <th scope="col" class="px-3 py-2">Family member</th>
                                                            <th scope="col" class="px-3 py-2">Patient ID</th>
                                                            <th scope="col" class="px-3 py-2">Details</th>
                                                            <th scope="col" class="px-3 py-2 text-right">Action</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody class="divide-y divide-line">
                                                        @foreach ($family->members as $member)
                                                            <tr wire:key="queue-family-member-{{ $member->patient_id }}">
                                                                <td class="px-3 py-3 font-medium">{{ $member->last_name }}, {{ $member->first_name }} {{ $member->middle_name }}</td>
                                                                <td class="px-3 py-3">#{{ $member->patient_id }}</td>
                                                                <td class="px-3 py-3 text-xs text-muted">{{ $member->age }} years · {{ $member->sex ?: 'Sex not recorded' }} · {{ $member->household_relationship ?: 'Relationship not recorded' }} · {{ $member->contact_number ?: 'No contact number' }}</td>
                                                                <td class="px-3 py-3 text-right">
                                                                    <button type="button" wire:click="selectPatient({{ $member->patient_id }})" wire:loading.attr="disabled" class="patient-button bg-brand-blue text-xs">Select / Assign to Queue</button>
                                                                </td>
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif

                                <p class="mt-4 mb-2 text-xs font-semibold uppercase tracking-wide text-muted">Individual patient search results</p>
                                @forelse ($this->patientResults as $patient)
                                    <div wire:key="queue-patient-{{ $patient->patient_id }}" class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-md border border-line p-3">
                                        <div>
                                            <p class="font-medium text-ink">{{ $patient->last_name }}, {{ $patient->first_name }} {{ $patient->middle_name }}</p>
                                            <p class="text-sm text-muted">Patient #{{ $patient->patient_id }} · Family ID: {{ $patient->household?->family_number ?: 'Not assigned' }} · {{ $patient->age }} years · {{ $patient->sex }} · {{ $patient->contact_number ?: 'No contact number' }}</p>
                                        </div>
                                        <button type="button" wire:click="selectPatient({{ $patient->patient_id }})" wire:loading.attr="disabled" class="patient-button bg-brand-blue text-xs">Select Patient</button>
                                    </div>
                                @empty
                                    @if ($this->familyResults->isEmpty())
                                        <p class="mt-3 text-sm text-muted">No matching patients or families found. Check the Patient ID, name, or Family ID and try again.</p>
                                    @else
                                        <p class="mt-3 text-sm text-muted">No individual patient matches found.</p>
                                    @endif
                                @endforelse
                            @endif

                        @if ($this->selectedPatient)
                            @php($selectedPatient = $this->selectedPatient)
                            <div class="relative mt-4 rounded-xl border border-pink-200 bg-[#fff7fb] p-4" data-selected-queue-patient>
                                <button type="button" wire:click="clearPatient" wire:loading.attr="disabled" wire:target="clearPatient" x-on:click="document.getElementById('queue-patient-search').focus()" aria-label="Remove selected patient" title="Remove selected patient" class="absolute right-2 top-2 flex h-8 w-8 items-center justify-center rounded-full text-muted transition-colors hover:bg-pink-100 hover:text-[#a33864] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-pink-400 disabled:opacity-50">
                                    <svg class="h-4 w-4" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" d="m6 6 12 12M18 6 6 18"/></svg>
                                </button>
                                <div class="flex items-start gap-3 pr-7">
                                    <x-patient-avatar :sex="$selectedPatient->effectiveValue('sex')" class="h-12 w-12" />
                                    <div class="min-w-0 flex-1"><p class="break-words text-base font-semibold">{{ $selectedPatient->first_name }} {{ $selectedPatient->middle_name }} {{ $selectedPatient->last_name }}</p><p class="mt-1 text-[11px] text-muted">Patient #{{ $selectedPatient->patient_id }} &middot; {{ $selectedPatient->age }} years &middot; {{ $selectedPatient->sex }}</p><p class="mt-1 text-[11px] text-muted">Born {{ $selectedPatient->birthdate }}</p></div>
                                    <span class="rounded-full bg-[#e8f5ee] px-3 py-1 text-[10px] font-medium text-[#216847]">&#10003; Selected</span>
                                </div>
                                @if ($scanPatientId === $selectedPatientId)
                                    <p class="mt-3 text-xs font-semibold text-[#216847]">Selected through QR scanning</p>
                                @endif
                                <p class="mt-3 text-xs">Family Number: {{ $selectedPatient->household?->family_number ?: 'Not assigned' }}</p>
                                @if ($this->selectedActiveQueue)
                                    <div role="status" class="mt-3 rounded-lg bg-yellow-100 p-3 text-sm text-yellow-800">
                                        <p class="font-semibold">Patient Already Queued · Queue number: {{ $this->selectedActiveQueue->formattedQueueNumber() }}</p>
                                        <p>Assigned service: {{ $this->selectedActiveQueue->service }}</p>
                                        <p>Current queue status: {{ $this->selectedActiveQueue->statusLabel() }}</p>
                                    </div>
                                @endif
                                <div class="mt-4 space-y-3 border-t border-pink-100 pt-4 text-xs leading-relaxed">
                                    <p class="flex items-start gap-2"><svg class="h-4 w-4 shrink-0 text-muted" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M19 10c0 5-7 11-7 11S5 15 5 10a7 7 0 0 1 14 0Z"/><circle cx="12" cy="10" r="2.5"/></svg><span class="break-words">{{ $selectedPatient->address ?: 'Address not provided' }}</span></p>
                                    <p class="flex items-center gap-2"><svg class="h-4 w-4 shrink-0 text-muted" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path stroke-linejoin="round" d="m5 3 4 1 1 5-3 2a14 14 0 0 0 6 6l2-3 5 1 1 4c-1 6-9 1-13-3S0 4 5 3Z"/></svg>{{ $selectedPatient->contact_number ?: 'No contact number' }}</p>
                                </div>
                            </div>
                        @else
                            <p class="mt-5 rounded-lg border border-dashed border-line px-4 py-6 text-xs text-muted">Select a patient, then add them to the queue.</p>
                        @endif
                            <p class="mt-4 text-[11px] leading-relaxed text-muted">Confirm the patient's details before adding them to today's queue.</p>
                        </div>
                        <section class="min-w-0 rounded-xl border border-line bg-white p-5" aria-labelledby="queue-assignment-title">
                            <div class="flex flex-wrap items-center justify-between gap-2"><h3 id="queue-assignment-title" class="text-sm font-semibold">Queue assignment</h3><span class="text-[11px] text-muted">{{ now('Asia/Manila')->format('M j, Y') }}</span></div>
                            <div class="mt-4 rounded-xl bg-[#fff3f8] px-4 py-4">
                                <div class="flex items-center justify-between gap-2"><p class="text-[11px] font-medium text-[#a33864]">Next queue number &middot; preview</p><span class="rounded-full bg-white px-4 py-1 text-[10px] text-[#a33864]">Automatic</span></div>
                                <p class="mt-1 flex flex-wrap items-baseline gap-x-5 gap-y-1"><span class="text-4xl font-semibold tabular-nums text-[#a33864]" data-queue-number-preview>{{ $this->nextQueueNumber }}</span><span class="text-[10px] text-muted">Assigned when added</span></p>
                            </div>
                            <p class="mt-4 text-[11px] leading-relaxed text-muted">The next queue number is assigned automatically when the patient is added. Numbering starts at 001 each day.</p>
                            <div class="mt-4">
                                <label for="queue-selected-service" class="patient-label">Patient service</label>
                                <select id="queue-selected-service" wire:model="selectedService" class="patient-input w-full" required>
                                    <option value="">Choose a service</option>
                                    @foreach (\App\Models\Queue::SERVICES as $serviceName)<option value="{{ $serviceName }}">{{ $serviceName }}</option>@endforeach
                                </select>
                                @error('selectedService')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                                <p class="mt-2 text-[11px] text-muted">The selected service is saved with this patient's queue visit.</p>
                            </div>
                            <div class="mt-5 border-t border-line pt-4">
                                <div class="flex flex-wrap items-center justify-between gap-2"><h4 class="text-xs font-semibold">Today's assigned queue numbers</h4><span class="rounded-full bg-[#f6f7fa] px-3 py-1 text-[10px] text-muted">{{ $this->assignedNumbers->count() }} assigned</span></div>
                                <div class="mt-4 flex max-h-40 flex-wrap gap-2 overflow-y-auto">
                                    @forelse ($this->assignedNumbers as $assignedQueue)
                                        <span wire:key="assigned-number-{{ $assignedQueue->queue_id }}" title="{{ $assignedQueue->status }}" class="rounded-full bg-blush px-3 py-1 text-xs font-semibold text-ink">{{ $assignedQueue->formattedQueueNumber() }}</span>
                                    @empty
                                        <p class="text-[11px] leading-relaxed text-muted">No queue numbers have been assigned today.</p>
                                    @endforelse
                                </div>
                                <p class="mt-6 text-[10px] leading-relaxed text-muted">Includes Completed, Cancelled, and No Show visits.</p>
                            </div>
                        </section>
                    </div>
                </x-disclosure>
                <footer class="justify-between">
                    <div class="text-xs"><p class="font-medium">{{ $this->selectedPatient ? trim($this->selectedPatient->first_name.' '.$this->selectedPatient->last_name).' selected' : 'No patient selected' }}</p><p class="mt-1 text-[11px] text-muted">A queue number will be assigned after check-in.</p></div>
                    <button type="submit" wire:loading.attr="disabled" @disabled($selectedPatientId === null || $this->selectedActiveQueue !== null) class="patient-button border-transparent bg-brand-pink px-6 text-xs disabled:cursor-not-allowed" wire:target="addPatient,scanQr">Add to Queue <span aria-hidden="true">&rarr;</span></button>
                </footer>
            </form>

        </section>
    @endcan

    <div class="relative mb-5"><livewire:queue-dashboard /></div>

    <section class="patient-card relative" aria-labelledby="queue-directory-title">
        <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 id="queue-directory-title" class="text-base font-semibold">{{ $queueDate === now('Asia/Manila')->toDateString() ? "Today's queue" : 'Queue history' }}</h2>
                <p class="mt-1 text-xs text-muted">{{ number_format($queues->total()) }} matching {{ $queues->total() === 1 ? 'visit' : 'visits' }} · {{ $queueDate }} · Times in Asia/Manila</p>
            </div>
            <span wire:loading.delay role="status" class="text-xs text-muted" wire:target="gotoPage,nextPage,previousPage,patientSearch,status,queueDate,search,selectPatient,changeStatus,addPatient">Updating queue…</span>
        </div>
        <div class="mb-5 flex gap-2 rounded-lg bg-[#f6f7fa] px-3 py-3 text-[11px] leading-relaxed text-muted">
            <svg class="mt-0.5 h-3.5 w-3.5 shrink-0 text-ink" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v6m0-10v1"/></svg>
            <p>Queue numbers follow the existing workflow. Priority tagging and station/room assignments are not available yet.</p>
        </div>
        <div class="mb-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <div>
                <label for="queue-status" class="patient-label">Stage / Status</label>
                <select id="queue-status" wire:model.live="status" class="patient-input w-full">
                    <option value="">All statuses</option>
                    @foreach (\App\Models\Queue::STATUSES as $queueStatus)<option value="{{ $queueStatus }}">{{ match ($queueStatus) { 'Waiting' => 'Awaiting Vital Signs', 'Vital Signs' => 'Vital Signs in Progress', 'Ready for Consultation' => 'Waiting for Assigned Service', 'In Consultation' => 'In Service', default => $queueStatus } }}</option>@endforeach
                </select>
            </div>
            <div>
                <label for="queue-date" class="patient-label">Queue date</label>
                <input id="queue-date" type="date" wire:model.live="queueDate" class="patient-input w-full">
            </div>
            <div>
                <label for="queue-service" class="patient-label">Service</label>
                <select id="queue-service" wire:model.live="service" class="patient-input w-full">
                    <option value="">All Services</option>
                    @foreach (\App\Models\Queue::SERVICES as $serviceName)<option value="{{ $serviceName }}">{{ $serviceName }}</option>@endforeach
                </select>
            </div>
            <div>
                <label for="queue-search" class="patient-label">Search queue / patient</label>
                <input id="queue-search" type="search" wire:model.live.debounce.300ms="search" placeholder="Queue number, name or ID…" class="patient-input w-full">
            </div>
        </div>
        <div wire:loading.class="opacity-50" wire:target="search,status,queueDate,gotoPage,nextPage,previousPage,changeStatus">
            <div class="overflow-x-auto rounded-t-md" tabindex="0" role="region" aria-label="Queue table, scroll horizontally for all columns">
                <table class="w-full min-w-[850px] text-left text-xs">
                    <thead class="bg-[#f6f7fa] text-[10px] text-muted">
                        <tr>
                            <th scope="col" class="px-3 py-3 font-semibold">Queue</th>
                            <th scope="col" class="px-3 py-3 font-semibold">Patient</th>
                            <th scope="col" class="px-3 py-3 font-semibold">Check-in</th>
                            <th scope="col" class="px-3 py-3 font-semibold">Service</th>
                            <th scope="col" class="px-3 py-3 font-semibold">Stage / Status</th>
                            <th scope="col" class="px-3 py-3 font-semibold">Vital Signs</th>
                            <th scope="col" class="px-3 py-3 font-semibold">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line border-b border-line">
                        @forelse ($queues as $queue)
                            <tr wire:key="queue-{{ $queue->queue_id }}-{{ $queue->status }}" class="transition-colors hover:bg-blush/60">
                                <td class="px-3 py-4 text-base font-semibold tabular-nums">{{ $queue->formattedQueueNumber() }}</td>
                                <td class="px-3 py-4">
                                    <span class="block font-medium">{{ trim(implode(' ', array_filter([$queue->patient?->first_name, $queue->patient?->middle_name, $queue->patient?->last_name]))) ?: 'Patient unavailable' }}</span>
                                    <span class="mt-1 block text-[11px] text-muted">Patient #{{ $queue->patient_id }}</span>
                                </td>
                                <td class="whitespace-nowrap px-3 py-4">{{ $queue->queue_date->format('M j, Y') }}<span class="mt-1 block text-muted">{{ $queue->created_at->timezone('Asia/Manila')->format('h:i A') }}</span></td>
                                <td class="px-3 py-4"><span class="rounded-full bg-blush px-3 py-1 text-xs font-medium">{{ $queue->service }}</span></td>
                                <td class="px-3 py-4">
                                    <span @class(['inline-block min-w-20 whitespace-nowrap rounded-full px-3 py-1.5 text-center text-[10px] font-medium',
                                        'bg-[#fff2f7] text-[#a33864]' => $queue->status === 'In Consultation',
                                        'bg-[#edf6fb] text-[#315b74]' => in_array($queue->status, ['Called', 'Vital Signs', 'Ready for Consultation'], true),
                                        'bg-[#fff5e5] text-[#9b620d]' => $queue->status === 'Waiting',
                                        'bg-[#e9ebf0]' => in_array($queue->status, \App\Models\Queue::TERMINAL_STATUSES, true),
                                    ])>{{ $queue->statusLabel() }}</span>
                                </td>
                                <td class="px-3 py-4">{{ $queue->vitalSign && (int) $queue->vitalSign->patient_id === (int) $queue->patient_id ? 'Completed' : 'Pending' }}</td>
                                <td class="px-3 py-3">
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if ($queue->service !== \App\Models\Queue::CONSULTATION_SERVICE)
                                            @can('queue-consult')
                                                <a href="{{ route($queue->service === 'Pre-Natal' ? 'pre-natal.index' : 'vaccine.index', ['patient' => $queue->patient_id]) }}" wire:navigate class="patient-button px-3 py-2 text-xs">View {{ $queue->service }} queue</a>
                                            @endcan
                                        @endif
                                        @foreach ($queue->actions() as $nextStatus => $label)
                                            @can('queue-transition', $nextStatus)
                                                @if ($nextStatus === 'Ready for Consultation')
                                                    <a href="{{ route('queues.vital-signs', ['patient_id' => $queue->patient_id, 'queue_id' => $queue->queue_id]) }}" wire:navigate class="patient-button whitespace-nowrap px-3 py-2 text-xs">Record Vital Signs</a>
                                                @elseif ($nextStatus === 'Completed')
                                                    <a href="{{ $queue->service === \App\Models\Queue::CONSULTATION_SERVICE ? route('queues.consultation', ['patient_id' => $queue->patient_id, 'queue_id' => $queue->queue_id]) : route($queue->service === 'Pre-Natal' ? 'pre-natal.index' : 'vaccine.index', ['queue' => $queue->queue_id]) }}" wire:navigate class="patient-button whitespace-nowrap px-3 py-2 text-xs">Complete {{ $queue->service === \App\Models\Queue::CONSULTATION_SERVICE ? 'Consultation' : $queue->service }}</a>
                                                @else
                                                    <button type="button" wire:click="changeStatus({{ $queue->queue_id }}, '{{ $queue->status }}', '{{ $nextStatus }}')" wire:confirm="{{ $label }} for queue #{{ $queue->formattedQueueNumber() }}?" wire:loading.attr="disabled" @class(['patient-button whitespace-nowrap px-4 py-2 text-xs', 'border-transparent bg-brand-pink hover:bg-pink-200' => $nextStatus === 'Called', 'bg-white text-[#a33864]' => $nextStatus === 'Cancelled'])>{{ $label }}</button>
                                                @endif
                                            @endcan
                                        @endforeach
                                        @if (in_array($queue->status, \App\Models\Queue::TERMINAL_STATUSES, true))
                                            @if ($queue->medicalRecord)
                                                @can('medical-records-view')
                                                <a href="{{ route('medical-records.show', ['record' => $queue->patient_id]) }}" wire:navigate class="patient-button px-3 py-2 text-xs">View visit</a>
                                                @endcan
                                            @endif
                                            <span class="text-[11px] text-muted">Visit closed</span>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="h-2"></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($queues->isEmpty())
                <div class="border-b border-line px-4 py-10 text-center">
                    <p class="text-sm font-semibold">No patients are queued for this date or match these filters.</p>
                    <p class="mt-2 text-xs text-muted">Try another date or search, or check in an existing patient.</p>
                </div>
            @endif
            <nav class="mt-4 flex flex-wrap items-center justify-between gap-3" aria-label="Queue pagination">
                <p class="text-xs text-muted">Showing {{ $queues->firstItem() ?? 0 }}–{{ $queues->lastItem() ?? 0 }} of {{ number_format($queues->total()) }} visits · Completed visits retained in history</p>
                <div class="flex items-center gap-2">
                    <button type="button" wire:click="previousPage" wire:loading.attr="disabled" @disabled($queues->onFirstPage()) class="patient-button px-3 py-2 text-xs disabled:cursor-not-allowed disabled:bg-[#f1f3f7]">Previous</button>
                    <span aria-current="page" aria-label="Current page {{ $queues->currentPage() }}" class="rounded-lg bg-brand-blue px-3 py-2 text-xs font-semibold">{{ $queues->currentPage() }}</span>
                    <button type="button" wire:click="nextPage" wire:loading.attr="disabled" @disabled(! $queues->hasMorePages()) class="patient-button px-3 py-2 text-xs disabled:cursor-not-allowed disabled:bg-[#f1f3f7]">Next page</button>
                </div>
            </nav>
        </div>
    </section>
</div>
