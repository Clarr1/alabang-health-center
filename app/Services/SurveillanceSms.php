<?php

namespace App\Services;

/** Compatibility boundary for retired SEW SMS dispatchers. Historical data is retained. */
class SurveillanceSms
{
    public function enqueue(int $alertId): void {}

    public function dispatch(int $alertId): void {}
}
