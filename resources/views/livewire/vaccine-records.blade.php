<div class="relative mx-auto max-w-[1440px] px-4 py-7 text-ink sm:px-7 lg:px-8 lg:py-8">
    <x-clinical-records-table title="Vaccine Records" back-route="vaccine.index" :records="$records" :filtered="$search !== '' || $from !== '' || $to !== '' || $vaccineName !== '' || $doseNumber !== ''" :headings="['Patient ID', 'Patient Name', 'Family Number', 'Visit Date', 'Vaccines / Doses / Administration Dates', 'Administered By', 'Healthcare Personnel', 'Details']">
        <x-slot:filters>
            <div><label for="history-vaccine" class="patient-label">Vaccine name or type</label><input id="history-vaccine" type="search" wire:model.live.debounce.300ms="vaccineName" maxlength="255" class="patient-input w-full" placeholder="Filter vaccine name..."></div>
            <div><label for="history-dose" class="patient-label">Dose number / age column</label><input id="history-dose" type="search" wire:model.live.debounce.300ms="doseNumber" maxlength="255" class="patient-input w-full" placeholder="e.g. 1, 2, 9 mos."></div>
        </x-slot:filters>
        @foreach ($records as $record)
            @php($effectiveFormData = $record->effectiveFormData())
            <tr wire:key="vaccine-record-{{ $record->getKey() }}">
                @include('livewire.partials.clinical-patient-cells')
                <td class="whitespace-nowrap px-3 py-4">{{ $record->visit_date?->format('M d, Y') ?? 'Not recorded' }}</td>
                <td class="px-3 py-4">
                    @forelse ($effectiveFormData['immunizations'] ?? [] as $dose)
                        <p>{{ $dose['antigen'] ?? 'Not recorded' }} &middot; Dose {{ $dose['dose'] ?? 'Not recorded' }} &middot; {{ $dose['date'] ?? 'Not recorded' }}</p>
                    @empty
                        @forelse ($record->doses as $dose)
                            <p>{{ $dose->vaccine_name }} &middot; Dose {{ $dose->dose }} &middot; {{ $dose->administered_at?->format('M d, Y') ?? 'Not recorded' }}</p>
                        @empty
                            Not recorded
                        @endforelse
                    @endforelse
                </td>
                <td class="px-3 py-4">{{ $record->doses->pluck('administered_by')->filter()->unique()->implode(', ') ?: 'Not recorded' }}</td>
                <td class="px-3 py-4">{{ $record->clinician?->fullName() ?: 'Staff unavailable' }}</td>
                <td class="px-3 py-4"><button type="button" wire:click="viewDetails({{ $record->getKey() }})" wire:loading.attr="disabled" class="patient-button whitespace-nowrap text-xs" aria-label="View vaccine record {{ $record->getKey() }}">View Details</button></td>
            </tr>
        @endforeach
    </x-clinical-records-table>
    @include('livewire.partials.clinical-record-details', ['title' => 'Vaccine Record'])
</div>
