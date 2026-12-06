<?php

use App\Jobs\RefreshSurveillanceSms;
use App\Jobs\SendSurveillanceSms;
use App\Services\SurveillanceSms;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

it('drains legacy SEW SMS jobs and dispatchers without sending or changing history', function () {
    Http::preventStrayRequests();
    Queue::fake();
    (new SendSurveillanceSms(123))->handle();
    (new RefreshSurveillanceSms(123))->handle();
    app(SurveillanceSms::class)->enqueue(123);
    app(SurveillanceSms::class)->dispatch(123);
    $this->artisan('surveillance:sms')->assertSuccessful();
    Http::assertNothingSent();
    Queue::assertNothingPushed();
});
