<?php

namespace App\Console\Commands;

use App\Jobs\RefreshSurveillanceSms;
use App\Models\FollowUpMessage;
use App\Models\SurveillanceAlert;
use App\Services\SurveillanceSms;
use App\Services\TextBee;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DispatchSurveillanceSms extends Command
{
    protected $signature = 'surveillance:sms {--check : Read-only provider/device connectivity check; never sends an SMS}';

    protected $description = 'Dispatch pending surveillance SMS and reconcile provider delivery states';

    public function handle(SurveillanceSms $service, TextBee $textBee): int
    {
        if ($this->option('check')) {
            $result = $textBee->checkDevice();
            $this->line($result['status'].': '.$result['outcome']);
            $previous = FollowUpMessage::whereIn('status', ['Failed', 'Uncertain'])->latest('id')->first();
            if ($previous) {
                $this->line('Latest recorded follow-up SMS failure: '.$previous->status.' - '.$previous->outcome);
            }

            return $result['status'] === 'Ready' ? self::SUCCESS : self::FAILURE;
        }
        SurveillanceAlert::whereIn('sms_status', ['Pending', 'Processing', 'Submitted', 'Sent'])
            ->whereNotNull('sms_due_at')->where('sms_due_at', '<=', now('UTC'))->chunkById(100, function ($alerts) use ($service): void {
                foreach ($alerts as $alert) {
                    if ($alert->sms_status === 'Pending') {
                        $service->dispatch($alert->id);
                    } elseif ($alert->sms_status === 'Processing') {
                        DB::transaction(function () use ($alert): void {
                            $current = SurveillanceAlert::lockForUpdate()->findOrFail($alert->id);
                            if ($current->sms_status === 'Processing' && $current->sms_due_at->isPast()) {
                                $current->update(['sms_status' => 'Uncertain', 'sms_notification' => [...$current->sms_notification,
                                    'outcome' => 'Worker interrupted. Check TextBee history; no automatic resend.']]);
                            }
                        });
                    } else {
                        RefreshSurveillanceSms::dispatch($alert->id)->onConnection('database')->onQueue('surveillance-sms');
                    }
                }
            });

        return self::SUCCESS;
    }
}
