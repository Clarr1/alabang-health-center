<?php

namespace Database\Seeders;

use App\Models\PrenatalRecord;
use Illuminate\Database\Seeder;

class PrenatalRecordSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (app()->environment('local')) {
            PrenatalRecord::factory()->count(3)->create();
        }
    }
}
