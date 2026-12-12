<?php

namespace App\Http\Controllers;

use App\Models\Prescription;
use App\Services\PatientCategories;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class PrescriptionController extends Controller
{
    public function show(Prescription $prescription): Response
    {
        $data = $this->data($prescription);
        $data['showSavedNotification'] = (int) session()->pull('saved_prescription_id') === (int) $prescription->id;

        return response()->view('prescriptions.show', $data)
            ->header('Cache-Control', 'private, no-store');
    }

    public function pdf(Prescription $prescription): Response
    {
        $data = $this->data($prescription);

        $pdf = Pdf::loadView('prescriptions.document', $data)->setPaper('a4')
            ->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false]);
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $font = $pdf->getDomPDF()->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text(51, 812, 'Prescription #'.$prescription->id.' | '.$prescription->prescribed_on->format('d M Y').' | Page {PAGE_NUM} of {PAGE_COUNT}', $font, 8, [0.32, 0.38, 0.44]);

        return $pdf->stream('prescription-'.$prescription->id.'.pdf')
            ->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string, mixed> */
    private function data(Prescription $prescription): array
    {
        Gate::authorize('medical-records-view');
        $prescription->load(['medicalRecord.patient', 'prenatalRecord.patient', 'vaccineRecord.patient', 'medications', 'addendums.author']);
        $patient = $prescription->originRecord()?->patient;
        abort_if($patient === null, 404);

        return [
            'prescription' => $prescription,
            'patient' => $patient,
            'age' => app(PatientCategories::class)->age($patient->birthdate, $prescription->prescribed_on),
        ];
    }
}
