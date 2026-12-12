<?php

namespace App\Providers;

use App\Models\Booking;
use App\Models\Payment;
use App\Observers\BookingObserver;
use App\Observers\PaymentObserver;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // NG33 - Refund Demo binding.
        if ($this->app->environment('refund-demo')) {
            \App\Services\RefundDemo::assertSafe();

            $this->app->bind(
                \App\Services\VnpayRefundService::class,
                \App\Services\DemoRefundGateway::class
            );

            config([
                'vnpay.tmn_code' => '',
                'vnpay.hash_secret' => '',
                'vnpay.reconcile_enabled' => false,
            ]);

            \Illuminate\Support\Facades\Http::preventStrayRequests();
        }


        // TH10 - Customer Notification System
        Booking::observe(BookingObserver::class);
        Payment::observe(PaymentObserver::class);
    }
}