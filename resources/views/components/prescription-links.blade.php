@props(['record', 'allowAddendum' => false])
@if ($digitalPrescription = $record->digitalPrescription)
    <section class="my-4 rounded-lg border border-line bg-white p-4 text-sm">
        <h4 class="font-semibold">Digital Prescription</h4>
        <p class="mt-1">{{ $digitalPrescription->doctor_name }} &middot; {{ $digitalPrescription->prescribed_on->format('d M Y') }}</p>
        <p class="mt-1 text-xs text-muted">{{ $digitalPrescription->serviceName() }} &middot; Record #{{ $record->getKey() }} &middot; Queue visit #{{ $record->queue_id }}</p>
        <p class="mt-2 whitespace-pre-line break-words text-xs">{{ $digitalPrescription->recordSummary() }}</p>
        <div class="mt-3 flex flex-wrap gap-3">
            <a class="patient-button bg-brand-blue text-xs" href="{{ route('prescriptions.show', $digitalPrescription) }}" target="_blank" rel="noopener noreferrer">View Prescription</a>
            <a class="patient-button bg-white text-xs" href="{{ route('prescriptions.show', ['prescription' => $digitalPrescription, 'print' => 1]) }}" target="_blank" rel="noopener noreferrer">Print Prescription</a>
        </div>
        <p class="mt-3 text-xs text-muted">Finalized prescription. Request corrections through the visit's medical record addendum process.</p>
        @foreach ($digitalPrescription->addendums as $addendum)
            <div class="mt-3 rounded border border-line p-3 text-xs">
                <p class="font-semibold">{{ ucfirst($addendum->addendum_type) }} addendum &middot; {{ ucfirst($addendum->status) }} &middot; {{ $addendum->author?->fullName() }} &middot; {{ $addendum->created_at->format('d M Y') }}</p>
                <p class="mt-2 whitespace-pre-line break-words">{{ $addendum->content }}</p>
                @if ($addendum->addendum_type === 'correction')
                    <p class="mt-2 whitespace-pre-line break-words">Original: {{ $addendum->original_value }}</p>
                    <p class="mt-2 whitespace-pre-line break-words">Correction: {{ $addendum->corrected_value }}</p>
                    @if ($allowAddendum && $addendum->status === 'pending')
                        @can('medical-record-addendum-approve')
                            <button type="button" wire:click="approveCorrection({{ $addendum->id }})" class="patient-button mt-2 text-xs">Approve Correction</button>
                        @endcan
                    @endif
                @endif
            </div>
        @endforeach
        @if ($allowAddendum)
            @can('medical-record-addendum-create')
                <button type="button" wire:click="openPrescriptionAddendum({{ $digitalPrescription->id }})" class="patient-button mt-3 text-xs">Add Prescription Addendum</button>
            @endcan
        @endif
    </section>
@endif
