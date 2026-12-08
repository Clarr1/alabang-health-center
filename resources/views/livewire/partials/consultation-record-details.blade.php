<section class="mt-6 border-t border-line pt-5">
    <h3 class="font-semibold">General Check-up details</h3>
    <dl class="mt-3 grid gap-4 text-sm sm:grid-cols-2">
        <div><dt class="font-medium text-muted">Encounter At (PHT)</dt><dd class="mt-1">{{ $record->encounter_at?->timezone('Asia/Manila')->format('M d, Y h:i A') ?? 'Not recorded' }}</dd></div>
        <div><dt class="font-medium text-muted">Symptoms</dt><dd class="mt-1">{{ implode(', ', $record->symptomNames()) ?: 'Not recorded' }}</dd></div>
        @foreach ([
            'chief_complaint' => 'Chief Complaint', 'diagnosis' => 'Diagnosis', 'treatment' => 'Treatment / Management',
            'past_medical_history' => 'Past Medical History', 'family_medical_history' => 'Family Medical History',
            'past_surgical_history' => 'Past Surgical History', 'other_history' => 'Other History',
            'subjective_notes' => 'Subjective Notes', 'physical_examination' => 'Physical Examination',
            'other_pe_findings' => 'Other Examination Findings', 'laboratory_requests' => 'Laboratory Requests',
            'laboratory_results' => 'Laboratory Results', 'ancillary_results' => 'Ancillary Results',
            'diagnostic_findings' => 'Diagnostic Findings', 'assessment_notes' => 'Assessment Notes',
            'referrals' => 'Referrals', 'follow_up_instructions' => 'Follow-up Instructions',
            'follow_up_date' => 'Follow-up Date', 'prescription' => 'Recorded Prescription',
            'consultation_notes' => 'General Check-up Notes',
        ] as $field => $label)
            @php($value = $record->effectiveValue($field))
            <div class="min-w-0"><dt class="font-medium text-muted">{{ $label }}</dt><dd class="mt-1 whitespace-pre-line break-words">{{ $value instanceof \DateTimeInterface ? $value->format('M d, Y') : (filled($value) ? (is_array($value) ? json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) : $value) : 'Not recorded') }}</dd></div>
        @endforeach
    </dl>
</section>
@if ($vital = $record->vitalSign)
    <section class="mt-6 border-t border-line pt-5">
        <h3 class="font-semibold">Encounter Vital Signs #{{ $vital->vital_id }}</h3>
        <dl class="mt-3 grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
            @foreach (['blood_pressure' => 'Blood Pressure (mmHg)', 'temperature' => 'Temperature (°C)', 'pulse_rate' => 'Pulse Rate (bpm)', 'respiratory_rate' => 'Respiratory Rate (breaths/min)', 'height' => 'Height (cm)', 'weight' => 'Weight (kg)', 'bmi' => 'BMI', 'oxygen_saturation' => 'Oxygen Saturation (%)', 'waistline' => 'Waistline (cm)', 'nutritional_status' => 'Nutritional Status', 'nutrition_assessment_method' => 'Nutrition Assessment Method'] as $field => $label)
                <div><dt class="text-muted">{{ $label }}</dt><dd class="mt-1">{{ $vital->$field ?? 'Not recorded' }}</dd></div>
            @endforeach
            <div><dt class="text-muted">Recorded By</dt><dd class="mt-1">{{ $vital->recordedBy?->fullName() ?: 'Not available' }}</dd></div>
            <div><dt class="text-muted">Recorded At (PHT)</dt><dd class="mt-1">{{ $vital->recorded_at?->timezone('Asia/Manila')->format('M d, Y h:i A') ?? 'Not recorded' }}</dd></div>
        </dl>
    </section>
@endif
@foreach ($record->addendums as $addendum)
    <section class="mt-4 rounded-lg border border-line p-4 text-sm">
        <h3 class="font-semibold">{{ ucfirst($addendum->addendum_type) }} Addendum &middot; {{ ucfirst($addendum->status) }}</h3>
        <p class="mt-2 text-xs text-muted">{{ $addendum->author?->fullName() ?: 'Staff unavailable' }} &middot; {{ $addendum->created_at?->timezone('Asia/Manila')->format('M d, Y h:i A') }}</p>
        <p class="mt-2 whitespace-pre-line break-words">{{ $addendum->content }}</p>
        @if ($addendum->addendum_type === 'correction')
            <p class="mt-2 whitespace-pre-line break-words">{{ $addendum->corrected_field_label ?: $addendum->corrected_field }} &middot; Original: {{ $addendum->original_value }}</p>
            <p class="mt-2 whitespace-pre-line break-words">Correction: {{ $addendum->corrected_value }}</p>
        @endif
        <p class="mt-2 whitespace-pre-line break-words">Reason: {{ $addendum->reason }} {{ $addendum->other_reason }}</p>
    </section>
@endforeach
