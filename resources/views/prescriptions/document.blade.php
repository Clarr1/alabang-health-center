<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Prescription #{{ $prescription->id }} | Alabang Health Center</title>
    @include('prescriptions.styles')
    <style>
        @page { size: A4 portrait; margin: 18mm; }
        body { margin: 0; font-family: 'DejaVu Sans', sans-serif; }
        .prescription-sheet { padding: 0; font-size: 10pt; }
        .prescription-sheet .document-header { padding-bottom: 18px; }
        .prescription-sheet .patient-details { margin: 14px 0 18px; }
        .prescription-sheet .medication-table td { padding-top: 8px; padding-bottom: 8px; }
        .prescription-sheet .instructions { min-height: 60px; }
        .prescription-sheet .signature-area { margin-top: 12px; padding-top: 14px; }
        .prescription-sheet .document-footer { margin-top: 16px; }
    </style>
</head>
<body>
    @include('prescriptions.sheet')
</body>
</html>
