<?php

namespace Database\Seeders;

use App\Models\Household;
use App\Models\PatientInformation;
use App\Models\User;
use App\Services\PatientCategories;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class PatientInformationSeeder extends Seeder
{
    public const ADDRESS_PREFIX = 'Sample Unit ';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Development patients are permitted only in local or testing environments.');
        }

        $staff = User::where('email', 'staff@gmail.com')->where('role', User::ACCOUNT_TYPES['Staff'])->where('is_active', true)->sole();

        DB::transaction(function () use ($staff): void {
            foreach ($this->families() as $index => $family) {
                $address = self::ADDRESS_PREFIX.($index + 1).', '.$family['street'].', Barangay Alabang, Muntinlupa City';
                $household = Household::firstOrCreate([
                    'label' => $family['surname'].' Family (Fictional Sample)', 'address' => $address,
                ], [
                    'family_number' => 'FN-'.Str::ulid(), 'family_count' => 1,
                    'residency_years' => 10, 'previous_address' => 'Barangay Alabang, Muntinlupa City',
                    'home_ownership' => $index % 2 === 0 ? 'Own' : 'Rent',
                    'water_source' => 'Individual Connection', 'drinking_water' => 'Refilling Station',
                    'toilet_facility' => 'Pour/Flush Toilet Connected to Septic Tank',
                    'garbage_disposal' => 'Collected', 'income_source' => 'Work/Employed',
                    'multi_income' => 'Yes', 'average_income' => 28000 + $index * 3500,
                ]);
                if ($household->wasRecentlyCreated) {
                    $household->update(['family_number' => 'FN-'.str_pad((string) $household->id, 4, '0', STR_PAD_LEFT)]);
                }

                foreach ($family['members'] as $memberIndex => [$firstName, $middleName, $birthdate, $sex, $relationship, $civilStatus, $education]) {
                    $contact = $family['members'][$memberIndex === 0 ? 1 : 0];
                    $lastName = $family['surname'];
                    $patient = PatientInformation::firstOrCreate([
                        'address' => $address, 'first_name' => $firstName, 'last_name' => $lastName, 'birthdate' => $birthdate,
                    ], [
                        'middle_name' => $middleName, 'sex' => $sex, 'surveillance_residence' => 'Alabang',
                        'household_id' => $household->id, 'household_relationship' => $relationship,
                        'contact_number' => '0917'.str_pad((string) (1000000 + $index * 5 + $memberIndex), 7, '0', STR_PAD_LEFT),
                        'emergency_contact_first_name' => $contact[0], 'emergency_contact_last_name' => $lastName,
                        'emergency_contact_middle_initial' => mb_substr($contact[1], 0, 1),
                        'emergency_contact' => $contact[0].' '.mb_substr($contact[1], 0, 1).'. '.$lastName,
                        'sms_consent' => false, 'registration_date' => now('Asia/Manila')->toDateString(), 'status' => 'Active',
                        'patient_category' => app(PatientCategories::class)->suggest($birthdate),
                    ]);
                    if ($patient->wasRecentlyCreated) {
                        $patient->forceFill(['residence_verified_by' => $staff->getKey()])->save();
                    }
                    $patient->registrationProfile()->firstOrCreate([], [
                        'civil_status' => $civilStatus, 'birthplace' => 'Muntinlupa City', 'education' => $education,
                        'religion' => 'Roman Catholic', 'email' => 'sample.family'.($index + 1).'.member'.($memberIndex + 1).'@example.test',
                        'mother_name' => $memberIndex >= 2 && $memberIndex <= 3
                            ? $family['members'][1][0].' '.$family['members'][1][1].' '.$lastName : null,
                        'four_ps' => 'No', 'pwd' => 'No',
                        'prepared_by' => $staff->getKey(), 'preparer_designation' => 'Local Health Unit Staff',
                        'completed_at' => $patient->registration_date,
                        'pertinent_information' => 'FICTIONAL development record. Names, unit addresses and contact details are invented. Never use for patient care or contact.',
                    ]);
                }
            }
        });
    }

    /**
     * @return list<array{surname: string, street: string, members: list<array{string, string, string, string, string, string, string}>}>
     */
    private function families(): array
    {
        return [
            ['surname' => 'Dela Cruz', 'street' => 'Montillano Street', 'members' => [
                ['Rafael', 'Santos', '1981-03-14', 'Male', 'Head', 'Married', 'Vocational'],
                ['Maricel', 'Mendoza', '1983-08-22', 'Female', 'Spouse', 'Married', 'College'],
                ['Paolo', 'Mendoza', '2007-06-11', 'Male', 'Child', 'Single', 'Senior high school'],
                ['Camille', 'Mendoza', '2018-09-03', 'Female', 'Child', 'Single', 'Elementary'],
                ['Lourdes', 'Reyes', '1955-11-07', 'Female', 'Parent', 'Widowed', 'Elementary'],
            ]],
            ['surname' => 'Bautista', 'street' => 'Ilaya Street', 'members' => [
                ['Ernesto', 'Villanueva', '1976-01-18', 'Male', 'Head', 'Married', 'High school'],
                ['Rosalinda', 'Garcia', '1979-12-09', 'Female', 'Spouse', 'Married', 'College'],
                ['Janelle', 'Garcia', '2004-04-16', 'Female', 'Child', 'Single', 'College'],
                ['Joshua', 'Garcia', '2012-07-25', 'Male', 'Child', 'Single', 'Elementary'],
                ['Teodoro', 'Ramos', '1950-02-28', 'Male', 'Parent', 'Widowed', 'Elementary'],
            ]],
            ['surname' => 'Navarro', 'street' => 'Molina Street, Purok 6', 'members' => [
                ['Adrian', 'Torres', '1989-10-05', 'Male', 'Head', 'Married', 'Vocational'],
                ['Kristine', 'Aquino', '1991-05-19', 'Female', 'Spouse', 'Married', 'College'],
                ['Gabriel', 'Aquino', '2016-08-12', 'Male', 'Child', 'Single', 'Elementary'],
                ['Lucia', 'Aquino', '2022-03-21', 'Female', 'Child', 'Single', 'No formal education'],
                ['Felisa', 'Domingo', '1963-09-30', 'Female', 'Parent', 'Separated', 'High school'],
            ]],
            ['surname' => 'Ramos', 'street' => 'Mendiola Street', 'members' => [
                ['Roberto', 'Castillo', '1985-06-02', 'Male', 'Head', 'Married', 'College'],
                ['Aileen', 'Flores', '1987-02-13', 'Female', 'Spouse', 'Married', 'Vocational'],
                ['Bianca', 'Flores', '2010-01-24', 'Female', 'Child', 'Single', 'High school'],
                ['Matteo', 'Flores', '2020-12-15', 'Male', 'Child', 'Single', 'No formal education'],
                ['Leonardo', 'Santiago', '1958-04-08', 'Male', 'Parent', 'Widowed', 'High school'],
            ]],
            ['surname' => 'Villanueva', 'street' => 'A. Bunye Street', 'members' => [
                ['Dennis', 'Salazar', '1980-09-17', 'Male', 'Head', 'Married', 'Vocational'],
                ['Rochelle', 'Pascual', '1982-11-26', 'Female', 'Spouse', 'Married', 'College'],
                ['Trisha', 'Pascual', '2009-03-06', 'Female', 'Child', 'Single', 'High school'],
                ['Enzo', 'Pascual', '2019-05-28', 'Male', 'Child', 'Single', 'Elementary'],
                ['Carmelita', 'Aguilar', '1957-07-14', 'Female', 'Parent', 'Widowed', 'Elementary'],
            ]],
        ];
    }
}
