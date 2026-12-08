<div class="relative mx-auto max-w-[1440px] px-4 py-7 text-ink sm:px-7 lg:px-8 lg:py-8">
    <x-clinical-records-table title="General Check-up Records" back-route="doctors-consultation.index" :records="$records" :filtered="$search !== '' || $from !== '' || $to !== '' || $diagnosis !== ''" :headings="['Patient ID', 'Patient Name', 'Family Number', 'General Check-up Date', 'Chief Complaint', 'Symptoms', 'Diagnosis', 'Treatment / Management', 'Attending Doctor', 'Details']">
        <x-slot:filters><div><label for="history-diagnosis" class="patient-label">Diagnosis</label><input id="history-diagnosis" type="search" wire:model.live.debounce.300ms="diagnosis" maxlength="255" class="patient-input w-full" placeholder="Filter diagnosis..."></div></x-slot:filters>
        @foreach ($records as $record)
            <tr wire:key="consultation-record-{{ $record->getKey() }}">
                @include('livewire.partials.clinical-patient-cells')
                <td class="whitespace-nowrap px-3 py-4">{{ $record->consultation_date?->format('M d, Y') ?? 'Not recorded' }}</td>
                <td class="max-w-xs px-3 py-4"><p class="line-clamp-3">{{ $record->effectiveValue('chief_complaint') ?: 'Not recorded' }}</p></td>
                <td class="max-w-xs px-3 py-4"><p class="line-clamp-3">{{ implode(', ', $record->symptomNames()) ?: 'Not recorded' }}</p></td>
                <td class="max-w-xs px-3 py-4"><p class="line-clamp-3">{{ $record->effectiveValue('diagnosis') ?: 'Not recorded' }}</p></td>
                <td class="max-w-xs px-3 py-4"><p class="line-clamp-3">{{ $record->effectiveValue('treatment') ?: 'Not recorded' }}</p></td>
                <td class="px-3 py-4">{{ $record->handledBy?->fullName() ?: 'Staff unavailable' }}</td>
                <td class="px-3 py-4"><button type="button" wire:click="viewDetails({{ $record->getKey() }})" wire:loading.attr="disabled" class="patient-button whitespace-nowrap text-xs" aria-label="View general check-up record {{ $record->getKey() }}">View Details</button></td>
            </tr>
        @endforeach
    </x-clinical-records-table>
    @include('livewire.partials.clinical-record-details', ['title' => 'General Check-up Record'])
</div>
