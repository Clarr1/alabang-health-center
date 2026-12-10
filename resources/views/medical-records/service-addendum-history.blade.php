<section class="mt-4 rounded-lg border border-line bg-white p-4 text-sm">
    <h4 class="font-semibold">Addendum and correction history</h4>
    @forelse ($record->addendums as $addendum)
        <article class="mt-3 rounded border border-line p-3 text-xs">
            <p class="font-semibold">{{ ucfirst($addendum->addendum_type) }} addendum &middot; {{ ucfirst($addendum->status) }}</p>
            <p class="mt-1">{{ \App\Services\PatientClinicalHistory::service($record) }} &middot; Encounter {{ $record->visit_date?->format('d M Y') }} &middot; {{ $addendum->corrected_field_label }}</p>
            <p class="mt-1">{{ $addendum->author?->name }} &middot; {{ $addendum->created_at?->timezone('Asia/Manila')->format('d M Y g:i A') }}</p>
            <p class="mt-2">Reason: {{ $addendum->other_reason ?: $addendum->reason }}</p>
            <p class="mt-2 whitespace-pre-line break-words">{{ $addendum->content }}</p>
            @if ($addendum->addendum_type === 'correction')
                <p class="mt-2 whitespace-pre-line break-words">Original: {{ $addendum->original_value ?? 'Not recorded' }}</p>
                <p class="mt-2 whitespace-pre-line break-words">{{ $addendum->status === 'approved' ? 'Approved correction' : 'Proposed correction' }}: {{ $addendum->corrected_value }}</p>
                <p class="mt-2">Reviewed by: {{ $addendum->approvedBy?->name ?: ($addendum->supervisingPhysician?->name ?: 'Pending review') }} &middot; {{ $addendum->approved_at?->timezone('Asia/Manila')->format('d M Y g:i A') }}</p>
                @if (($allowReview ?? false) && $addendum->status === 'pending')
                    @can('medical-record-addendum-approve')
                        @if ($addendum->supervising_physician_id === null || (int) $addendum->supervising_physician_id === (int) auth()->id())
                            <button type="button" wire:click="approveCorrection({{ $addendum->id }})" class="patient-button mt-2 text-xs">Approve Correction</button>
                            <button type="button" wire:click="rejectCorrection({{ $addendum->id }})" class="patient-button mt-2 text-xs">Reject Correction</button>
                        @endif
                    @endcan
                @endif
            @endif
        </article>
    @empty
        <p class="mt-2 text-xs text-muted">No addendums.</p>
    @endforelse
</section>
