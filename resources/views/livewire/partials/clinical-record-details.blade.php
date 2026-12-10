@if ($this->selectedRecord)
    @php($detail = $this->selectedRecord)
    <div x-data x-on:keydown.escape.window="$wire.closeDetails()" x-trap.inert.noscroll="true" class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true" aria-labelledby="clinical-detail-title">
        <div class="flex min-h-screen items-center justify-center bg-gray-900/50 px-4 py-8" wire:click.self="closeDetails">
            <div class="original-entry-dialog">
                <div class="original-entry-header">
                    <div>
                        <h2 id="clinical-detail-title" class="text-lg font-semibold">{{ $title }} #{{ $detail->getKey() }}</h2>
                        <p class="mt-1 text-xs text-muted">{{ ($detail instanceof \App\Models\MedicalRecord ? $detail->consultation_date : $detail->visit_date)?->format('M d, Y') ?? 'Visit date not recorded' }}</p>
                    </div>
                    <button type="button" wire:click="closeDetails" class="patient-button shrink-0 bg-white text-xs">Close</button>
                </div>
                <div class="original-entry-body">
                    <section>
                        <h3 class="text-sm font-semibold">Visit overview</h3>
                        <dl class="grid sm:grid-cols-3">
                            <div><dt>Visit Date</dt><dd>{{ ($detail instanceof \App\Models\MedicalRecord ? $detail->consultation_date : $detail->visit_date)?->format('M d, Y') ?? 'Not available' }}</dd></div>
                            <div><dt>Healthcare Personnel</dt><dd>{{ ($detail instanceof \App\Models\MedicalRecord ? $detail->handledBy : $detail->clinician)?->fullName() ?: 'Not available' }}</dd></div>
                            <div><dt>Queue Number</dt><dd><span class="original-entry-queue">{{ $detail->queue?->formattedQueueNumber() ?: 'Not available' }}</span></dd></div>
                        </dl>
                    </section>
                    <section>
                        <h3 class="text-sm font-semibold">Patient and record information</h3>
                        <dl class="mt-5 grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
                            @foreach ([
                                'Patient ID' => $detail->patient_id,
                                'Patient Name' => $detail->patient ? trim(implode(' ', array_filter([$detail->patient->first_name, $detail->patient->middle_name, $detail->patient->last_name]))) : null,
                                'Family Number' => $detail->patient?->household?->family_number,
                                'Birthdate' => $detail->patient?->birthdate,
                                'Sex' => $detail->patient?->sex,
                                'Address' => $detail->patient?->address,
                                'Contact Number' => $detail->patient?->contact_number,
                                'Saved At (PHT)' => $detail->created_at?->timezone('Asia/Manila')->format('M d, Y h:i A'),
                                'Queue ID' => $detail->queue?->queue_id,
                                'Queue Date' => $detail->queue?->queue_date?->format('M d, Y'),
                                'Service' => $detail->queue ? \App\Models\Queue::serviceLabel($detail->queue->service) : null,
                                'Queue Status' => $detail->queue?->statusLabel(),
                            ] as $label => $value)
                                <div class="min-w-0"><dt class="font-semibold">{{ $label }}</dt><dd class="mt-1 whitespace-pre-line break-words text-muted">{{ filled($value) ? $value : 'Not available' }}</dd></div>
                            @endforeach
                        </dl>
                    </section>
                    @if ($detail instanceof \App\Models\MedicalRecord)
                        @include('livewire.partials.consultation-record-details', ['record' => $detail])
                    @else
                        @if ($detail->patient_snapshot)
                            <section class="mt-6 border-t border-line pt-5">
                                <h3 class="font-semibold">Patient information at visit</h3>
                                <dl class="mt-3 grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
                                    @foreach ($detail->patient_snapshot as $field => $value)
                                        <div><dt class="font-medium text-muted">{{ \Illuminate\Support\Str::headline($field) }}</dt><dd class="mt-1 break-words">{{ filled($value) ? (is_array($value) ? json_encode($value) : $value) : 'Not recorded' }}</dd></div>
                                    @endforeach
                                </dl>
                            </section>
                        @endif
                        @include('medical-records.service-fields', ['record' => $detail, 'modal' => true])
                        @if ($detail instanceof \App\Models\VaccineRecord)
                            @foreach ($detail->doses as $dose)
                                <section class="mt-4 rounded-lg border border-line p-4 text-sm">
                                    <h3 class="font-semibold">Dose record #{{ $dose->id }}: {{ $dose->vaccine_name }}</h3>
                                    <dl class="mt-3 grid gap-3 sm:grid-cols-2">
                                        @foreach (['schedule' => 'Schedule', 'dose' => 'Dose', 'status' => 'Status', 'remarks' => 'Remarks', 'recorded_by' => 'Recording User ID', 'supersedes_id' => 'Supersedes Dose ID'] as $field => $label)
                                            <div><dt class="text-muted">{{ $label }}</dt><dd class="mt-1 whitespace-pre-line break-words">{{ filled($dose->$field) ? $dose->$field : 'Not recorded' }}</dd></div>
                                        @endforeach
                                    </dl>
                                </section>
                            @endforeach
                        @endif
                    @endif
                    <x-prescription-links :record="$detail" />
                    @if (! $detail instanceof \App\Models\MedicalRecord)
                        @include('medical-records.service-addendum-history', ['record' => $detail])
                        @can('medical-record-addendum-create')
                            @if ($detail->queue?->status === 'Completed')
                                <a href="{{ route('medical-records.show', ['record' => $detail->patient_id, 'addendumService' => \App\Services\PatientClinicalHistory::service($detail), 'addendumRecord' => $detail->getKey()]) }}" wire:navigate class="patient-button mt-5 px-3 py-2 text-xs">Add Addendum</a>
                            @endif
                        @endcan
                    @endif
                    <p class="text-[11px] leading-relaxed text-muted">Read-only historical record. Clinical corrections continue through the existing medical record addendum process.</p>
                    <a href="{{ route('medical-records.history', $detail->patient_id) }}" wire:navigate class="patient-button mt-5 bg-white text-xs">View Patient Medical History</a>
                </div>
            </div>
        </div>
    </div>
@endif
