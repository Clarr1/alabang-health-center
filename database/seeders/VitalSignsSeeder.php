<?php

namespace Database\Seeders;

use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\User;
use App\Models\VitalSign;
use App\Services\QueueWorkflow;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class VitalSignsSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Development vital signs are permitted only in local or testing environments.');
        }

        $previousUser = Auth::user();
        $staff = User::where('email', 'staff@gmail.com')->sole();

        try {
            Auth::setUser($staff);
            DB::transaction(function () use ($staff): void {
                $workflow = app(QueueWorkflow::class);
                foreach (PatientInformation::where('address', 'like', PatientInformationSeeder::ADDRESS_PREFIX.'%')->orderBy('patient_id')->get() as $index => $patient) {
                    $queue = $patient->queues()->where('service', Queue::CONSULTATION_SERVICE)
                        ->where('assigned_by', $staff->getKey())->oldest('queue_id')->lockForUpdate()->firstOrFail();
                    if ($vital = $queue->vitalSign()->first()) {
                        if ((int) $vital->patient_id !== (int) $patient->getKey()) {
                            throw new RuntimeException('The sample queue has vital signs belonging to another patient.');
                        }

                        continue;
                    }

                    if ($queue->status === 'Waiting') {
                        $queue = $workflow->transition($queue->getKey(), 'Waiting', 'Called');
                    }
                    if ($queue->status === 'Called') {
                        $queue = $workflow->transition($queue->getKey(), 'Called', 'Vital Signs');
                    }

                    [$height, $weight] = match (true) {
                        $patient->age < 6 => [102 + $index % 8, 16 + $index % 4],
                        $patient->age < 13 => [128 + $index % 12, 27 + $index % 7],
                        $patient->age < 18 => [155 + $index % 10, 47 + $index % 8],
                        $patient->sex === 'Male' => [168 + $index % 8, 62 + $index % 12],
                        default => [155 + $index % 8, 50 + $index % 10],
                    };

                    $workflow->saveVitalSigns($queue->getKey(), $patient->getKey(), fn (Queue $visit): VitalSign => VitalSign::create([
                        'patient_id' => $patient->getKey(), 'queue_id' => $visit->getKey(),
                        'recorded_by' => $staff->getKey(), 'recorded_at' => now(),
                        'blood_pressure' => $patient->age < 13 ? '98/62' : ($index % 2 === 0 ? '118/78' : '110/70'),
                        'temperature' => $index % 2 === 0 ? 36.6 : 36.7,
                        'pulse_rate' => $patient->age < 13 ? 92 + $index % 8 : 72 + $index % 10,
                        'respiratory_rate' => $patient->age < 6 ? 22 : 18,
                        'height' => $height, 'weight' => $weight,
                        'bmi' => round($weight / (($height / 100) ** 2), 2), 'oxygen_saturation' => 98,
                    ]));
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
