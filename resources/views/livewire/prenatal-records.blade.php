<div class="relative mx-auto max-w-[1440px] px-4 py-7 text-ink sm:px-7 lg:px-8 lg:py-8">
    <x-clinical-records-table title="Pre-Natal Records" back-route="pre-natal.index" :records="$records" :filtered="$search !== '' || $from !== '' || $to !== '' || $riskCode !== '' || $nutritionalStatus !== ''" :headings="['Patient ID', 'Patient Name', 'Family Number', 'Visit Date', 'Pregnancy / Parity', 'Gestational Age', 'Risk Code', 'Measurements', 'Findings / Remarks', 'Healthcare Personnel', 'Details']">
        <x-slot:filters>
            <div><label for="history-risk" class="patient-label">Risk code</label><input id="history-risk" type="search" wire:model.live.debounce.300ms="riskCode" maxlength="255" class="patient-input w-full" placeholder="Filter recorded risk code..."></div>
            <div><label for="history-nutrition" class="patient-label">Nutritional status</label><select id="history-nutrition" wire:model.live="nutritionalStatus" class="patient-input w-full"><option value="">All statuses</option>@foreach (['UW', 'NORMAL', 'OW'] as $status)<option value="{{ $status }}">{{ $status }}</option>@endforeach</select></div>
        </x-slot:filters>
        @foreach ($records as $record)
            @php($effectiveFormData = $record->effectiveFormData())
            <tr wire:key="prenatal-record-{{ $record->getKey() }}">
                @include('livewire.partials.clinical-patient-cells')
                <td class="whitespace-nowrap px-3 py-4">{{ $record->visit_date?->format('M d, Y') ?? 'Not recorded' }}</td>
                <td class="px-3 py-4">{{ filled($effectiveFormData['preg'] ?? null) ? $effectiveFormData['preg'] : 'Not recorded' }} / {{ filled($effectiveFormData['parity'] ?? null) ? $effectiveFormData['parity'] : 'Not recorded' }}</td>
                <td class="px-3 py-4">{{ filled($effectiveFormData['aog'] ?? null) ? $effectiveFormData['aog'] : 'Not recorded' }}</td>
                <td class="px-3 py-4">{{ filled($effectiveFormData['risk_code'] ?? null) ? $effectiveFormData['risk_code'] : 'Not recorded' }}</td>
                <td class="whitespace-nowrap px-3 py-4">
                    <p>BP: {{ filled($effectiveFormData['blood_pressure'] ?? null) ? $effectiveFormData['blood_pressure'].' mmHg' : 'Not recorded' }}</p>
                    <p>Weight: {{ filled($effectiveFormData['weight'] ?? null) ? number_format((float) $effectiveFormData['weight'], 1).' kg' : 'Not recorded' }}</p>
                </td>
                <td class="max-w-xs px-3 py-4"><p class="line-clamp-3">{{ $effectiveFormData['remarks'] ?? null ?: 'Not recorded' }}</p></td>
                <td class="px-3 py-4">{{ $record->clinician?->fullName() ?: 'Staff unavailable' }}</td>
                <td class="px-3 py-4"><button type="button" wire:click="viewDetails({{ $record->getKey() }})" wire:loading.attr="disabled" class="patient-button whitespace-nowrap text-xs" aria-label="View pre-natal record {{ $record->getKey() }}">View Details</button></td>
            </tr>
        @endforeach
    </x-clinical-records-table>
    @include('livewire.partials.clinical-record-details', ['title' => 'Pre-Natal Record'])
</div>
