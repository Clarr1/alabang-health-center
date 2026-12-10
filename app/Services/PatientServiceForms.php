<?php

namespace App\Services;

use App\Models\Queue;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PatientServiceForms
{
    /** @return array<string, array<string, array{label: string, type: string, options?: array<int, string>}>> */
    public static function sections(string $service): array
    {
        if ($service === 'Vaccine') {
            return [
                'General data' => self::fields([
                    'family_number' => 'Family Number', 'epi_number' => 'EPI Number',
                    'delivery_time' => ['Time of Delivery', 'time'], 'delivery_place' => 'Place of Delivery',
                    'mother_name' => 'Name of Mother', 'father_name' => 'Name of Father',
                ]),
                'Birth history' => self::fields([
                    'delivery_mode' => 'Mode of Delivery', 'birth_weight' => ['Birth Weight', 'decimal'],
                    'birth_length' => ['Birth Length', 'decimal'], 'head_circumference' => ['Head Circumference', 'decimal'],
                    'chest_circumference' => ['Chest Circumference', 'decimal'],
                    'newborn_screening' => ['Newborn Screening', 'select', ['Y', 'N']],
                    'newborn_screening_date' => ['Newborn Screening — Date Done', 'date'],
                    'vitamin_k' => ['Vitamin K', 'select', ['Y', 'N']], 'vitamin_k_date' => ['Vitamin K — Date Given', 'date'],
                    'hearing_test' => ['Newborn Hearing Test', 'select', ['Y', 'N']],
                    'hearing_test_date' => ['Newborn Hearing Test — Date Done', 'date'],
                    'feeding_type' => ['Type of Feeding', 'checkboxes', ['BF', 'BO', 'MF']],
                ]),
                'Upon first visit' => self::fields([
                    'first_visit_date' => ['Date', 'date'], 'temperature' => ['Temp', 'decimal'],
                    'height' => ['Height in cm', 'decimal'], 'weight' => ['Weight in kg', 'decimal'],
                    'nutritional_status' => ['Nutritional Status', 'select', ['Normal', 'Underweight', 'Severely Underweight', 'Overweight']],
                ]),
            ];
        }

        return [
            'General information' => self::fields([
                'occupation' => 'Occupation', 'husband' => 'Husband', 'husband_age' => ['Husband — Age', 'number'],
                'husband_occupation' => 'Husband — Occupation', 'marriage_date' => ['Date of Married', 'date'],
                'tcl' => 'TCL', 'fn' => 'FN', 'phic' => 'PHIC', 'education' => 'Educ. Attainment', 'risk_code' => 'Risk Code',
            ]),
            'Past medical history' => self::fields([
                'ptb' => 'PTB', 'hpn' => 'HPN', 'ca' => 'CA', 'dm' => 'DM', 'previous_operation' => 'Previous Operation',
                'heart_disease' => 'Heart Disease', 'allergies' => 'Allergies', 'asthma' => 'Asthma', 'hepatitis' => 'Hepatitis',
                'goiter' => 'Goiter', 'smoker' => 'Smoker', 'alcohol_drinker' => 'Alcohol Drinker',
            ]),
            'Pregnancy and examination' => self::fields([
                'parity' => 'Parity', 'lmp' => ['LMP', 'date'], 'edc' => ['EDC', 'date'], 'aog' => 'AOG', 'preg' => 'PREG',
                'blood_pressure' => 'BP', 'pulse_rate' => ['Pulse Rate', 'number'], 'weight' => ['WT', 'decimal'],
                'nutritional_status' => ['Nutritional Status', 'select', ['UW', 'NORMAL', 'OW']],
                'height' => ['HT', 'decimal'], 'waist' => ['Waist', 'decimal'], 'respiratory_rate' => ['RR', 'number'],
                'hip' => ['Hip', 'decimal'], 'fht' => 'FHT', 'fhb' => 'FHB', 'loc_pres' => 'LOC/PRES', 'dental' => 'Dental',
            ]),
            'Laboratory result' => self::fields([
                'blood_type' => 'Blood Type', 'hbsag' => 'HBSAG', 'vdrl_rpr' => 'VDRL/RPR', 'hiv' => 'HIV',
                'cbc' => 'CBC', 'hgb' => 'HGB', 'hct' => 'HCT', 'wbc' => 'WBC', 'band' => 'Band',
                'segmenters' => 'Segmenters', 'eosinophil' => 'Eosinophil', 'basophil' => 'Basophil',
                'lymphocytes' => 'Lymphocytes', 'monocytes' => 'Monocytes', 'stool_exam' => 'Stool Exam',
                'urinalysis' => 'Urinalysis', 'pus_cells' => 'Pus Cells', 'rbc' => 'RBC', 'sugar' => 'Sugar',
                'e_cells' => 'E. Cells', 'a_urates' => 'A. Urates', 'm_threads' => 'M. Threads', 'bacteria' => 'Bacteria', 'tricomonas' => 'Tricomonas',
            ]),
            'Tetanus containing vaccine' => self::fields([
                'tetanus_vaccine' => ['TT / TD', 'select', ['TT', 'TD']],
                'tt_td1' => ['TT/TD1', 'date'], 'tt_td2' => ['TT/TD2', 'date'], 'tt_td3' => ['TT/TD3', 'date'],
                'tt_td4' => ['TT/TD4', 'date'], 'tt_td5' => ['TT/TD5', 'date'],
            ]),
            'Obstetric history' => self::fields([
                'term' => ['T', 'number'], 'preterm' => ['P', 'number'], 'abortion' => ['A', 'number'], 'living' => ['L', 'number'],
                'menarche' => 'Menarche', 'sexual_intercourse_onset' => 'Onset of Sexual Intercourse',
                'sexual_partners' => ['No. of Sexual Partners', 'number'],
            ]),
            'Remarks and return visit' => self::fields(['remarks' => ['Remarks', 'textarea'], 'return_date' => ['To Come Back On', 'date']]),
        ];
    }

    /** @return array<string, array{label: string, fields: array<string, array{label: string, type: string, options?: array<int, string>}>}> */
    public static function repeatingSections(string $service): array
    {
        return $service === 'Vaccine' ? [
            'immunizations' => ['label' => 'Immunization record', 'fields' => self::fields([
                'antigen' => ['Antigen', 'select', ['BCG', 'Hepa B at birth', 'Hepa B 1', 'PentaHib', 'OPV', 'IPV', 'MMR 1', 'Vitamin A', 'MMR 2']],
                'dose' => ['Dose / age column', 'select', ['1', '2', '3', '9 mos.', '1 yr.']], 'date' => ['Date administered', 'date'],
            ])],
        ] : [
            'pregnancies' => ['label' => 'Previous pregnancies', 'fields' => self::fields([
                'pregnancy_number' => ['No. of Pregnancy', 'number'], 'year_detected' => 'Year Detected', 'outcome' => 'Outcome',
                'birth_weight' => ['Birth Weight', 'decimal'], 'delivery_place' => 'Place of Delivery', 'delivery_attended' => 'Delivery Attended',
            ])],
            'postpartum' => ['label' => 'Post partum', 'fields' => self::fields([
                'delivery_date' => ['Date Delivery', 'date'], 'sex' => 'Sex', 'birth_weight' => ['BWT (kilos)', 'decimal'],
                'birth_length' => ['Birth Length', 'decimal'], 'delivery_place' => 'Place of Delivery', 'delivery_time' => ['Time Delivery', 'time'],
            ])],
        ];
    }

    /** @param array<string, string|array<int, mixed>> $fields
     * @return array<string, array{label: string, type: string, options?: array<int, string>}>
     */
    private static function fields(array $fields): array
    {
        return array_map(fn (string|array $field): array => is_string($field)
            ? ['label' => $field, 'type' => 'text']
            : ['label' => $field[0], 'type' => $field[1], 'options' => $field[2] ?? []], $fields);
    }

    /** @return array<string, mixed> */
    public static function emptyData(string $service): array
    {
        $data = [];
        foreach (self::sections($service) as $fields) {
            foreach ($fields as $key => $field) {
                $data[$key] = $field['type'] === 'checkboxes' ? [] : '';
            }
        }
        foreach (self::repeatingSections($service) as $key => $section) {
            $data[$key] = [];
        }

        return $data;
    }

    /** @return array<string, array<int, mixed>> */
    public static function rules(string $service): array
    {
        $rules = [];
        $keys = [];
        foreach (self::sections($service) as $fields) {
            foreach ($fields as $key => $field) {
                $keys[] = $key;
                $rules['data.'.$key] = self::fieldRules($field);
                if ($field['type'] === 'checkboxes') {
                    $rules['data.'.$key.'.*'] = ['string', Rule::in($field['options']), 'distinct'];
                }
            }
        }
        foreach (self::repeatingSections($service) as $key => $section) {
            $keys[] = $key;
            $rules['data.'.$key] = ['present', 'array', 'max:100'];
            $rules['data.'.$key.'.*'] = ['array:'.implode(',', array_keys($section['fields']))];
            foreach ($section['fields'] as $fieldKey => $field) {
                $rules['data.'.$key.'.*.'.$fieldKey] = self::fieldRules($field, $key === 'immunizations');
            }
        }
        $rules['data'] = ['required', 'array:'.implode(',', $keys)];

        return $rules;
    }

    /** @param array{label: string, type: string, options?: array<int, string>} $field
     * @return array<int, mixed>
     */
    private static function fieldRules(array $field, bool $required = false): array
    {
        return array_merge([$required ? 'required' : 'nullable'], match ($field['type']) {
            'number' => ['integer', 'min:0', 'max:1000'], 'decimal' => ['numeric', 'min:0', 'max:100000'],
            'date' => ['date_format:Y-m-d'], 'time' => ['date_format:H:i'],
            'select' => ['string', Rule::in($field['options'])], 'checkboxes' => ['array', 'max:'.count($field['options'])],
            default => ['string', 'max:'.($field['type'] === 'textarea' ? 5000 : 500)],
        });
    }

    /** @param array<int, array{antigen: string, dose: string, date: string}> $immunizations */
    public static function validateImmunizations(array $immunizations, Queue $queue): void
    {
        $seen = [];
        foreach ($immunizations as $index => $dose) {
            if ($dose['date'] > $queue->queue_date->toDateString()
                || ($queue->patient->birthdate && $dose['date'] < $queue->patient->birthdate)) {
                throw ValidationException::withMessages(['data.immunizations.'.$index.'.date' => 'Use a date between the patient birthday and this visit.']);
            }
            $key = $dose['antigen'].'|'.$dose['dose'];
            if (in_array($key, $seen, true)) {
                throw ValidationException::withMessages(['data.immunizations.'.$index.'.dose' => 'This antigen and dose already appear in this visit.']);
            }
            $seen[] = $key;
        }
    }

    /** @var array<int, string> */
    public const PRINTED_ADVICE = [
        'Eat more vegetable, meat and fruits', 'Increase fluid intake: water and milk',
        'Take prenatal supplement capsule daily', 'Take ferrous sulfate 1 tablet daily',
        'Take ascorbic acid 1 tablet daily', 'Take calcium supplements daily',
    ];

    /** @var array<int, string> */
    public const PRINTED_AVOID = ['Fatty salty food, softdrinks/coffee', 'Smoking and drinking alcohol beverages', 'Avoid junkfoods'];
}
