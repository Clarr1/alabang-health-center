<style>
    .prescription-sheet { box-sizing: border-box; background: #fff; color: #293952; font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 12px; line-height: 1.6; padding: 20px 26px 24px; overflow-wrap: break-word; word-wrap: break-word; }
    .prescription-sheet * { box-sizing: border-box; }
    .prescription-sheet .document-header { text-align: center; padding-bottom: 24px; border-bottom: 1px solid #f0b8d2; }
    .prescription-sheet h2 { margin: 0 0 2px; font-size: 20px; line-height: 1.4; font-weight: 700; }
    .prescription-sheet .doctor-name { margin: 0; font-weight: 700; font-size: 12px; }
    .prescription-sheet .center-name { margin: 3px 0 2px; font-size: 10px; letter-spacing: 2px; color: #a01853; }
    .prescription-sheet .center-address { margin: 0; color: #65768e; font-size: 10px; }
    .prescription-sheet .document-badge { display: inline-block; margin-top: 10px; padding: 3px 10px; background: #fff0f6; color: #a01853; font-size: 9px; border-radius: 3px; }
    .prescription-sheet .patient-details { width: 100%; border-collapse: collapse; table-layout: fixed; margin: 18px 0 26px; }
    .prescription-sheet .patient-details td { vertical-align: top; padding: 3px 0; font-size: 10px; }
    .prescription-sheet .patient-details .demographic { width: 24%; padding-left: 12px; }
    .prescription-sheet .field-label { font-weight: 700; }
    .prescription-sheet .value { color: #65768e; }
    .prescription-sheet .order-heading { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
    .prescription-sheet .rx { font-size: 44px; line-height: 1.15; vertical-align: bottom; }
    .prescription-sheet .issue-date { text-align: right; vertical-align: bottom; font-size: 10px; color: #65768e; }
    .prescription-sheet .issue-date strong { display: block; color: #293952; font-size: 12px; font-weight: 700; }
    .prescription-sheet .medication-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    .prescription-sheet .medication-table th { font-size: 10px; font-weight: 400; text-align: left; color: #536681; padding: 8px 8px 7px 0; border-bottom: 1px solid #e5e7ed; }
    .prescription-sheet .medication-table td { font-size: 10px; vertical-align: top; padding: 10px 10px 12px 0; color: #65768e; border-bottom: 1px solid #e5e7ed; }
    .prescription-sheet .medication-table td strong { color: #293952; font-weight: 700; }
    .prescription-sheet .medication-table tr { page-break-inside: avoid; }
    .prescription-sheet .medication-table thead { display: table-header-group; }
    .prescription-sheet .medication-table .medication-column { width: 36%; }
    .prescription-sheet .medication-table .directions-column { width: 36%; }
    .prescription-sheet .medication-table .quantity-column { width: 16%; }
    .prescription-sheet .medication-table .refills-column { width: 12%; }
    .prescription-sheet .instructions { padding-top: 16px; min-height: 120px; }
    .prescription-sheet .instructions h3 { margin: 0 0 7px; font-size: 10px; font-weight: 700; }
    .prescription-sheet .instructions p { margin: 0 0 9px; color: #65768e; font-size: 10px; white-space: pre-wrap; }
    .prescription-sheet .signature-area { margin-top: 20px; padding-top: 22px; border-top: 1px solid #e5e7ed; text-align: right; page-break-inside: avoid; }
    .prescription-sheet .signature { display: inline-block; width: 230px; max-width: 100%; }
    .prescription-sheet .signature-label { margin: 0; padding-bottom: 3px; font-size: 10px; color: #536681; border-bottom: 1px solid #bdc9da; }
    .prescription-sheet .signature-name { margin: 5px 0 0; font-size: 12px; font-weight: 700; }
    .prescription-sheet .signature-note { margin: 3px 0 0; font-size: 10px; color: #65768e; }
    .prescription-sheet .document-footer { width: 100%; margin-top: 22px; border-collapse: collapse; font-size: 9px; color: #536681; }
    .prescription-sheet .document-footer .unsigned { text-align: right; color: #a01853; }
</style>
