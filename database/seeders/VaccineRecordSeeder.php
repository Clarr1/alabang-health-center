<?php

namespace Database\Seeders;

use App\Models\VaccineRecord;
use Illuminate\Database\Seeder;

class VaccineRecordSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (app()->environment('local')) {
            VaccineRecord::factory()->count(3)->create();
        }
    }
}
