<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');


// NG13 - VNPAY payment reconciliation.
\Illuminate\Support\Facades\Schedule::command(
    'payments:reconcile-vnpay'
)
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->when(fn () => config('vnpay.reconcile_enabled', false));
// HV - Automatically expire bookings without Payment.
\Illuminate\Support\Facades\Schedule::command(
    'bookings:expire-unpaid'
)
    ->everyMinute()
    ->withoutOverlapping();
    // TH10 - Customer booking reminders.
\Illuminate\Support\Facades\Schedule::command(
    'notifications:booking-reminders'
)
    ->everyFiveMinutes()
    ->withoutOverlapping();