<?php

namespace App\Models;

use App\Services\AlertExplanation;
use App\Services\SurveillanceSms;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class SurveillanceAlert extends Model
{
    public const STATUSES = ['New', 'Under Review', 'Reviewed', 'Escalated', 'Dismissed', 'Resolved'];

    protected $guarded = ['id'];

    protected $hidden = ['sms_notification'];

    protected static function booted(): void
    {
        static::created(function (SurveillanceAlert $alert): void {
            if ($alert->surveillance_result_id === null) {
                return;
            }
            try {
                app(SurveillanceSms::class)->enqueue($alert->id);
            } catch (Throwable) {
                report(new RuntimeException('Could not prepare surveillance SMS notification. Alert retained; inspect SMS configuration and migrations.'));
            }
            DB::afterCommit(function () use ($alert): void {
                try {
                    app(AlertExplanation::class)->enqueue($alert->id);
                } catch (Throwable) {
                    report(new RuntimeException('Could not queue the saved surveillance alert explanation.'));
                }
            });
        });
    }

    protected function casts(): array
    {
        return ['latest_monitoring' => 'array', 'last_qualifying_at' => 'immutable_datetime', 'sms_notification' => 'encrypted:array', 'sms_due_at' => 'immutable_datetime', 'detected_at' => 'immutable_datetime', 'first_detected_at' => 'immutable_datetime', 'snapshot' => 'array', 'ai_explanation' => 'array', 'ai_generated_at' => 'immutable_datetime'];
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(SurveillanceResult::class, 'surveillance_result_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(SurveillanceAlertReview::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to', 'user_id');
    }
}
