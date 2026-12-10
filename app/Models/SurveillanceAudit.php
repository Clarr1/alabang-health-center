<?php

namespace App\Models;

use App\Services\SurveillanceEligibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SurveillanceAudit extends Model
{
    protected $table = 'surveillance_events';

    protected $attributes = ['subject_type' => 'syndromic-engine'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id', 'user_id');
    }

    protected static function booted(): void
    {
        $protectReview = function (SurveillanceAudit $event): void {
            if ($event->getRawOriginal('action') === SurveillanceEligibility::REVIEW_ACTION) {
                throw new \LogicException('Surveillance eligibility reviews are append only. Record a superseding review.');
            }
        };
        static::updating($protectReview);
        static::deleting($protectReview);
    }
}
