<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Medical Record - {{ $fullName }} | Alabang Health Center</title>
    <style>
        @page { size: A4 portrait; margin: 29mm 17mm 20mm; }
        body { margin: 0; font-family: "DejaVu Sans", sans-serif; font-size: 9pt; line-height: 1.5; color: #263447; }
        h1 { font-size: 18pt; margin: 0 0 1mm; }
        h2 { font-size: 12pt; margin: 6mm 0 3mm; padding: 2mm 3mm; background: #edf3f6; border-left: 2pt solid #739cae; page-break-after: avoid; }
        h3 { font-size: 10pt; margin: 4mm 0 2mm; border-bottom: 0.5pt solid #ced5dd; padding-bottom: 1mm; page-break-after: avoid; }
        p { margin: 1mm 0 2mm; }
        .muted { color: #536171; font-size: 8pt; }
        .field-label { font-weight: bold; margin-top: 2.5mm; page-break-after: avoid; }
        .value { white-space: pre-wrap; overflow-wrap: break-word; word-wrap: break-word; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; margin: 2mm 0 3mm; }
        tr { page-break-inside: avoid; }
        th, td { border: 0.5pt solid #ced5dd; padding: 1.8mm 2mm; text-align: left; vertical-align: top; overflow-wrap: break-word; word-wrap: break-word; }
        th { font-size: 8pt; background: #f4f6f8; }
        .metric { width: 31%; color: #536171; }
        .entry { margin-bottom: 4mm; }
    </style>
</head>
<body>
    <h1>{{ \App\Models\Queue::serviceLabel(\App\Services\PatientClinicalHistory::service($record)) }} Medical Record</h1>
    <p><strong>{{ $fullName }}</strong> | Patient #{{ $patient->getKey() }}</p>
    <p>Family Number: {{ $familyNumber ?: 'Not assigned' }}</p>
    <p>Date of birth: {{ $patient->birthdate }} | Sex: {{ $patient->sex }} | Age at visit: {{ $ageAtVisit ?? 'Not recorded' }}</p>
    <p>Address: {{ $patient->address }}</p>
    <p>Visit date: {{ \App\Services\PatientClinicalHistory::date($record)?->format('d M Y') ?: 'Not recorded' }}</p>
    <p>Healthcare personnel: {{ $record->clinician?->name ?: 'Not recorded' }}</p>
    <p>Queue: {{ $record->queue?->formattedQueueNumber() ?: 'Not recorded' }} | Status: {{ $record->queue?->status ?: 'Saved' }}</p>
    <p class="muted">Generated {{ $generatedAt->format('d M Y, h:i A') }} (Asia/Manila). This document contains the selected visit only.</p>
    @include('medical-records.service-fields', ['record' => $record])
    @if ($prescription = $record->digitalPrescription)
        <h2>Digital prescription</h2>
        <div class="value" aria-label="Current prescription">{{ $prescription->effectiveSummary() }}</div>
        @if ($prescription->latestApprovedCorrection())
            <h3>Original prescription (retained history)</h3>
            <div class="value">{{ $prescription->recordSummary() }}</div>
        @endif
        @foreach ($prescription->addendums as $addendum)
            <h3>{{ ucfirst($addendum->addendum_type) }} &middot; {{ ucfirst($addendum->status) }}</h3>
            <p>{{ $addendum->author?->name }} | {{ $addendum->created_at?->format('d M Y') }}</p>
            <div class="value">{{ $addendum->content }}</div>
            @if ($addendum->addendum_type === 'correction')
                <p>Original: {{ $addendum->original_value }}</p>
                <p>{{ $addendum->status === 'approved' ? 'Approved correction' : 'Proposed correction' }}: {{ $addendum->corrected_value }}</p>
            @endif
        @endforeach
    @endif
    @include('medical-records.service-addendum-history', ['record' => $record])
</body>
</html>
