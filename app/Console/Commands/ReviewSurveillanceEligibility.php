<?php

namespace App\Console\Commands;

use App\Models\MedicalRecord;
use App\Models\User;
use App\Services\SurveillanceEligibility;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ReviewSurveillanceEligibility extends Command
{
    protected $signature = 'surveillance:review-eligibility {record : Medical record ID} {--reviewer= : Authorized Admin or Doctor user ID} {--provenance= : Clinical, Synthetic, or Unverified} {--residence= : Alabang, Outside Scope, or Unverified} {--basis= : Independent evidence supporting this review} {--execute : Append the reviewed attestation; otherwise preview only}';

    protected $description = 'Preview or append an explicit encounter provenance and residency review without modifying clinical or historical records';

    public function handle(SurveillanceEligibility $eligibility): int
    {
        $previousUser = Auth::user();
        try {
            $reviewer = User::find($this->option('reviewer'));
            if ($reviewer === null || ! Gate::forUser($reviewer)->allows('surveillance-approve')) {
                $this->error('Specify an active authorized Admin or Doctor using --reviewer.');

                return self::FAILURE;
            }
            Auth::setUser($reviewer);
            $record = MedicalRecord::findOrFail($this->argument('record'));
            if (! $this->option('execute')) {
                $this->line(json_encode(['dry_run' => true, 'record_id' => $record->getKey(),
                    'current_decision' => $eligibility->decision($record), 'proposed_provenance' => $this->option('provenance'),
                    'proposed_residence' => $this->option('residence'), 'effect' => 'No records changed. Review independent evidence before using --execute.'], JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }
            $review = $eligibility->review($record, (string) $this->option('provenance'), (string) $this->option('residence'), (string) $this->option('basis'));
            $this->info('Appended eligibility review #'.$review->id.'. Clinical records and historical observations were preserved.');

            return self::SUCCESS;
        } catch (ValidationException $exception) {
            $this->error(collect($exception->errors())->flatten()->implode(' '));

            return self::FAILURE;
        } finally {
            $previousUser === null ? Auth::forgetUser() : Auth::setUser($previousUser);
        }
    }
}
