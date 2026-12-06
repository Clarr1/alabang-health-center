<?php

namespace App\Http\Controllers;

use App\Models\MedicalRecord;
use App\Models\PatientInformation;
use App\Models\PrenatalRecord;
use App\Models\Queue;
use App\Models\VaccineRecord;
use App\Services\IndividualTreatmentRecord;
use App\Services\PatientClinicalHistory;
use App\Services\PatientMedicalRecordPdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class PatientMedicalRecordPdfController extends Controller
{
    public function show(Request $request, PatientInformation $patient, string $record, PatientMedicalRecordPdf $export): Response
    {
        $record = $this->authorizeVisit($request, $patient, $record);
        $pdf = $export->document($record);
        IndividualTreatmentRecord::audit($patient->getKey(), $record->queue_id, 'medical-records-pdf-generated', ['service' => PatientClinicalHistory::service($record), $record instanceof MedicalRecord ? 'medical_record_id' : ($record instanceof PrenatalRecord ? 'prenatal_record_id' : 'vaccine_record_id') => $record->getKey(), 'delivery' => 'inline']);

        return $this->privateResponse($pdf->stream('medical-record-'.$record->getKey().'.pdf'));
    }

    public function download(Request $request, PatientInformation $patient, string $record, PatientMedicalRecordPdf $export): Response
    {
        $record = $this->authorizeVisit($request, $patient, $record);
        $pdf = $export->document($record);
        IndividualTreatmentRecord::audit($patient->getKey(), $record->queue_id, 'medical-records-pdf-generated', ['service' => PatientClinicalHistory::service($record), $record instanceof MedicalRecord ? 'medical_record_id' : ($record instanceof PrenatalRecord ? 'prenatal_record_id' : 'vaccine_record_id') => $record->getKey(), 'delivery' => 'download']);

        return $this->privateResponse($pdf->download('medical-record-'.$record->getKey().'.pdf'));
    }

    public function print(Request $request, PatientInformation $patient, string $record): Response
    {
        $record = $this->authorizeVisit($request, $patient, $record);

        return $this->privateResponse(response()->view('medical-records.print', [
            'patient' => $patient, 'record' => $record, 'parameters' => ['patient' => $patient, 'record' => $record, ...$request->only(['familyHouseholdId', 'service'])],
        ]));
    }

    private function authorizeVisit(Request $request, PatientInformation $patient, string $record): MedicalRecord|PrenatalRecord|VaccineRecord
    {
        Gate::authorize('medical-records-view');
        $service = $request->query('service', Queue::CONSULTATION_SERVICE);
        $recordClass = match ($service) {
            Queue::CONSULTATION_SERVICE => MedicalRecord::class,
            'Pre-Natal' => PrenatalRecord::class,
            'Vaccine' => VaccineRecord::class,
            default => abort(404),
        };
        $record = $recordClass::where('patient_id', $patient->getKey())->findOrFail($record);
        if (! $record instanceof MedicalRecord) {
            abort_unless($record->queue_id === null || ((int) $record->queue?->patient_id === (int) $patient->getKey()
                && $record->queue?->service === $service && $record->queue?->status === 'Completed'), 404);
        }
        $validated = $request->validate(['familyHouseholdId' => ['nullable', 'integer', 'min:1']]);
        if (isset($validated['familyHouseholdId'])) {
            abort_unless((int) $patient->household_id === (int) $validated['familyHouseholdId'], 404);
        }

        return $record;
    }

    private function privateResponse(Response $response): Response
    {
        return $response->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Pragma', 'no-cache')->header('X-Content-Type-Options', 'nosniff')
            ->header('Referrer-Policy', 'no-referrer')->header('X-Frame-Options', 'SAMEORIGIN');
    }
}
