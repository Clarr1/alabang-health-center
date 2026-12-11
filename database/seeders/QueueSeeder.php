<?php

namespace Database\Seeders;

use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\User;
use App\Services\QueueWorkflow;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class QueueSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Development queues are permitted only in local or testing environments.');
        }

        $previousUser = Auth::user();
        $staff = User::where('email', 'staff@gmail.com')->sole();

        try {
            Auth::setUser($staff);
            DB::transaction(function () use ($staff): void {
                $workflow = app(QueueWorkflow::class);
                foreach (PatientInformation::where('address', 'like', PatientInformationSeeder::ADDRESS_PREFIX.'%')->orderBy('patient_id')->get() as $patient) {
                    $patient = PatientInformation::whereKey($patient->getKey())->lockForUpdate()->firstOrFail();
                    if ($patient->queues()->where('service', Queue::CONSULTATION_SERVICE)->where('assigned_by', $staff->getKey())->exists()) {
                        continue;
                    }

                    $workflow->addPatient($patient->getKey(), Queue::CONSULTATION_SERVICE);
                }
            });
        } finally {
            if ($previousUser !== null) {
                Auth::setUser($previousUser);
            } else {
                Auth::forgetUser();
            }
        }
    }
}
