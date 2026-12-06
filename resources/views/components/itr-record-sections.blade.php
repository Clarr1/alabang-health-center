@props(['record'])
<section class="mt-5 rounded-lg border border-line p-4">
    <h4 class="text-sm font-semibold">Individual Treatment Record</h4>
    <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
        <div><dt class="text-muted">Family Number</dt><dd>{{ $record->patient?->household?->family_number ?: 'Not recorded' }}</dd></div>
        <div><dt class="text-muted">Visit date and time</dt><dd>{{ ($record->encounter_at ?? $record->queue?->created_at)?->timezone('Asia/Manila')->format('d M Y, h:i A') ?: 'Not recorded' }}</dd></div>
        <div><dt class="text-muted">Age at visit</dt><dd>{{ $record->consultation_date ? app(\App\Services\PatientCategories::class)->age($record->patient?->birthdate, $record->consultation_date) ?? 'Not recorded' : 'Not recorded' }}</dd></div>
        @foreach (\App\Services\IndividualTreatmentRecord::NOTES as $field => $label)
            <div class="sm:col-span-2"><dt class="font-medium text-muted">{{ $label }}</dt><dd class="mt-1 whitespace-pre-line break-words">{{ $record->effectiveValue($field) ?: 'Not recorded' }}</dd></div>
        @endforeach
    </dl>
    <h5 class="mt-5 text-sm font-semibold">Physical Examination</h5>
    @php
        $examination = $record->effectiveValue('physical_examination');
        $examination = is_string($examination) ? (json_decode($examination, true) ?? $examination) : $examination;
    @endphp
    @if (is_string($examination))<p class="mt-3 whitespace-pre-line text-sm">{{ $examination }}</p>@endif
    <dl class="mt-3 grid gap-4 text-sm sm:grid-cols-2">
        @foreach (\App\Services\IndividualTreatmentRecord::EXAMINATIONS as $group => $options)
            <div><dt class="font-medium text-muted">{{ $group === 'heent' ? 'HEENT' : ($group === 'chest_lungs' ? 'Chest / Lungs' : ucfirst($group)) }}</dt><dd class="mt-1 whitespace-pre-line break-words">{{ implode(', ', (is_array($examination) ? $examination : [])[$group]['findings'] ?? []) ?: 'Not recorded' }}@if (filled((is_array($examination) ? $examination : [])[$group]['other'] ?? null))<span class="mt-1 block">Others: {{ (is_array($examination) ? $examination : [])[$group]['other'] }}</span>@endif</dd></div>
        @endforeach
    </dl>
</section>
