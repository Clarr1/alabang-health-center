<?php

namespace App\Models;

use App\Services\AlertExplanation;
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

    protected static function booted(): void
    {
        static::created(function (SurveillanceAlert $alert): void {
            if ($alert->surveillance_result_id === null) {
                return;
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
        return ['detected_at' => 'immutable_datetime', 'first_detected_at' => 'immutable_datetime', 'snapshot' => 'array', 'ai_explanation' => 'array', 'ai_generated_at' => 'immutable_datetime'];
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
