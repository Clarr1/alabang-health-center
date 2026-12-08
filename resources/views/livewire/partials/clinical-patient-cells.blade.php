<td class="px-3 py-4">{{ $record->patient_id }}</td>
<td class="px-3 py-4 font-semibold">{{ $record->patient ? trim(implode(' ', array_filter([$record->patient->first_name, $record->patient->middle_name, $record->patient->last_name]))) : 'Patient unavailable' }}</td>
<td class="px-3 py-4">{{ $record->patient?->household?->family_number ?? 'Not available' }}</td>
