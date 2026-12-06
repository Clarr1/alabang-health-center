<?php

namespace App\Services;

use App\Models\PatientInformation;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use SimpleSoftwareIO\QrCode\Generator;

class PatientCard
{
    public const WIDTH_MM = 85.60;

    public const HEIGHT_MM = 53.98;

    public function qrPayload(PatientInformation $patient): string
    {
        $identifier = 'AHC:patient:'.$patient->patient_id;

        return $identifier.':'.hash_hmac('sha256', $identifier, config('app.key'));
    }

    public function resolveQrPatient(string $payload): PatientInformation
    {
        if (strlen($payload) > 128 || ! preg_match('/\AAHC:patient:([1-9][0-9]{0,19}):([a-f0-9]{64})\z/', $payload, $matches)
            || ! hash_equals(hash_hmac('sha256', 'AHC:patient:'.$matches[1], config('app.key')), $matches[2])) {
            throw ValidationException::withMessages(['qr' => 'Invalid QR code. Scan a current healthcare ID card; older unsigned cards must be reprinted.']);
        }

        $patient = PatientInformation::find($matches[1]);
        if ($patient === null) {
            throw ValidationException::withMessages(['qr' => 'Invalid QR code. No registered patient matches this card.']);
        }

        return $patient;
    }

    /** @return array{patient: PatientInformation, familyNumber: ?string, fullName: string, birthdate: string, qrCode: string, logos: array<string, string>} */
    public function data(PatientInformation $patient): array
    {
        $familyNumber = $patient->household()->value('family_number');
        $qrCode = (new Generator)->format('svg')->size(240)->margin(4)
            ->errorCorrection('M')->generate($this->qrPayload($patient));

        $logos = [];

        foreach (['barangay-alabang'] as $logo) {
            $logos[$logo] = 'data:image/png;base64,'.base64_encode(file_get_contents(public_path('images/'.$logo.'.png')));
        }

        return [
            'patient' => $patient,
            'familyNumber' => filled($familyNumber) ? $familyNumber : null,
            'logos' => $logos,
            'fullName' => trim(implode(' ', array_filter([
                $patient->first_name, $patient->middle_name, $patient->last_name,
            ]))),
            'birthdate' => $patient->birthdate ? Carbon::parse($patient->birthdate)->format('M d, Y') : 'Not available',
            'qrCode' => 'data:image/svg+xml;base64,'.base64_encode((string) $qrCode),
        ];
    }
}
