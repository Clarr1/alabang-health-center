<?php

namespace App\Http\Controllers;

use App\Models\PatientInformation;
use App\Services\PatientCard;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

class PatientCardController extends Controller
{
    public function show(PatientInformation $patient, PatientCard $card): Response
    {
        return response()->view('patient-cards.document', $card->data($patient))
            ->header('Cache-Control', 'private, no-store');
    }

    public function download(PatientInformation $patient, PatientCard $card): Response
    {
        return Pdf::loadView('patient-cards.document', $card->data($patient))
            ->setPaper('a4', 'portrait')
            ->download('patient-card-'.$patient->patient_id.'.pdf')
            ->header('Cache-Control', 'private, no-store');
    }
}
