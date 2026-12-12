<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Digital Prescription #{{ $prescription->id }} | Alabang Health Center</title>
    @include('prescriptions.styles')
    @if ($showSavedNotification)
        @vite('resources/js/prescription-preview.js')
    @endif
    <style>
        :root { color-scheme: light; }
        .swal2-popup.prescription-success-modal { border: 1px solid #e8eaf0; border-radius: 12px; padding: 24px; color: #293952; font-family: Arial, sans-serif; box-shadow: 0 20px 25px -5px rgb(0 0 0 / 0.1); }
        .prescription-success-modal .swal2-title { font-size: 24px; font-weight: 600; }
        .prescription-success-modal .swal2-html-container { color: #727d91; font-size: 14px; line-height: 1.6; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #fff8fb; color: #293952; font-family: Arial, sans-serif; font-size: 13px; line-height: 1.5; }
        .page-header { padding: 14px 27px 0; }
        .breadcrumb { margin: 0 0 3px; color: #a01853; font-size: 9px; line-height: 1.4; text-transform: uppercase; }
        .breadcrumb a { color: inherit; text-decoration: none; }
        .page-heading { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px 16px; }
        h1 { margin: 0; font-size: 26px; line-height: 1.2; font-weight: 600; }
        .subtitle { margin: 4px 0 0; color: #65768e; font-size: 11px; }
        .badge { display: inline-block; border-radius: 20px; padding: 4px 12px; background: #fff0f6; color: #a01853; font-size: 10px; }
        .workspace { display: grid; grid-template-columns: minmax(0, 480px) 236px; gap: 20px; max-width: 736px; margin: 16px auto 40px; align-items: start; }
        .prescription-sheet { min-width: 0; min-height: 600px; border: 1px solid #dedfe7; border-radius: 3px; box-shadow: 0 5px 18px #29395209; }
        .review-sidebar { display: grid; gap: 14px; }
        .review-card { background: #fff; border: 1px solid #e2e5ed; border-radius: 10px; padding: 15px; }
        .review-card h2 { font-size: 14px; font-weight: 600; margin: 16px 0 4px; }
        .review-card p { margin: 0; color: #65768e; font-size: 11px; }
        .checklist { margin: 16px 0 0; padding: 14px 0 0; border-top: 1px solid #e5e7ed; list-style: none; counter-reset: review; }
        .checklist li { display: grid; grid-template-columns: 14px 1fr; gap: 7px; margin-bottom: 14px; font-size: 11px; counter-increment: review; }
        .checklist li::before { content: '0' counter(review); font-size: 10px; color: #a01853; padding-top: 1px; }
        .checklist li:last-child { margin-bottom: 0; }
        .checklist strong { font-weight: 600; }
        .checklist p { margin-top: 3px; font-size: 10px; }
        .unsigned-card { border-color: #f0dce7; background: #fff8fb; padding: 16px; }
        .unsigned-card h2 { font-size: 11px; color: #a01853; margin: 0 0 5px; }
        .actions { display: grid; gap: 9px; margin-top: 18px; }
        .action { display: block; text-align: center; font: inherit; font-size: 11px; border: 1px solid #dfe3ec; border-radius: 7px; padding: 10px 12px; color: #293952; background: #fff; cursor: pointer; text-decoration: none; }
        .action-primary { border-color: #f0c4d8; background: #fff0f6; color: #a01853; }
        .action:hover { border-color: #a01853; }
        .action:focus-visible, a:focus-visible { outline: 2px solid #a01853; outline-offset: 3px; }
        .action:disabled { opacity: .5; cursor: wait; }
        #print-status { margin-top: 12px; font-size: 10px; }
        .pdf-print-frame { position: fixed; width: 1px; height: 1px; left: -10000px; bottom: 0; border: 0; }
        @media (max-width: 790px) { .workspace { margin-left: 24px; margin-right: 24px; grid-template-columns: minmax(0, 1fr) 236px; } }
        @media (max-width: 720px) { .page-header { padding: 20px; } h1 { font-size: 25px; } .workspace { display: flex; flex-direction: column; margin: 18px 16px 30px; } .prescription-sheet { width: 100%; min-height: 0; padding: 26px 22px; } .review-sidebar { width: 100%; } .prescription-sheet .patient-details .demographic { width: 30%; } }
        @media print { @page { size: A4 portrait; margin: 18mm; } body { background: #fff; } .page-header, .review-sidebar, .pdf-print-frame { display: none; } .workspace { display: block; max-width: none; margin: 0; } .prescription-sheet { border: 0; border-radius: 0; box-shadow: none; min-height: 0; padding: 0; } }
    </style>
</head>
<body @if ($showSavedNotification) data-prescription-saved @endif>
    <header class="page-header">
        <p class="breadcrumb"><a href="{{ route('medical-records.show', ['record' => $patient->patient_id]) }}">Medical records</a> / Prescriptions</p>
        <div class="page-heading">
            <h1>Digital prescription</h1>
            <span class="badge">Saved &middot; Unsigned</span>
        </div>
        <p class="subtitle">Preview the prescription before signing and issuing it.</p>
    </header>
    <main class="workspace">
        @include('prescriptions.sheet')
        <aside class="review-sidebar" aria-label="Prescription review">
            <section class="review-card">
                <span class="badge">Unsigned prescription</span>
                <h2>Before issuing</h2>
                <p>Review the saved prescription, then have the prescriber sign the printed copy.</p>
                <ol class="checklist">
                    <li><div><strong>Verify patient details</strong><p>Confirm the patient name and ID.</p></div></li>
                    <li><div><strong>Review the medication order</strong><p>Check directions, quantity and additional instructions.</p></div></li>
                    <li><div><strong>Confirm prescriber details</strong><p>Verify the doctor's name and obtain the prescriber's signature.</p></div></li>
                </ol>
            </section>
            <section class="review-card unsigned-card">
                <h2>Signature required</h2>
                <p>This saved prescription is unsigned. It must be signed by the prescriber before it can be used for dispensing.</p>
            </section>
            <section class="review-card" aria-label="Prescription actions">
                @if ($prescription->prenatal_record_id || $prescription->vaccine_record_id)
                    <a class="action" href="{{ route($prescription->prenatal_record_id ? 'pre-natal.index' : 'vaccine.index', ['queue' => $prescription->originRecord()->queue_id]) }}">Return to completed visit</a>
                @endif
                <div class="actions">
                    <button id="print-button" type="button" disabled class="action action-primary">Print Prescription</button>
                    <a class="action" href="{{ route('prescriptions.pdf', $prescription) }}" target="_blank" rel="noopener noreferrer">Open PDF</a>
                    <a class="action" href="{{ route('medical-records.show', ['record' => $patient->patient_id]) }}">Back to General Check-up / Medical Record</a>
                </div>
                <p id="print-status" role="status">Preparing print-ready PDF.</p>
            </section>
        </aside>
    </main>
    <iframe id="prescription-pdf" class="pdf-print-frame" title="Print-ready prescription PDF" aria-hidden="true" tabindex="-1"></iframe>
    <script>
        const frame = document.getElementById('prescription-pdf');
        const button = document.getElementById('print-button');
        const status = document.getElementById('print-status');
        let pdfUrl;
        function printPrescription() {
            try { frame.contentWindow.focus(); frame.contentWindow.print(); }
            catch (error) { status.textContent = 'Use Open PDF and its print control to print the prescription.'; }
        }
        button.addEventListener('click', printPrescription);
        async function preparePrescription() {
            try {
                const response = await fetch(@json(route('prescriptions.pdf', $prescription)), { credentials: 'same-origin', cache: 'no-store' });
                if (!response.ok || !response.headers.get('Content-Type')?.includes('application/pdf')) { throw new Error('Unable to load prescription'); }
                pdfUrl = URL.createObjectURL(await response.blob());
                frame.onload = () => {
                    button.disabled = false;
                    status.textContent = 'Prescription saved. Review the details before printing.';
                    if (@json(request()->boolean('print'))) { printPrescription(); }
                };
                frame.src = pdfUrl;
            } catch (error) { status.textContent = 'Unable to prepare printing. Return to the medical record and try again.'; }
        }
        window.addEventListener('pagehide', () => { if (pdfUrl) { URL.revokeObjectURL(pdfUrl); } });
        preparePrescription();
    </script>
</body>
</html>
