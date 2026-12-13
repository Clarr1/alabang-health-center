<?php

namespace Tests\Feature;

use App\Livewire\SyndromicSurveillance;

class SurveillanceHistoryTestComponent extends SyndromicSurveillance
{
    public function mount(?int $alertId = null): void
    {
        parent::mount($alertId);
        $this->section = 'history';
    }
}
