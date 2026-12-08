<div x-data="{ scannerOpen: false }" wire:poll.60s class="patient-page relative isolate {{ $showPatientModal || $showCardModal ? 'z-50' : '' }} mx-auto max-w-[1440px] px-4 py-7 text-ink sm:px-7 lg:px-8 lg:py-8">
    <img src="{{ asset('images/barangay-alabang.png') }}" alt="" aria-hidden="true" class="pointer-events-none absolute right-4 top-5 -z-10 w-[440px] rounded-full max-w-[70%] opacity-[0.035]">
    <div class="mb-6 flex flex-wrap items-start justify-between gap-4">
        <div>
            <nav aria-label="Breadcrumb" class="mb-2 text-xs text-muted"><ol class="flex flex-wrap items-center gap-2"><li>Patient Management</li><li aria-hidden="true">/</li><li aria-current="page">Patient Record</li></ol></nav>
            <h1 class="text-2xl font-semibold tracking-tight sm:text-[28px]">Patient Record</h1>
            <p class="mt-2 text-sm text-muted">Find an existing patient before creating a new registration.</p>
        </div>
        @can('queue-register')
        <a href="{{ route('patient.information-form') }}" wire:navigate class="patient-button border-transparent bg-brand-pink hover:bg-[#f598ba]">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="9" cy="7" r="3"/><path d="M3 21v-3a6 6 0 0 1 12 0v3M19 10v8m-4-4h8"/></svg>
            Register patient
        </a>
        @endcan
    </div>

    <x-patient-record-nav />
    <section class="patient-card mb-6" aria-label="Patient search and filters">
        <x-form-progress :steps="[1 => 'Find a patient']" label="Patient search" />
        <form wire:submit="$refresh">
            <label for="patient-table-search" class="patient-label">Search by name or unique patient ID</label>
            <div class="flex flex-wrap gap-3">
                <input id="patient-table-search" type="search" wire:model.live.debounce.300ms="search" placeholder="Search patients…" class="patient-input min-w-0 flex-1 basis-48">
                <button type="submit" class="patient-button border-transparent bg-brand-blue hover:bg-[#90cfe9]" wire:loading.attr="disabled" wire:target="search,recordStatus,sex,lastVisit">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="10" cy="10" r="6"/><path d="m15 15 5 5"/></svg>
                    Search
                </button>
                @can('patient-records-view')
                <button type="button" x-on:click="scannerOpen = true" class="patient-button bg-white">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M3 8V4a1 1 0 0 1 1-1h4m8 0h4a1 1 0 0 1 1 1v4M3 16v4a1 1 0 0 0 1 1h4m8 0h4a1 1 0 0 0 1-1v-4M7 12h10"/></svg>
                    Scan QR
                </button>
                @endcan
            </div>
            <div class="mt-4 grid gap-4 sm:grid-cols-3">
                <div>
                    <label for="patient-record-status" class="patient-label">Record status</label>
                    <select id="patient-record-status" wire:model.live="recordStatus" class="patient-input w-full">
                        <option value="">All records</option>
                        @foreach ($this->recordStatuses as $status)
                            <option value="{{ $status }}">{{ $status }} records</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="patient-sex" class="patient-label">Sex</label>
                    <select id="patient-sex" wire:model.live="sex" class="patient-input w-full">
                        <option value="">All</option>
                        <option value="Female">Female</option>
                        <option value="Male">Male</option>
                    </select>
                </div>
                <div>
                    <label for="patient-last-visit" class="patient-label">Last visit</label>
                    <select id="patient-last-visit" wire:model.live="lastVisit" class="patient-input w-full">
                        <option value="">Any date</option>
                        <option value="today">Today</option>
                        <option value="week">Last 7 days</option>
                        <option value="month">Last 30 days</option>
                        <option value="never">No visits yet</option>
                    </select>
                </div>
            </div>
        </form>
        @can('patient-records-view')
        <div x-data="queueQrScanner" x-init="$watch('scannerOpen', open => { if (open) start(); else stop(); })" x-show="scannerOpen" x-cloak x-on:patient-qr-found="scannerOpen = false" x-on:livewire:navigating.document="stop()" x-on:pagehide.window="stop()" class="mt-4 rounded-lg border border-line p-4" aria-labelledby="patient-scan-title">
            <div class="flex items-center justify-between gap-3">
                <h2 id="patient-scan-title" class="text-sm font-semibold">Scan patient QR</h2>
                <button type="button" x-on:click="scannerOpen = false; stop()" class="patient-button">Close scanner</button>
            </div>
            <p class="mt-2 text-xs text-muted">Scan a current healthcare ID card to view the patient's existing details. Older unsigned cards must be reprinted using Generate ID Card.</p>
            <x-patient-qr-controls prefix="patient" />
            <p x-show="message" x-text="message" role="status" aria-live="polite" class="mt-3 text-sm font-semibold"></p>
            @error('qr')<p role="alert" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        @endcan
    </section>

    <section class="patient-card" aria-labelledby="patient-directory-title">
        <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 id="patient-directory-title" class="text-base font-semibold">Patient directory</h2>
                <p class="mt-1 text-xs text-muted">{{ number_format($this->activePatientCount) }} active patient records · Newest registered first</p>
            </div>
            <div class="ml-auto flex flex-wrap items-center justify-end gap-3">
                <span wire:loading.delay role="status" class="text-xs text-muted" wire:target="gotoPage,nextPage,previousPage,search,recordStatus,sex,lastVisit,viewPatient,generateIdCard,resetFilters,closePatientModal,closeCardModal">Loading patients…</span>
                @can('patient-records-view')
                <button type="button" wire:click="exportToExcel" wire:loading.attr="disabled" wire:target="exportToExcel,search,recordStatus,sex,lastVisit,resetFilters" aria-describedby="patient-export-description" class="patient-button bg-white disabled:opacity-50">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M12 3v12m-4-4 4 4 4-4M4 16v4h16v-4"/></svg>
                    <span wire:loading.remove wire:target="exportToExcel">Export</span>
                    <span wire:loading wire:target="exportToExcel" role="status">Exporting…</span>
                </button>
                @endcan
            </div>
        </div>
        @can('patient-records-view')
        <p id="patient-export-description" class="mb-4 text-xs text-muted">Excel export includes all patients matching the current search and filters, across all pages.</p>
        @endcan
        @error('export')<p role="alert" class="mb-4 text-sm text-red-600">{{ $message }}</p>@enderror
        <div wire:loading.class="opacity-50" wire:target="search,recordStatus,sex,lastVisit,resetFilters,gotoPage,nextPage,previousPage">
            <div class="overflow-x-auto rounded-t-md" tabindex="0" role="region" aria-label="Patient directory table, scroll horizontally for all columns">
                <table class="w-full min-w-[850px] text-left text-xs">
                    <thead class="bg-blush text-[11px] font-medium">
                        <tr>
                            <th scope="col" class="px-3 py-3 font-semibold">Patient / Unique ID</th>
                            <th scope="col" class="px-3 py-3 font-semibold">Age / Sex</th>
                            <th scope="col" class="px-3 py-3 font-semibold">Family Number</th>
                            <th scope="col" class="px-3 py-3 font-semibold" >Barangay / Address</th>
                            <th scope="col" class="px-3 py-3 font-semibold">Contact</th>
                            <th scope="col" class="px-3 py-3 font-semibold">Registered</th>
                            <th scope="col" class="px-3 py-3 font-semibold">Last visit</th>
                            <th scope="col" class="px-3 py-3 font-semibold">Status</th>
                            <th scope="col" class="px-3 py-3 font-semibold">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line border-b border-line">
                        @forelse ($this->patients as $patient)
                            <tr wire:key="patient-{{ $patient->patient_id }}" class="transition-colors hover:bg-blush/60">
                                <td class="px-3 py-4">
                                    <span class="block font-semibold">{{ trim(implode(' ', array_filter([$patient->first_name, $patient->middle_name, $patient->last_name]))) }}</span>
                                    <span class="mt-1 block text-[11px] text-muted">{{ $patient->patient_id }}</span>
                                </td>
                                <td class="whitespace-nowrap px-3 py-4">{{ $patient->age ?? '—' }} · {{ $patient->sex ?: 'Not available' }}</td>
                                <td class="whitespace-nowrap px-3 py-4">@if ($patient->household)@can('queue-view')<a href="{{ route('families.show', $patient->household) }}" wire:navigate class="underline underline-offset-4">{{ $patient->household->family_number }}</a>@else{{ $patient->household->family_number }}@endcan @else Not assigned @endif</td>
                                <td class="max-w-[180px] px-3 py-4"><span class="line-clamp-2" title="{{ $patient->address }}">{{ $patient->address ?: 'Not available' }}</span></td>
                                <td class="whitespace-nowrap px-3 py-4">{{ $patient->contact_number ?: 'Not provided.' }}</td>
                                <td class="whitespace-nowrap px-3 py-4">{{ $patient->registration_date ? \Illuminate\Support\Carbon::parse($patient->registration_date)->format('d M Y') : 'Not provided.' }}</td>
                                <td class="whitespace-nowrap px-3 py-4">{{ $patient->last_visit_at ? \Illuminate\Support\Carbon::parse($patient->last_visit_at, 'Asia/Manila')->format('d M Y') : 'No visits yet' }}</td>
                                <td class="px-3 py-4"><span class="inline-block rounded bg-[#e9ebf0] px-2 py-1 text-[11px] font-medium">{{ $patient->status ?: 'Not available' }}</span></td>
                                <td class="px-3 py-3">
                                    <div class="flex items-center gap-2 whitespace-nowrap">
                                        <button type="button" wire:click="viewPatient({{ $patient->patient_id }})" wire:loading.attr="disabled" class="patient-button px-3 py-2 text-xs">Open record</button>
                                        @can('queue-register')
                                            <a href="{{ route('patients.edit', $patient) }}" wire:navigate class="rounded px-1 py-2 text-xs font-medium hover:text-pink-700 focus-visible:outline-pink-500">Edit</a>
                                        @endcan
                                        <button type="button" wire:click="generateIdCard({{ $patient->patient_id }})" wire:loading.attr="disabled" wire:target="generateIdCard" class="rounded px-1 py-2 text-xs font-medium text-muted hover:text-ink disabled:opacity-50">Generate ID Card</button>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="9" class="px-4 py-12 text-center">
                                <p class="text-sm font-semibold">No patients found.</p>
                                <p class="mt-2 text-xs text-muted">Try another name or patient ID, or adjust the filters.</p>
                                @if ($search !== '' || $recordStatus !== '' || $sex !== '' || $lastVisit !== '')
                                    <button type="button" wire:click="resetFilters" class="patient-button mt-4 text-xs">Clear search and filters</button>
                                @endif
                            </td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <nav class="mt-4 flex flex-wrap items-center justify-between gap-3" aria-label="Patient pagination">
                <p class="text-xs text-muted">Showing {{ $this->patients->firstItem() ?? 0 }}–{{ $this->patients->lastItem() ?? 0 }} of {{ number_format($this->patients->total()) }} patients</p>
                <div class="flex items-center gap-2">
                    <button type="button" wire:click="previousPage" wire:loading.attr="disabled" @disabled($this->patients->onFirstPage()) class="patient-button px-3 py-2 text-xs disabled:cursor-not-allowed disabled:bg-[#f1f3f7]">Previous</button>
                    @foreach ($this->patients->getUrlRange(max(1, $this->patients->currentPage() - 1), min($this->patients->lastPage(), $this->patients->currentPage() + 1)) as $page => $url)
                        <button type="button" wire:key="patient-page-{{ $page }}" wire:click="gotoPage({{ $page }})" wire:loading.attr="disabled" aria-label="Go to page {{ $page }}"
                                @if ($page === $this->patients->currentPage()) aria-current="page" @endif
                                @class(['patient-button px-3 py-2 text-xs', 'border-brand-blue bg-brand-blue' => $page === $this->patients->currentPage()])>{{ $page }}</button>
                    @endforeach
                    <button type="button" wire:click="nextPage" wire:loading.attr="disabled" @disabled(! $this->patients->hasMorePages()) class="patient-button px-3 py-2 text-xs disabled:cursor-not-allowed disabled:bg-[#f1f3f7]">Next</button>
                </div>
            </nav>
        </div>
    </section>
    <aside class="mt-6 flex gap-3 rounded-lg border border-line bg-blush/70 px-4 py-4 text-xs" aria-label="Identity check">
        <svg class="mt-0.5 h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v6m0-10v1"/></svg>
        <div><p class="font-medium">Identity check</p><p class="mt-1 leading-relaxed text-muted">Confirm the patient's full name and birthdate before opening or updating a record. QR identification does not display clinical information.</p></div>
    </aside>

    @if ($showPatientModal && $this->selectedPatient)
        <div x-data x-init="$nextTick(() => $refs.patientClose.focus())" x-trap.inert.noscroll="true" x-on:keydown.escape.window="$wire.closePatientModal()" class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true" aria-labelledby="patient-modal-title">
            <div class="flex min-h-screen items-center justify-center bg-gray-900/50 px-4 py-8">
                @php($detailPatient = $this->selectedPatient)
                <section class="w-full min-w-0 max-w-4xl rounded-2xl bg-[#fff9fc] p-4 text-ink shadow-xl sm:p-6" aria-label="Patient details content">
                    <div class="mb-5 flex items-center justify-between gap-4"><h2 id="patient-modal-title" class="text-lg font-semibold">Patient Details</h2><button x-ref="patientClose" type="button" wire:click="closePatientModal" class="patient-button bg-white text-xs">Close</button></div>
                    <section class="patient-card flex items-start gap-4" aria-label="Patient identity">
                        <x-patient-avatar :sex="$detailPatient->sex" class="h-16 w-16 sm:h-20 sm:w-20" />
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-x-4 gap-y-2"><h3 class="break-words text-lg font-semibold tracking-tight sm:text-xl">{{ trim(implode(' ', array_filter([$detailPatient->first_name, $detailPatient->middle_name, $detailPatient->last_name]))) ?: 'Not available' }}</h3><span @class(['rounded-full px-3 py-1 text-[10px] font-medium', 'bg-[#e8f5ee] text-[#216847]' => $detailPatient->status === 'Active', 'bg-slate-100 text-muted' => $detailPatient->status !== 'Active'])>{{ $detailPatient->status ?: 'Not available' }}</span></div>
                            <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-xs text-muted"><span class="rounded bg-[#f6f7fa] px-2.5 py-1 font-medium text-ink">Patient #{{ $detailPatient->patient_id }}</span><span>{{ $detailPatient->sex ?: 'Not available' }}</span><span class="border-l border-line pl-4">{{ $detailPatient->age ?? 'Not available' }} years</span></div>
                        </div>
                    </section>
                    <div class="mt-4 grid items-stretch gap-4 sm:grid-cols-2">
                        <section class="patient-card min-w-0" aria-labelledby="patient-personal-title">
                            <h3 id="patient-personal-title" class="text-sm font-semibold">Patient Information</h3>
                            <dl class="mt-5 grid gap-x-5 gap-y-4 text-xs sm:grid-cols-2">
                                <div><dt class="text-[11px] text-muted">Birthdate</dt><dd class="mt-1">{{ $detailPatient->birthdate ? \Illuminate\Support\Carbon::parse($detailPatient->birthdate)->format('d M Y') : 'Not available' }}</dd></div>
                                <div><dt class="text-[11px] text-muted">Age / Sex</dt><dd class="mt-1">{{ $detailPatient->age ?? 'Not available' }} &middot; {{ $detailPatient->sex ?: 'Not available' }}</dd></div>
                                <div><dt class="text-[11px] text-muted">Contact number</dt><dd class="mt-1 break-words">{{ $detailPatient->contact_number ?: 'Not available' }}</dd></div>
                                <div><dt class="text-[11px] text-muted">Emergency contact</dt><dd class="mt-1 whitespace-pre-line break-words">{{ $detailPatient->emergencyContactName() ?: ($detailPatient->emergency_contact ?: 'Not available') }}</dd></div>
                            </dl>
                        </section>
                        <section class="patient-card min-w-0" aria-labelledby="patient-registration-title">
                            <h3 id="patient-registration-title" class="text-sm font-semibold">Registration</h3>
                            <dl class="mt-5 grid gap-4 text-xs sm:grid-cols-2">
                                <div class="sm:col-span-2"><dt class="text-[11px] text-muted">Address</dt><dd class="mt-1 whitespace-pre-line break-words leading-relaxed">{{ $detailPatient->address ?: 'Not available' }}</dd></div>
                                <div><dt class="text-[11px] text-muted">Registration date</dt><dd class="mt-1">{{ $detailPatient->registration_date ? \Illuminate\Support\Carbon::parse($detailPatient->registration_date)->format('d M Y') : 'Not available' }}</dd></div>
                                <div><dt class="text-[11px] text-muted">Status</dt><dd class="mt-1">{{ $detailPatient->status ?: 'Not available' }}</dd></div>
                            </dl>
                            @can('medical-records-view')
                                <div class="mt-5 flex flex-wrap gap-2 border-t border-line pt-4 text-[11px] text-muted"><span class="rounded-full bg-[#f6f7fa] px-3 py-1">{{ $detailPatient->vitalSigns->count() }} vital signs recorded</span><span class="rounded-full bg-[#fff2f7] px-3 py-1 text-[#a33864]">{{ $detailPatient->medicalRecords->count() }} medical records</span></div>
                            @endcan
                        </section>
                    </div>
                    @can('medical-records-view')
                        <section class="patient-card mt-4" aria-labelledby="patient-recent-vitals-title">
                            <h3 id="patient-recent-vitals-title" class="text-sm font-semibold">Recent Vital Signs</h3>
                            <div class="mt-4 space-y-3">
                                @forelse ($detailPatient->vitalSigns->sortByDesc('recorded_at')->take(3) as $vitalSign)
                                    <article class="rounded-xl bg-[#f6f7fa] p-4">
                                        <div class="flex flex-wrap items-center justify-between gap-2 text-[11px]"><p class="font-medium">{{ $vitalSign->recorded_at?->timezone('Asia/Manila')->format('d M Y, h:i A') ?: 'Not available' }}</p><p class="text-muted">Recorded by {{ $vitalSign->recordedBy?->name ?: 'Not available' }}</p></div>
                                        <dl class="mt-3 grid grid-cols-2 gap-4 text-xs"><div><dt class="text-[10px] text-muted">Blood pressure (BP)</dt><dd class="mt-1 text-lg font-semibold">{{ $vitalSign->blood_pressure ?: 'Not available' }} @if (filled($vitalSign->blood_pressure))<span class="text-[10px] font-normal text-muted">mmHg</span>@endif</dd></div><div><dt class="text-[10px] text-muted">Temperature</dt><dd class="mt-1 text-lg font-semibold">{{ $vitalSign->temperature ?? 'Not available' }} @if ($vitalSign->temperature !== null)<span class="text-[10px] font-normal text-muted">&deg;C</span>@endif</dd></div></dl>
                                    </article>
                                @empty<p class="rounded-lg bg-[#f6f7fa] px-4 py-5 text-xs text-muted">No vital signs recorded.</p>@endforelse
                            </div>
                        </section>
                        <section class="patient-card mt-4" aria-labelledby="patient-recent-records-title">
                            <h3 id="patient-recent-records-title" class="text-sm font-semibold">Medical Records</h3>
                            <div class="mt-4 divide-y divide-line">
                                @forelse ($detailPatient->medicalRecords->sortByDesc('consultation_date')->take(3) as $medicalRecord)
                                    <article class="flex items-start gap-3 py-3 first:pt-0 last:pb-0"><div class="flex h-12 w-12 shrink-0 flex-col items-center justify-center rounded-lg bg-[#fff2f7] text-[#a33864]"><span class="text-lg font-semibold leading-none">{{ $medicalRecord->consultation_date?->format('d') ?: '?' }}</span><span class="mt-1 text-[9px] uppercase">{{ $medicalRecord->consultation_date?->format('M Y') }}</span></div><div class="min-w-0"><h4 class="break-words text-sm font-semibold">{{ $medicalRecord->diagnosis ?: 'Not available' }}</h4><p class="mt-1 text-[11px] text-muted">Handled by {{ $medicalRecord->handledBy?->name ?: 'Not available' }}</p></div></article>
                                @empty<p class="rounded-lg bg-[#f6f7fa] px-4 py-5 text-xs text-muted">No medical records found.</p>@endforelse
                            </div>
                        </section>
                    @endcan
                </section>
            </div>
        </div>
    @endif
    @if ($showCardModal && $cardPatientId)
        <div wire:key="patient-card-modal-{{ $cardPatientId }}" x-data="{ cardReady: false }" x-init="$nextTick(() => $refs.close.focus())" x-trap.inert.noscroll="true" x-on:keydown.escape.window="$wire.closeCardModal()" class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-gray-900/50 px-4 py-8" role="dialog" aria-modal="true" aria-labelledby="card-modal-title" wire:click.self="closeCardModal">
            <section class="w-full max-w-lg rounded-xl bg-white p-6 shadow-xl">
                <div class="mb-5 flex items-center justify-between gap-4">
                    <h2 id="card-modal-title" class="text-lg font-semibold text-gray-900">Patient Identification Card</h2>
                    <button x-ref="close" type="button" wire:click="closeCardModal" class="rounded-md border border-gray-300 px-3 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Close</button>
                </div>
                <div class="overflow-x-auto rounded-lg bg-gray-100 p-4">
                    <iframe x-ref="card" x-on:load="cardReady = true" src="{{ route('patients.card.show', $cardPatientId) }}" title="Patient {{ $cardPatientId }} healthcare card front and back preview" class="mx-auto block border-0 bg-white shadow" style="width: 85.60mm; height: 107.96mm;"></iframe>
                </div>
                <p class="mt-3 text-xs text-gray-500">Front and back on one A4 page, each 85.60 × 53.98 mm. Print at actual size (100%) with browser headers and footers disabled.</p>
                <div class="mt-5 flex flex-wrap justify-end gap-3">
                    <a href="{{ route('patients.card.download', $cardPatientId) }}" class="rounded-md bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-500">Download PDF</a>
                    <button type="button" x-bind:disabled="!cardReady" x-on:click="$refs.card.contentWindow.focus(); $refs.card.contentWindow.print()" class="rounded-md border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 disabled:opacity-50">Print</button>
                </div>
            </section>
        </div>
    @endif
</div>
