@php
    $service = \App\Services\PatientClinicalHistory::service($record);
    $date = \App\Services\PatientClinicalHistory::date($record);
    $entryId = ($record instanceof \App\Models\PrenatalRecord ? 'prenatal' : 'vaccine').'-'.$record->getKey();
    $parameters = ['patient' => $patient, 'record' => $record->getKey(), 'service' => $service, ...($familyHouseholdId !== null ? ['familyHouseholdId' => $familyHouseholdId] : [])];
    $summaryFields = $service === 'Pre-Natal'
        ? ['parity' => 'Parity', 'aog' => 'Gestational age', 'lmp' => 'LMP', 'edc' => 'EDC']
        : ['first_visit_date' => 'First visit date', 'newborn_screening' => 'Newborn screening', 'feeding_type' => 'Type of feeding', 'nutritional_status' => 'Nutritional status'];
    $effectiveFormData = $record->effectiveFormData();
@endphp
<article wire:key="service-row-{{ $service }}-{{ $record->getKey() }}" aria-labelledby="service-title-{{ $entryId }}" class="min-w-0 space-y-5" x-data="{ open: false }" x-on:keydown.escape.window="open = false">
    <div class="overflow-hidden rounded-xl border border-line bg-white">
        <div class="p-4 sm:p-5">
            <div class="flex flex-wrap items-start justify-between gap-3 border-b border-line pb-5">
                <div class="flex w-full min-w-0 items-start gap-4 sm:w-auto sm:flex-1">
                    <div class="flex h-16 w-16 shrink-0 items-center justify-center rounded-xl bg-[#fff2f7] text-[#a33864]">
                        @if ($date)
                            <time datetime="{{ $date->toDateString() }}" class="text-center"><span class="block text-2xl font-semibold leading-none">{{ $date->format('d') }}</span><span class="mt-1 block text-[9px] font-medium uppercase tracking-wide">{{ $date->format('M Y') }}</span></time>
                        @else
                            <span class="text-center text-[10px]">Date not provided</span>
                        @endif
                    </div>
                    <div class="min-w-0 pt-1">
                        <p class="mb-2 text-xs font-semibold text-muted">{{ $service }} @if ($record->queue) &middot; Queue {{ $record->queue->formattedQueueNumber() }} @endif</p>
                        <h4 id="service-title-{{ $entryId }}" class="break-words text-lg font-semibold leading-snug sm:text-xl">{{ $service === 'Pre-Natal' ? 'Pre-Natal visit' : 'Vaccination visit' }}</h4>
                        <p class="mt-2 text-xs leading-relaxed text-muted">{{ $record->clinician?->name ?: 'Not provided.' }} &middot; Saved {{ $record->created_at?->timezone('Asia/Manila')->format('d M Y') ?: 'Not provided.' }}</p>
                    </div>
                </div>
                <span @class(['ml-auto inline-flex shrink-0 items-center gap-2 rounded-full px-3 py-1.5 text-[11px] font-medium', 'bg-[#e8f5ee] text-[#216847]' => $record->queue?->status === 'Completed', 'bg-[#f6f7fa] text-muted' => $record->queue?->status !== 'Completed'])>
                    <svg class="h-3.5 w-3.5" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" stroke-linejoin="round" d="m8 12 3 3 5-6"/></svg>
                    {{ $record->queue?->status === 'Completed' ? 'Finalized' : 'Saved' }}
                </span>
            </div>
            <dl class="mt-5 grid gap-x-8 gap-y-5 text-sm sm:grid-cols-2">
                @foreach ($summaryFields as $field => $label)
                    @php
                        $value = $effectiveFormData[$field] ?? null;
                        $value = is_array($value) ? implode(', ', $value) : $value;
                    @endphp
                    <div class="min-w-0"><dt class="text-[11px] text-muted">{{ $label }}</dt><dd @class(['mt-1 whitespace-pre-line break-words leading-relaxed', 'text-muted' => blank($value)])>{{ filled($value) ? $value : 'Not recorded' }}</dd></div>
                @endforeach
                @if ($service === 'Vaccine')
                    <div class="min-w-0 sm:col-span-2">
                        <dt class="text-[11px] text-muted">Vaccines administered</dt>
                        <dd class="mt-1.5">
                            @if (filled($effectiveFormData['immunizations'] ?? []))
                                <ul class="flex flex-wrap gap-2" aria-label="Recorded vaccinations">
                                    @foreach ($effectiveFormData['immunizations'] as $dose)
                                        <li class="max-w-full break-words rounded-md bg-[#fff2f7] px-2.5 py-1 text-[11px] text-[#a33864]">{{ $dose['antigen'] ?? '' }} &middot; Dose {{ $dose['dose'] ?? '' }} &middot; {{ $dose['date'] ?? '' }}</li>
                                    @endforeach
                                </ul>
                            @else
                                <span class="text-muted">Not recorded</span>
                            @endif
                        </dd>
                    </div>
                @else
                    <div class="min-w-0 rounded-lg bg-[#f6f7fa] px-3 py-3 sm:col-span-2">
                        <dt class="text-[11px] text-muted">Remarks / return visit</dt>
                        <dd class="mt-1 grid gap-3 text-xs leading-relaxed sm:grid-cols-2">
                            <p class="whitespace-pre-line break-words">{{ $effectiveFormData['remarks'] ?? null ?: 'Not recorded' }}</p>
                            <p class="whitespace-pre-line break-words text-muted">Next visit: {{ $effectiveFormData['return_date'] ?? null ?: 'Not recorded' }}</p>
                        </dd>
                    </div>
                @endif
            </dl>
            <x-prescription-links :record="$record" :allow-addendum="true" />
            <details class="mt-4 text-sm">
                <summary class="cursor-pointer font-semibold">Current encounter information</summary>
                @include('medical-records.service-fields', ['record' => $record])
            </details>
        </div>
        <div class="flex flex-wrap items-center gap-3 border-t border-line px-4 py-4 sm:px-5">
            <a href="{{ route('medical-records.print', $parameters) }}" target="_blank" rel="noopener noreferrer" class="patient-button mr-auto bg-white px-3 py-2 text-xs"><svg class="h-4 w-4 shrink-0" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path stroke-linejoin="round" d="M7 8V3h10v5M7 17H4V8h16v9h-3M7 14h10v7H7z"/><path stroke-linecap="round" d="M16 11h1"/></svg>Print Medical Record</a>
            <button x-ref="detailsButton" type="button" aria-label="View All Details" aria-haspopup="dialog" aria-controls="service-modal-{{ $entryId }}" x-on:click="open = true" class="patient-button border-transparent bg-brand-pink px-4 py-2 text-xs hover:bg-pink-200"><svg class="h-4 w-4 shrink-0" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path stroke-linejoin="round" d="M14 3H6v18h12V7l-4-4Zm0 0v5h4M9 12h6m-6 4h4"/></svg>View original entry</button>
            @can('medical-record-addendum-create')
                @if ($record->queue?->status === 'Completed')
                    <button type="button" wire:click="openServiceAddendum('{{ $service }}', {{ $record->getKey() }})" wire:loading.attr="disabled" class="patient-button px-3 py-2 text-xs">Add Addendum</button>
                @endif
            @endcan
        </div>
    </div>
    @include('medical-records.service-addendum-history', ['record' => $record, 'allowReview' => true])
    <div x-cloak x-show="open" x-transition.opacity id="service-modal-{{ $entryId }}" class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true" aria-labelledby="service-modal-title-{{ $entryId }}">
        <div class="flex min-h-screen items-center justify-center bg-gray-900/50 px-4 py-8" x-on:click.self="open = false">
            <div x-trap.inert.noscroll="open" class="original-entry-dialog">
                <div class="original-entry-header">
                    <div>
                        <h3 id="service-modal-title-{{ $entryId }}" class="text-lg font-semibold text-ink">{{ $service }} Details</h3>
                        <p class="mt-1 text-sm text-muted">Record #{{ $record->getKey() }} &middot; {{ $date?->format('M j, Y') ?: 'Not provided.' }}</p>
                    </div>
                    <button type="button" x-on:click="open = false" class="patient-button shrink-0 bg-white text-xs">Close</button>
                </div>
                <div class="original-entry-body">
                    <section class="mt-5">
                        <h4 class="text-base font-semibold text-ink">{{ $service }}</h4>
                        <dl class="mt-4 grid gap-x-8 gap-y-5 text-sm sm:grid-cols-2 lg:grid-cols-3">
                            <div><dt class="font-medium text-muted">Visit date</dt><dd class="mt-1 text-ink">{{ $date?->format('M j, Y') ?: 'Not provided.' }}</dd></div>
                            <div><dt class="font-medium text-muted">Healthcare personnel</dt><dd class="mt-1 text-ink">{{ $record->clinician?->name ?: 'Not provided.' }}</dd></div>
                            <div><dt class="font-medium text-muted">Queue number</dt><dd class="mt-1 text-ink"><span class="original-entry-queue">{{ $record->queue?->formattedQueueNumber() ?: 'Not provided.' }}</span></dd></div>
                        </dl>
                    </section>
                    @include('medical-records.service-fields', ['record' => $record, 'modal' => true, 'original' => true])
                </div>
            </div>
        </div>
    </div>
</article>
