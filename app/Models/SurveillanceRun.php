<?php

namespace App\Models;

use App\Services\SurveillanceEligibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SurveillanceRun extends Model
{
    protected $guarded = ['id'];

    public function scopeForCurrentMode(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->where('settings->test_mode', SurveillanceEligibility::isTestMode());
            if (! SurveillanceEligibility::isTestMode()) {
                $query->orWhereNull('settings->test_mode');
            }
        });
    }

    protected function casts(): array
    {
        return ['is_replay' => 'boolean', 'settings' => 'array', 'window_start' => 'immutable_datetime', 'window_end' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }

    public function results(): HasMany
    {
        return $this->hasMany(SurveillanceResult::class);
    }
}
