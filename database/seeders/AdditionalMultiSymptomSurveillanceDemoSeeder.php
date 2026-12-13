<?php

namespace Database\Seeders;

class AdditionalMultiSymptomSurveillanceDemoSeeder extends MultiSymptomSurveillanceDemoSeeder
{
    public const MARKER = 'FICTIONAL additional multi-symptom demo history v1';

    /** @var array<string, array{symptoms: list<string>, current_cases: int}> */
    public const DEFINITIONS = [
        'SIMULATED Febrile Headache' => ['symptoms' => ['Fever', 'Headache'], 'current_cases' => 8],
        'SIMULATED Febrile Sore Throat' => ['symptoms' => ['Fever', 'Sore Throat'], 'current_cases' => 8],
        'SIMULATED Cough with Sore Throat' => ['symptoms' => ['Cough', 'Sore Throat'], 'current_cases' => 8],
        'SIMULATED Diarrhea with Headache' => ['symptoms' => ['Diarrhea', 'Headache'], 'current_cases' => 8],
        'SIMULATED Febrile Body Pain' => ['symptoms' => ['Fever', 'Body Pain'], 'current_cases' => 8],
    ];
}
